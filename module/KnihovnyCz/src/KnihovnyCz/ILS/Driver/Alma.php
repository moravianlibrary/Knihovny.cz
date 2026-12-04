<?php

declare(strict_types=1);

namespace KnihovnyCz\ILS\Driver;

use VuFind\Exception\ILS as ILSException;
use VuFind\ILS\Logic\AvailabilityStatusInterface;

/**
 * Class Alma
 *
 * @category Knihovny.cz
 * @package  KnihovnyCz\ILS\Driver
 * @author   Josef Moravec <moravec@mzk.cz>
 * @license  https://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://knihovny.cz Main Page
 */
class Alma extends \VuFind\ILS\Driver\Alma
{
    /**
     * Allowed languages for the Alma API 'lang' parameter.
     *
     * @var array
     */
    protected $allowedApiLanguages = [];

    /**
     * Initialize the driver.
     *
     * Validate configuration and perform all resource-intensive tasks needed to
     * make the driver active.
     *
     * @throws ILSException
     * @return void
     */
    public function init()
    {
        parent::init();
        if (!empty($this->config['Catalog']['languages'])) {
            $this->allowedApiLanguages = (array)$this->config['Catalog']['languages'];
        }
    }

    /**
     * Make an HTTP request against Alma.
     *
     * @param string        $path          Path to retrieve from API (excluding base
     *                                     URL/API key)
     * @param array         $paramsGet     Additional GET params
     * @param array         $paramsPost    Additional POST params
     * @param string        $method        GET or POST. Default is GET.
     * @param string        $rawBody       Request body.
     * @param Headers|array $headers       Add headers to the call.
     * @param array         $allowedErrors HTTP status codes that are not treated as
     *                                     API errors.
     * @param bool          $returnStatus  Whether to return HTTP status in addition
     *                                     to the response.
     *
     * @throws ILSException
     * @return null|SimpleXMLElement|array
     */
    protected function makeRequest(
        $path,
        $paramsGet = [],
        $paramsPost = [],
        $method = 'GET',
        $rawBody = null,
        $headers = null,
        $allowedErrors = [],
        $returnStatus = false
    ) {
        // Set some variables
        $url = null;
        $result = null;
        $statusCode = null;
        $returnValue = null;
        $startTime = microtime(true);

        try {
            // Set API key if it is not already available in the GET params
            if (!isset($paramsGet['apikey'])) {
                $paramsGet['apikey'] = $this->apiKey;
            }

            // Set language if it is not already set and the current locale is
            // allowed in the driver configuration
            if (
                !isset($paramsGet['lang']) && !empty($this->allowedApiLanguages)
            ) {
                $locale = $this->getTranslatorLocale();
                if (in_array($locale, $this->allowedApiLanguages)) {
                    $paramsGet['lang'] = $locale;
                }
            }

            // Create the API URL
            $url = !str_contains($path, '://') ? $this->baseUrl . $path : $path;

            // Create client with API URL
            $client = $this->httpService->createClient($url);

            // Set method
            $client->setMethod($method);

            // Set timeout
            $timeout = $this->config['Catalog']['http_timeout'] ?? 30;
            $client->setOptions(['timeout' => $timeout]);

            // Set other GET parameters (apikey and other URL parameters are used
            // also with e.g. POST requests)
            $client->setParameterGet($paramsGet);
            // Set POST parameters
            if ($method == 'POST') {
                $client->setParameterPost($paramsPost);
            }

            // Set body if applicable
            if (isset($rawBody)) {
                $client->setRawBody($rawBody);
            }

            // Set headers if applicable
            if (isset($headers)) {
                $client->setHeaders($headers);
            }

            // Execute HTTP call
            $result = $client->send();
        } catch (\Exception $e) {
            $this->logError("$method request '$url' failed: " . $e->getMessage());
            $this->throwAsIlsException($e);
        }

        // Get the HTTP status code and response
        $statusCode = $result->getStatusCode();
        $answer = $statusCode !== 204 ? $result->getBody() : '';
        $answer = str_replace('xmlns=', 'ns=', $answer);

        $duration = round(microtime(true) - $startTime, 4);
        $urlParams = $client->getRequest()->getQuery()->toString();
        $fullUrl = $url . (!str_contains($url, '?') ? '?' : '&') . $urlParams;
        $this->debug(
            "[$duration] $method request '$fullUrl' results ($statusCode):\n"
            . $answer
        );

        // Check for error
        if ($result->isServerError()) {
            $this->logError(
                "$method request '$url' failed, HTTP error code: $statusCode"
            );
            throw new ILSException('HTTP error code: ' . $statusCode, $statusCode);
        }

        try {
            $xml = simplexml_load_string($answer);
        } catch (\Exception $e) {
            $this->logError(
                "Could not parse response for $method request '$url': "
                . $e->getMessage() . ". Response was:\n"
                . $result->getHeaders()->toString()
                . "\n\n$answer"
            );
            $this->throwAsIlsException($e);
        }
        if ($result->isSuccess() || in_array($statusCode, $allowedErrors)) {
            if (!$xml && $result->isServerError()) {
                $error = 'XML is not valid or HTTP error, URL: ' . $url .
                    ', HTTP status code: ' . $statusCode;
                $this->logError($error);
                throw new ILSException($error, $statusCode);
            }
            $returnValue = $xml;
        } else {
            $almaErrorMsg = $xml->errorList->error[0]->errorMessage
                ?? '[could not parse error message]';
            $errorMsg = "Alma error for $method request '$url' (status code"
                . " $statusCode): $almaErrorMsg";
            $this->logError(
                $errorMsg . '. GET params: ' . $this->varDump($paramsGet)
                . '. POST params: ' . $this->varDump($paramsPost)
                . '. Result body: ' . $result->getBody()
            );
            throw new ILSException($errorMsg, $statusCode);
        }

        return $returnStatus ? [$returnValue, $statusCode] : $returnValue;
    }

