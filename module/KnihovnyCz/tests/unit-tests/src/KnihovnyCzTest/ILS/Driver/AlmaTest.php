<?php

declare(strict_types=1);

namespace KnihovnyCzTest\ILS\Driver;

use KnihovnyCz\ILS\Driver\Alma;
use VuFind\I18n\TranslatableString;

/**
 * Class AlmaTest
 *
 * @category Knihovny.cz
 * @package  Tests
 * @author   Josef Moravec <moravec@mzk.cz>
 * @license  https://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://knihovny.cz Main Page
 */
class AlmaTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Patron ID used in fixtures
     *
     * @var string
     */
    protected const PATRON_ID = '123456';

    /**
     * Default driver configuration
     *
     * @var array
     */
    protected array $defaultDriverConfig = [
        'Catalog' => [
            'apiBaseUrl' => 'http://localhost/v1',
            'apiKey' => 'key123',
        ],
    ];

    /**
     * Driver under test
     *
     * @var Alma&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $driver;

    /**
     * Recorded makeRequest calls (list of argument arrays)
     *
     * @var array
     */
    protected array $requests = [];

    /**
     * Test patronLogin with the default ("vufind") login method
     *
     * @return void
     */
    public function testPatronLogin(): void
    {
        $this->createDriver(['/users/' . self::PATRON_ID => 'user.xml']);

        $result = $this->driver->patronLogin(self::PATRON_ID, 'secret');

        $this->assertEquals(
            [
                'id' => self::PATRON_ID,
                'email' => 'jan.novak@example.com',
                'firstname' => 'Jan',
                'lastname' => 'Novák',
                'major' => null,
                'college' => null,
                'cat_username' => self::PATRON_ID,
                'cat_password' => 'secret',
            ],
            $result
        );
        $this->assertCount(1, $this->requests);
        [$path, $paramsGet, , $method, , , $allowedErrors, $returnStatus] = $this->requests[0];
        $this->assertEquals('/users/' . self::PATRON_ID, $path);
        $this->assertEquals(
            ['user_id_type' => 'all_unique', 'view' => 'full', 'expand' => 'none'],
            $paramsGet
        );
        $this->assertEquals('GET', $method);
        $this->assertEquals([400], $allowedErrors);
        $this->assertTrue($returnStatus);
    }

    /**
     * Test patronLogin returns null when Alma does not know the user
     *
     * @return void
     */
    public function testPatronLoginUnknownUser(): void
    {
        $this->createDriver(['/users/' . self::PATRON_ID => 'user.xml'], 400);
        $this->assertNull($this->driver->patronLogin(self::PATRON_ID, 'secret'));
    }

    /**
     * Test getMyProfile
     *
     * @return void
     */
    public function testGetMyProfile(): void
    {
        $this->createDriver(['/users/' . self::PATRON_ID => 'user.xml']);
        $result = $this->driver->getMyProfile(['id' => self::PATRON_ID]);
        $this->assertInstanceOf(TranslatableString::class, $result['group']);
        $this->assertEquals(
            [
                'firstname' => 'Jan',
                'lastname' => 'Novák',
                'birthdate' => '1980-01-01',
                'address1' => 'Ukázková 1',
                'address2' => '',
                'city' => 'Praha 1',
                'country' => 'CZE',
                'zip' => '11000',
                'phone' => '600000000',
                'mobile_phone' => null,
                'expiration_date' => null,
                'group' => new TranslatableString('04', 'sk. Z/ZU/ZV'),
                'home_library' => null,
                'address3' => '',
                'group_code' => '04',
                'email' => 'jan.novak@example.com',
            ],
            $result
        );
        $this->assertEquals('/users/' . self::PATRON_ID, $this->requests[0][0]);
    }

    /**
     * Test getMyTransactions
     *
     * @return void
     */
    public function testGetMyTransactions(): void
    {
        $this->createDriver(['/users/' . self::PATRON_ID . '/loans' => 'loans.xml']);

        $result = $this->driver->getMyTransactions(['id' => self::PATRON_ID]);

        $this->assertEquals(1, (int)$result['count']);
        $this->assertCount(1, $result['records']);
        $loan = $result['records'][0];

        // Check the due status is not present
        $this->assertArrayNotHasKey('dueStatus', $loan);

        $this->assertEquals('3. 12. 2026 23:59', $loan['duedate']);
        $this->assertEquals('990018736900109902', $loan['id']);
        $this->assertEquals('2660776809', $loan['barcode']);
        $this->assertEquals('2015', $loan['publication_year']);
        $this->assertTrue($loan['renewable']);
        $this->assertEquals(
            'Zero to one : notes on startups, or, how to build the future / Peter Thiel with Blake Masters',
            $loan['title']
        );
        $this->assertEquals('4033517470009902', $loan['item_id']);

        $this->assertInstanceOf(TranslatableString::class, $loan['institution_name']);
        $this->assertEquals('STK', (string)$loan['institution_name']);
        $this->assertEquals('Fond NTK', $loan['institution_name']->getDisplayString());

        $this->assertInstanceOf(TranslatableString::class, $loan['borrowingLocation']);
        $this->assertEquals('SC_CHECKOUT', trim((string)$loan['borrowingLocation']));
        $this->assertEquals(
            'Self check - výpůjčky',
            $loan['borrowingLocation']->getDisplayString()
        );

        // Check request parameters (defaults: sort by checkout date desc)
        [$path, $paramsGet] = $this->requests[0];
        $this->assertEquals('/users/' . self::PATRON_ID . '/loans', $path);
        $this->assertEquals(
            [
                'limit' => 50,
                'offset' => 0,
                'order_by' => 'loan_date',
                'direction' => 'DESC',
                'expand' => 'renewable',
            ],
            $paramsGet
        );
    }

    /**
     * Test sorting and paging parameters of getMyTransactions
     *
     * @return void
     */
    public function testGetMyTransactionsParams(): void
    {
        $this->createDriver(['/users/' . self::PATRON_ID . '/loans' => 'loans.xml']);

        $this->driver->getMyTransactions(
            ['id' => self::PATRON_ID],
            ['sort' => 'title asc', 'limit' => 10, 'page' => 3]
        );

        $this->assertEquals(
            [
                'limit' => 10,
                'offset' => 20,
                'order_by' => 'title',
                'direction' => 'ASC',
                'expand' => 'renewable',
            ],
            $this->requests[0][1]
        );
    }

    /**
     * Create driver with mocked makeRequest returning fixtures by request path
     *
     * @param array $fixtures Map of API path => fixture file name
     * @param int   $status   HTTP status returned when status is requested
     *
     * @return void
     */
    protected function createDriver(array $fixtures, int $status = 200): void
    {
        $this->requests = [];
        $dateConverter = new \VuFind\Date\Converter(
            [
                'displayDateFormat' => 'j. n. Y',
                'displayTimeFormat' => 'H:i',
                'timezone' => 'Europe/Prague',
            ]
        );
        $this->driver = $this->getMockBuilder(Alma::class)
            ->setConstructorArgs([$dateConverter])
            ->onlyMethods(['makeRequest', 'debug'])
            ->getMock();
        $this->driver->setConfig($this->defaultDriverConfig);
        $cache = new \Laminas\Cache\Storage\Adapter\Memory();
        $cache->setOptions(['memory_limit' => -1]);
        $this->driver->setCacheStorage($cache);
        $this->driver->method('makeRequest')->willReturnCallback(
            function (...$args) use ($fixtures, $status) {
                $this->requests[] = array_pad($args, 8, null);
                $path = $args[0];
                if (!isset($fixtures[$path])) {
                    $this->fail("Unexpected API request: $path");
                }
                $xml = simplexml_load_string($this->getFixture($fixtures[$path]));
                return ($args[7] ?? false) ? [$xml, $status] : $xml;
            }
        );
        $this->driver->init();
    }

    /**
     * Load Alma fixture
     *
     * @param string $filename Fixture file name
     *
     * @return string
     */
    protected function getFixture(string $filename): string
    {
        $file = realpath(
            __DIR__ . '/../../../../../../tests/fixtures/alma/' . $filename
        );
        if (!$file || !is_readable($file)) {
            throw new \RuntimeException("Unable to load fixture file: $filename");
        }
        // makeRequest strips the default namespace, do the same here
        return str_replace('xmlns=', 'ns=', file_get_contents($file));
    }
}
