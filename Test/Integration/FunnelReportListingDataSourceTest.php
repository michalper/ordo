<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Purchase Funnel Report admin page showed "Not registered handle
 * ordo_funnelreport_listing_data_source" instead of its grid: the listing's data source was never
 * registered with Magento's grid collection factory. This builds the listing's data provider
 * exactly as ordo_funnelreport_listing.xml declares it, with real DI and the real database, and
 * reads its data the way the grid's first request does.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/FunnelReportListingDataSourceTest.php
 */
class FunnelReportListingDataSourceTest extends TestCase
{
    private const string DATE = '2001-02-03';

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('ordo_funnel_daily_stats'),
            ['date = ?' => self::DATE]
        );
    }

    public function testListingDataSourceReturnsTheStoredDailyRows(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert($resource->getTableName('ordo_funnel_daily_stats'), [
            'date' => self::DATE,
            'product_view_visitors' => 40,
            'cart_add_visitors' => 10,
            'checkout_start_visitors' => 5,
        ]);

        $dataProvider = self::$objectManager->create(DataProvider::class, [
            'name' => 'ordo_funnelreport_listing_data_source',
            'primaryFieldName' => 'entity_id',
            'requestFieldName' => 'entity_id',
        ]);

        $data = $dataProvider->getData();

        self::assertGreaterThanOrEqual(1, $data['totalRecords']);
        $rows = array_values(array_filter(
            $data['items'],
            static fn (array $item): bool => ($item['date'] ?? null) === self::DATE
        ));
        self::assertCount(1, $rows);
        self::assertSame(40, (int) $rows[0]['product_view_visitors']);
        self::assertSame(10, (int) $rows[0]['cart_add_visitors']);
    }
}