    /**
     * Get Holding
     *
     * This is responsible for retrieving the holding information of a certain
     * record.
     *
     * @param string $id      The record id to retrieve the holdings for
     * @param array  $patron  Patron data
     * @param array  $options Additional options
     *
     * @return array On success an array with the key "total" containing the total
     * number of items for the given bib id, and the key "holdings" containing an
     * array of holding information each one with these keys: id, source,
     * availability, status, location, reserve, callnumber, duedate, returnDate,
     * number, barcode, item_notes, item_id, holdings_id, addLink, description
     */
    public function getHolding($id, $patron = null, array $options = [])
    {
        // Prepare result array with default values. If no API result can be received
        // these will be returned.
        $results = ['total' => 0, 'holdings' => []];

        // Correct copy count in case of paging
        $copyCount = $options['offset'] ?? 0;

        // Paging parameters for paginated API call. The "limit" tells the API how
        // many items the call should return at once (e. g. 10). The "offset" defines
        // the range (e. g. get items 30 to 40). With these parameters we are able to
        // use a paginator for paging through many items.
        $apiPagingParams = '';
        if ($options['itemLimit'] ?? null) {
            $apiPagingParams = '&limit=' . urlencode($options['itemLimit'])
                . '&offset=' . urlencode((string)$options['offset'] ?? '0');
        }

        // The path for the API call. We call "ALL" available items, but not at once
        // as a pagination mechanism is used. If paging params are not set for some
        // reason, the first 10 items are called which is the default API behaviour.
        $itemsPath = '/bibs/' . rawurlencode($id) . '/holdings/ALL/items'
            . '?order_by=library,location,enum_a,enum_b&direction=desc'
            . '&expand=due_date'
            . $apiPagingParams;

        if ($items = $this->makeRequest($itemsPath)) {
            // Get the total number of items returned from the API call and set it to
            // a class variable. It is then used in VuFind\RecordTab\HoldingsILS for
            // the items paginator.
            $results['total'] = (int)$items->attributes()->total_record_count;

            foreach ($items->item as $item) {
                $number = ++$copyCount;
                $holdingId = (string)$item->holding_data->holding_id;
                $itemId = (string)$item->item_data->pid;
                $barcode = (string)$item->item_data->barcode;
                $itemNotes = !empty($item->item_data->public_note)
                    ? [(string)$item->item_data->public_note] : null;
                $duedate = $item->item_data->due_date
                    ? $this->parseDate((string)$item->item_data->due_date) : null;
                [$available, $status] = $this->getItemAvailabilityAndStatus($item);

                $description = null;
                if (!empty($item->item_data->description)) {
                    $number = (string)$item->item_data->description;
                    $description = (string)$item->item_data->description;
                }
                $callnumber = $item->holding_data->call_number;
                $data = [
                    'holdings_id' => $holdingId,
                    'item_id' => $itemId,
                ];
                $addLink = $patron && (!$available || $this->checkRequestIsValid($id, $data, $patron));
                $location = (string)$item->item_data->library->attributes()->desc ?? $this->getItemLocation($item);
                $results['holdings'][] = [
                    'id' => $id,
                    'source' => 'Solr',
                    'availability' => $available,
                    'status' => $status,
                    'location' => $location,
                    'reserve' => 'N',   // TODO: support reserve status
                    'callnumber' => (string)($callnumber->desc ?? $callnumber),
                    'duedate' => $duedate,
                    'returnDate' => false, // TODO: support recent returns
                    'number' => $number,
                    'barcode' => empty($barcode) ? 'n/a' : $barcode,
                    'item_notes' => $itemNotes ?? null,
                    'item_id' => $itemId,
                    'holdings_id' => $holdingId,
                    'holding_id' => $holdingId, // deprecated, retained for legacy backward compatibility
                    'holdtype' => 'auto',
                    'addLink' => $addLink,
                    // For Alma title-level hold requests
                    'description' => $description ?? null,
                    'availability_status' => (string)$item->item_data->policy->attributes()->desc ?? null,
                    'collection_desc' => '',
                    'callnumber_second' => '',
                ];
            }
        }

        // Fetch also digital and/or electronic inventory if configured
        $types = $this->getInventoryTypes();
        if (in_array('d_avail', $types) || in_array('e_avail', $types)) {
            // No need for physical items
            $key = array_search('p_avail', $types);
            if (false !== $key) {
                unset($types[$key]);
            }
            $statuses = $this->getStatusesForInventoryTypes((array)$id, $types);
            $electronic = [];
            foreach ($statuses as $record) {
                foreach ($record as $status) {
                    $electronic[] = $status;
                }
            }
            $results['electronic_holdings'] = $electronic;
        }

        return $results;
    }

