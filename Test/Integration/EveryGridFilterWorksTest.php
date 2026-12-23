<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * Applies every filter declared in every admin listing to the listing's real collection. A column
 * that is joined or calculated breaks its filter with an SQL error (unknown or ambiguous column)
 * that nothing else notices until an admin uses it.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/EveryGridFilterWorksTest.php
 */
class EveryGridFilterWorksTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    public function testEveryDeclaredFilterRunsInTheDatabase(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/view/adminhtml/ui_component/*_listing.xml');
        self::assertIsArray($files);

        $checked = 0;
        $broken = [];
        foreach ($files as $file) {
            $listing = simplexml_load_file($file);
            self::assertNotFalse($listing);
            foreach ($listing->xpath('//column[settings/filter[. != "false"]]') ?: [] as $column) {
                $name = (string) $column['name'];
                try {
                    $this->filter(basename($file, '.xml'), $name, (string) $column->settings->filter);
                } catch (\Throwable $e) {
                    $broken[] = basename($file) . ' ' . $name . ': ' . $e->getMessage();
                }
                $checked++;
            }
        }

        self::assertGreaterThan(150, $checked);
        self::assertSame([], $broken);
    }

    private function filter(string $listing, string $column, string $type): void
    {
        $collection = self::$objectManager->get(CollectionFactory::class)->getReport($listing . '_data_source');
        foreach (match ($type) {
            'text' => [['like' => '%1%']],
            'textRange' => [['gteq' => '1'], ['lteq' => '2']],
            'dateRange' => [['gteq' => '2020-01-01 00:00:00'], ['lteq' => '2020-01-02 23:59:59']],
            default => [['eq' => '1']],
        } as $condition) {
            $collection->addFieldToFilter($column, $condition);
        }

        // EXPLAIN makes the database check the whole statement without reading the rows.
        foreach ([$collection->getSelect(), $collection->getSelectCountSql()] as $select) {
            $collection->getConnection()->fetchAll('EXPLAIN ' . $select->assemble());
        }
    }
}
