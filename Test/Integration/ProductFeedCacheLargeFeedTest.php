<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ProductFeed\ProductFeedCacheWriter;
use PHPUnit\Framework\TestCase;

/**
 * A real catalogue feed is far bigger than 64 KB. Writing one through the real cache writer into
 * the real table must store it whole - with a TEXT column MySQL cut it at 65,535 bytes and the
 * served feed ended mid-item.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ProductFeedCacheLargeFeedTest.php
 */
class ProductFeedCacheLargeFeedTest extends TestCase
{
    private const string FEED_CODE = 'itest_large_feed';
    private const int STORE_ID = 1;

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        foreach (['ordo_product_feed_cache', 'ordo_product_feed_run_log'] as $table) {
            $connection->delete($resource->getTableName($table), ['feed_code = ?' => self::FEED_CODE]);
        }
    }

    public function testFeedLargerThan64KbIsStoredWhole(): void
    {
        $item = '<item><g:id>SKU</g:id><title>Product with a reasonably long name</title></item>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><rss><channel>'
            . str_repeat($item, 5000)
            . '</channel></rss>';
        self::assertGreaterThan(65535, strlen($xml));

        self::$objectManager->get(ProductFeedCacheWriter::class)
            ->writeSuccess(self::FEED_CODE, self::STORE_ID, $xml, 5000);

        $resource = self::$objectManager->get(ResourceConnection::class);
        $stored = $resource->getConnection()->fetchOne(
            $resource->getConnection()->select()
                ->from($resource->getTableName('ordo_product_feed_cache'), ['xml'])
                ->where('feed_code = ?', self::FEED_CODE)
                ->where('store_id = ?', self::STORE_ID)
        );

        self::assertSame($xml, $stored);
    }
}
