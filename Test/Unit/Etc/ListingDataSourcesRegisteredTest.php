<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An admin listing whose data source uses Magento's generic grid data provider only works if that
 * data source name is registered with the grid collection factory in etc/di.xml. A missing entry
 * passes every schema check and only shows up as "Not registered handle ..." on the page itself,
 * which is how the Purchase Funnel Report shipped broken.
 */
class ListingDataSourcesRegisteredTest extends TestCase
{
    private const string GENERIC_PROVIDER = DataProvider::class;

    public function testEveryGenericListingDataSourceIsRegisteredInDi(): void
    {
        $moduleDir = dirname(__DIR__, 3);
        $di = simplexml_load_file($moduleDir . '/etc/di.xml');
        self::assertNotFalse($di);

        $registered = [];
        $items = $di->xpath(
            '/config/type[@name="Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory"]'
            . '/arguments/argument[@name="collections"]/item'
        );
        self::assertIsArray($items);
        foreach ($items as $item) {
            $registered[] = (string) $item['name'];
        }

        $files = glob($moduleDir . '/view/adminhtml/ui_component/*_listing.xml');
        self::assertIsArray($files);
        self::assertNotEmpty($files);

        $checked = 0;
        foreach ($files as $file) {
            $listing = simplexml_load_file($file);
            self::assertNotFalse($listing);
            foreach ($listing->dataSource as $dataSource) {
                $providerClasses = $dataSource->xpath('argument[@name="dataProvider"]/argument[@name="class"]');
                self::assertIsArray($providerClasses);
                if (trim((string) ($providerClasses[0] ?? '')) !== self::GENERIC_PROVIDER) {
                    continue;
                }
                ++$checked;
                self::assertContains(
                    (string) $dataSource['name'],
                    $registered,
                    basename($file) . ' uses a data source that etc/di.xml does not register'
                );
            }
        }

        self::assertContains('ordo_funnelreport_listing_data_source', $registered);
        self::assertGreaterThan(10, $checked);
    }
}
