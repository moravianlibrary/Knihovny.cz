<?php

namespace KnihovnyCz\AjaxHandler;

use KnihovnyCz\ILS\Logic\Holdings as HoldingsLogic;
use Laminas\Mvc\Controller\Plugin\Params;
use VuFind\AjaxHandler\AbstractBase;
use VuFind\I18n\TranslatableString;
use VuFind\I18n\Translator\TranslatorAwareInterface;
use VuFind\I18n\Translator\TranslatorAwareTrait;
use VuFind\ILS\Connection;
use VuFind\ILS\Logic\AvailabilityStatus;
use VuFind\ILS\Logic\Holds as Holds;
use VuFind\Session\Settings as SessionSettings;
use VuFind\View\Helper\Root\RecordLinker as RecordLinker;

/**
 * Class Get Holding
 *
 * @category VuFind
 * @package  KnihovnyCz\AjaxHandler
 * @author   Vaclav Rosecky <vaclav.rosecky@mzk.cz>
 * @license  https://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://knihovny.cz Main Page
 */
class GetHolding extends AbstractBase implements TranslatorAwareInterface
{
    use TranslatorAwareTrait;

    /**
     * ILS connection
     *
     * @var Connection
     */
    protected $ils;

    /**
     * Holds logic
     *
     * @var Holds
     */
    protected $holds;

    /**
     * Record link helper
     *
     * @var RecordLinker
     */
    protected $recordLinker;

    /**
     * Holdings logic helper
     *
     * @var HoldingsLogic
     */
    protected HoldingsLogic $holdingsLogic;

    /**
     * Constructor
     *
     * @param SessionSettings $ss            Session settings
     * @param Holds           $holds         Hold logic
     * @param RecordLinker    $recordLinker  Record link
     * @param HoldingsLogic   $holdingsLogic Holdings logic
     */
    public function __construct(
        SessionSettings $ss,
        Holds $holds,
        RecordLinker $recordLinker,
        HoldingsLogic $holdingsLogic
    ) {
        $this->sessionSettings = $ss;
        $this->holds = $holds;
        $this->recordLinker = $recordLinker;
        $this->holdingsLogic = $holdingsLogic;
    }

    /**
     * Handle a request.
     *
     * @param Params $params Parameter helper from controller
     *
     * @return array [response data, HTTP status code]
     * @throws \Exception
     */
    public function handleRequest(Params $params)
    {
        $this->disableSessionWrites(); // avoid session write timing bug
        $id = $params->fromPost('id', $params->fromQuery('id', null));
        $childrenId = $params->fromPost('childrenId', $params->fromQuery('childrenId', null));
        $source = explode('.', $id)[0];
        $options = [];
        $year = $params->fromPost('year', $params->fromQuery('year', null));
        if ($year != null) {
            $options['year'] = $year;
        }
        $volume = $params->fromPost('volume', $params->fromQuery('volume', null));
        if ($volume != null) {
            $options['volume'] = $volume;
        }
        $holding = $this->holds->getHoldings($id, null, $options);
        $copy = [];
        $labels = [
            HoldingsLogic::STATUS_NOT_AVAILABLE => 'danger',
            HoldingsLogic::STATUS_AVAILABLE => 'success',
            HoldingsLogic::STATUS_TEMPORARY_NOT_AVAILABLE => 'warning',
            HoldingsLogic::STATUS_UNKNOWN => 'default',
            HoldingsLogic::STATUS_UNDECIDABLE => '',
        ];
        // ungroup holdings and set link
        foreach ($holding['holdings'] as $location => $hold) {
            foreach ($hold['items'] as $item) {
                if (isset($item['link'])) {
                    $link = $item['link'];
                    if ($childrenId != null && is_array($link)) {
                        $link['record'] = $childrenId;
                    }
                    $item['link'] = $this->recordLinker->getRequestUrl($link);
                }
                /**
                 * Availability status object
                 *
                 * @var AvailabilityStatus $availability
                 */
                $availability = $item['availability'];
                $status = $availability->getStatusDescription();
                $tokens = $availability->getStatusDescriptionTokens();
                $item['availability'] = $availability->isAvailable();
                $holdingStatus = $this->holdingsLogic->getAvailabilityByStatus($status);
                $item['label'] = $labels[$holdingStatus] ?? 'default';
                $item['status'] = $this->translateWithSource($source, $status, 'HoldingStatus', $tokens);

                if (isset($item['linkText'])) {
                    $linkText = $item['linkText'];
                    if (isset($item['link'])) {
                        [$link, $anchor] = explode('#', $item['link']);
                        $item['link'] = $link . '&linkText=' . $linkText . '#' . $anchor;
                    }
                    $linkText = $this->translateWithSource(
                        $source,
                        $item['linkText'],
                        'HoldingLinkText'
                    );
                    $item['linkText'] = $linkText;
                }
                if (is_a($item['location'], TranslatableString::class)) {
                    $item['location'] = $item['location']->getDisplayString();
                }
                if (is_a($item['status'], TranslatableString::class)) {
                    $item['status'] = $item['status']->getDisplayString();
                }
                array_push($copy, $item);
            }
        }
        $response = [
            'status' => 'OK',
            'filters' => $holding['filters'] ?? [],
            'holding' => $copy,
        ];
        return $this->formatResponse($response, 200);
    }

    /**
     * Translate with ILS source and domain
     *
     * @param string $source ILS driver source identifier
     * @param string $text   Text to translation
     * @param string $domain Translation domain
     * @param array  $tokens Tokens for translation
     *
     * @return string
     */
    protected function translateWithSource(
        string $source,
        string $text,
        string $domain,
        array $tokens = []
    ): string {
        if (str_contains($text, '::')) {
            [$domain, $text] = explode('::', $text, 2);
        }
        $translated = $this->translateString(
            $source . '_' . $text,
            $tokens,
            $text,
            $domain
        );
        if ($translated == $text) {
            $translated = $this->translateString(
                $text,
                $tokens,
                $text,
                $domain
            );
        }
        return $translated;
    }
}