    /**
     * Given an item, return its availability and status.
     *
     * @param \SimpleXMLElement $item Item data
     *
     * @return array Availability and status
     */
    protected function getItemAvailabilityAndStatus(\SimpleXMLElement $item): array
    {
        // Check location type to status mappings first since they override
        // everything else:
        $available = null;
        $statusDesc = null;
        if ($this->locationTypeToItemStatus) {
            [$available, $statusDesc] = $this->getItemStatusFromLocationTypeMap(
                $this->getItemLocationType($item)
            );
        }

        // Normal checks for status if no mapping found above:
        if (null === $statusDesc) {
            $statusDesc = (string)$item->item_data->base_status[0]->attributes()['desc'];
            $status = (string)$item->item_data->base_status[0];
            $duedate = $item->item_data->due_date
                ? $this->parseDate((string)$item->item_data->due_date) : null;
            if ($duedate && '0' === $status) {
                $statusDesc = $this->translate('Checked Out');
            }

            $processType = (string)($item->item_data->process_type ?? '');
            if ($processType && 'LOAN' !== $processType) {
                $statusDesc = $this->getTranslatableStatusString(
                    $item->item_data->process_type
                );
            }
        }

        // Normal check for availability if no mapping found above:
        if (null === $available) {
            $available = (string)$item->item_data->base_status === '1'
                ? AvailabilityStatusInterface::STATUS_AVAILABLE
                : AvailabilityStatusInterface::STATUS_UNAVAILABLE;
        }

        return [$available, $statusDesc];
    }

