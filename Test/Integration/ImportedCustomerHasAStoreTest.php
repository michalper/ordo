<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\CustomerStoreResolver;
use PHPUnit\Framework\TestCase;

/**
 * Magento's customer import saves store 0 when the file names no store view.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ImportedCustomerHasAStoreTest.php
 */
class ImportedCustomerHasAStoreTest extends TestCase
{
    use MakesStoreScopedCronTrait;

    public function testTheCustomerBelongsToTheDefaultStoreOfTheWebsite(): void
    {
        $this->connection->update(
            $this->resource->getTableName('customer_entity'),
            ['store_id' => 0],
            ['entity_id = ?' => $this->customerId]
        );

        $filter = self::$objectManager->get(CustomerStoreFilter::class);
        self::assertSame(
            [$this->customerId],
            $filter->keep([$this->customerId, $this->otherCustomerId], [$this->storeId])
        );

        $this->runStoreScopedCron(
            TagInactiveCustomers::class,
            'isLifecycleEmailsEnabled',
            // Only the two customers of this test registered that long ago.
            ['getWinBackInactiveDays' => 9000]
        );
        $tagged = $this->connection->select()
            ->from($this->resource->getTableName('ordo_customer_tag'), ['customer_id'])
            ->where('tag = ?', TagInactiveCustomers::TAG_INACTIVE)
            ->where('customer_id IN (?)', [$this->customerId, $this->otherCustomerId]);
        self::assertSame([$this->customerId], array_map('intval', $this->connection->fetchCol($tagged)));

        $repository = self::$objectManager->create(CustomerRepositoryInterface::class);
        self::assertSame(
            $this->storeId,
            self::$objectManager->get(CustomerStoreResolver::class)
                ->resolveStoreId($repository->getById($this->customerId))
        );
    }
}
