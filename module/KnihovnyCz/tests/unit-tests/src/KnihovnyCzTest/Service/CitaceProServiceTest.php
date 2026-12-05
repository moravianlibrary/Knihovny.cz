<?php

declare(strict_types=1);

namespace KnihovnyCzTest\Service;

use KnihovnyCz\Service\CitaceProService;

/**
 * Class CitaceProServiceTest
 *
 * @category KnihovnyCz
 * @package  Service
 * @author   Josef Moravec <moravec@mzk.cz>
 * @license  http://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://knihovny.cz Main Page
 */
class CitaceProServiceTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Create service with mocked single citation retrieval
     *
     * @param array $citations Map of record id => citation (null means missing citation)
     *
     * @return CitaceProService
     */
    protected function createService(array $citations): CitaceProService
    {
        $service = $this->getMockBuilder(CitaceProService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCitation'])
            ->getMock();
        $service->method('getCitation')->willReturnCallback(
            function (string $id) use ($citations): string {
                if (($citations[$id] ?? null) === null) {
                    throw new \Exception('Citation not found');
                }
                return $citations[$id];
            }
        );
        $translator = $this->createMock(\Laminas\I18n\Translator\Translator::class);
        $translator->method('getLocale')->willReturn('cs');
        $service->setTranslator($translator);
        return $service;
    }

    /**
     * Test that citations are sorted alphabetically (with Czech collation) and
     * missing citations are placed at the end in original order.
     *
     * @return void
     */
    public function testGetCitationsSortsAndPutsMissingAtEnd(): void
    {
        $service = $this->createService(
            [
                'Solr|1' => '<p><b>ČAPEK</b>, Karel. <i>Válka s mloky</i>.</p>',
                'Solr|2' => null,
                'Solr|3' => '<p><b>CHALUPA</b>, Jan. <i>Kniha</i>.</p>',
                'Solr|4' => '<p><b>ADAMEC</b>, Petr. <i>Titul</i>.</p>',
                'Solr|5' => null,
                'Solr|6' => '<p><b>CIBULKA</b>, Aleš. <i>Titul</i>.</p>',
                'Solr|7' => '<p><i>Bravo</i>. S.l.: Multisonic, 2002.</p>',
            ]
        );

        $result = $service->getCitations(['Solr|1', 'Solr|2', 'Solr|3', 'Solr|4', 'Solr|5', 'Solr|6', 'Solr|7']);

        // Czech collation: A < C < Č < CH
        $this->assertSame(
            ['Solr|4', 'Solr|7', 'Solr|6', 'Solr|1', 'Solr|3', 'Solr|2', 'Solr|5'],
            array_column($result, 'id')
        );
        $this->assertFalse($result[5]['content']);
        $this->assertFalse($result[6]['content']);
        $this->assertNull($result[5]['source']);
        $this->assertSame('Solr', $result[0]['source']);
    }

    /**
     * Test empty input
     *
     * @return void
     */
    public function testGetCitationsEmpty(): void
    {
        $this->assertSame([], $this->createService([])->getCitations([]));
    }
}