    /**
     * Patron Login
     *
     * This is responsible for authenticating a patron against the catalog.
     *
     * @param string  $username The patrons barcode or other username.
     * @param ?string $password The patrons password.
     *
     * @return string[]|NULL
     */
    public function patronLogin($username, $password)
    {
        $loginMethod = $this->config['Catalog']['loginMethod'] ?? 'vufind';

        $patron = [];
        $patronId = $username;
        if ('email' === $loginMethod) {
            // Try to find the user in Alma by an identifier
            [$response, $status] = $this->makeRequest(
                '/users/' . rawurlencode($username),
                [
                    'view' => 'full',
                ],
                [],
                'GET',
                null,
                null,
                [400],
                true
            );
            if (400 != $status) {
                $patron = [
                    'id' => (string)$response->primary_id,
                    'cat_username' => trim($username),
                    'email' => $this->getPreferredEmail($response),
                ];
            } else {
                // Try to find the user in Alma by unique email address
                $getParams = [
                    'q' => 'email~' . $username,
                ];

                $response = $this->makeRequest(
                    '/users/',
                    $getParams
                );

                foreach (($response->user ?? []) as $user) {
                    if ((string)$user->status !== 'ACTIVE') {
                        continue;
                    }
                    if ($patron) {
                        // More than one match, cannot log in by email
                        $this->debug(
                            "Email $username matches more than one user, cannot"
                            . ' login'
                        );
                        return null;
                    }
                    $patron = [
                        'id' => (string)$user->primary_id,
                        'cat_username' => trim($username),
                        'email' => trim($username),
                    ];
                }
            }
            if (!$patron) {
                return null;
            }
            // Use primary id in further queries
            $patronId = $patron['id'];
        } elseif ('password' === $loginMethod) {
            // Create parameters for API call
            $getParams = [
                'user_id_type' => 'all_unique',
                'op' => 'auth',
                'password' => $password,
            ];

            // Try to authenticate the user with Alma
            [$response, $status] = $this->makeRequest(
                '/users/' . rawurlencode($username),
                $getParams,
                [],
                'POST',
                null,
                null,
                [400],
                true
            );
            if (400 === $status) {
                return null;
            }
        } elseif ('vufind' !== $loginMethod) {
            $this->logError("Invalid login method configured: $loginMethod");
            throw new ILSException('Invalid login method configured');
        }

        // Create parameters for API call
        $getParams = [
            'user_id_type' => 'all_unique',
            'view' => 'full',
            'expand' => 'none',
        ];

        // Check for patron in Alma
        [$response, $status] = $this->makeRequest(
            '/users/' . rawurlencode($patronId),
            $getParams,
            [],
            'GET',
            null,
            null,
            [400],
            true
        );

        // We may already have some information, so just fill the gaps
        return ($status !== 400 && $response !== null) ? $this->createPatronArray(
            id: (string)$response->primary_id,
            cat_username: $username,
            cat_password: $password ?? '',
            firstname: (string)$response?->first_name,
            lastname: (string)$response?->last_name,
            email: $this->getPreferredEmail($response)
        ) : null;
    }

    /**
     * Get Patron Storage Retrieval Requests
     *
     * This is responsible for retrieving all call slips by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     *
     * @return mixed        Array of the patron's holds
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getMyStorageRetrievalRequests($patron)
    {
        $xml = $this->makeRequest('/users/' . rawurlencode($patron['id']) . '/requests');
        $holdList = [];
        for ($i = 0; $i < count($xml->user_requests); $i++) {
            $request = $xml->user_requests[$i];
            if (
                !isset($request->item_policy)
                || $request->item_policy !== 'Archive'
            ) {
                continue;
            }
            $holdList[] = [
                'create' => $request->request_date,
                'expire' => $request->last_interest_date,
                'id' => $request->request_id,
                'in_transit' => $request->request_status !== 'IN_PROCESS',
                'item_id' => $request->mms_id,
                'location' => $request->pickup_location,
                'processed' => $request->item_policy === 'InterlibraryLoan'
                    && $request->request_status !== 'NOT_STARTED',
                'title' => $request->title,
            ];
        }
        return $holdList;
    }

    /**
     * Get Patron ILL Requests
     *
     * This is responsible for retrieving all ILL requests by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     *
     * @return mixed        Array of the patron's ILL requests
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getMyILLRequests($patron)
    {
        $xml = $this->makeRequest('/users/' . rawurlencode($patron['id']) . '/requests');
        $holdList = [];
        for ($i = 0; $i < count($xml->user_requests); $i++) {
            $request = $xml->user_requests[$i];
            if (
                !isset($request->item_policy)
                || $request->item_policy !== 'InterlibraryLoan'
            ) {
                continue;
            }
            $holdList[] = [
                'create' => $request->request_date,
                'expire' => $request->last_interest_date,
                'id' => $request->request_id,
                'in_transit' => $request->request_status !== 'IN_PROCESS',
                'item_id' => $request->mms_id,
                'location' => $request->pickup_location,
                'processed' => $request->item_policy === 'InterlibraryLoan'
                    && $request->request_status !== 'NOT_STARTED',
                'title' => $request->title,
            ];
        }
        return $holdList;
    }

    /**
     * Show warning when canceling holds
     *
     * @return bool
     */
    public function showHoldsCancelWarning(): bool
    {
        return true;
    }

    /**
     * Get transactions of the current patron.
     *
     * @param array $patron The patron array from patronLogin
     * @param array $params Parameters
     *
     * @return array Transaction information as array.
     *
     * @author Michael Birkner
     */
    public function getMyTransactions($patron, $params = [])
    {
        $parentTransactions = parent::getMyTransactions($patron, $params);
        foreach ($parentTransactions['records'] as &$record) {
            // Remove dueStatus from the record as it is determined only by date, but with bad date parsing and we
            // determine it in MultiBackend driver later anyway
            unset($record['dueStatus']);
        }
        return $parentTransactions;
    }
}
