<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Changing a customer's group is scored on that very save, not on the next one. The customer and the
 * rule live in one transaction that is rolled back; the setting is put back afterwards.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ScoreUsesSavedCustomerTest.php
 */
class ScoreUsesSavedCustomerTest extends TestCase
{
    private const string CONFIG_ENABLED = 'ordo_scoring/lead_scoring/enabled';

    private static ObjectManagerInterface $objectManager;

    private mixed $configBefore = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->configBefore = self::$objectManager->get(ScopeConfigInterface::class)->getValue(self::CONFIG_ENABLED);
        self::$objectManager->get(WriterInterface::class)->save(self::CONFIG_ENABLED, '1');
        $this->reloadConfig();
    }

    protected function tearDown(): void
    {
        $writer = self::$objectManager->get(WriterInterface::class);
        if (is_scalar($this->configBefore)) {
            $writer->save(self::CONFIG_ENABLED, (string) $this->configBefore);
        } else {
            $writer->delete(self::CONFIG_ENABLED);
        }
        $this->reloadConfig();
    }

    public function testAGroupChangeIsScoredOnTheSameSave(): void
    {
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        $connection->beginTransaction();
        try {
            $connection->update($resource->getTableName('ordo_score_rule'), ['enabled' => 0]);
            $connection->insert($resource->getTableName('ordo_score_rule'), [
                'attribute_code' => 'group_id',
                'operator' => 'equals',
                'value' => '2',
                'points' => 10,
                'enabled' => 1,
            ]);
            $customerId = $this->createCustomer();
            self::assertSame(0, $this->score($resource, $customerId));

            $repository->save($repository->getById($customerId)->setGroupId(2));
            self::assertSame(10, $this->score($resource, $customerId));

            $repository->save($repository->getById($customerId)->setGroupId(1));
            self::assertSame(0, $this->score($resource, $customerId));
        } finally {
            $connection->rollBack();
        }
    }

    public function testABuiltInFieldLikeTheVatNumberIsScored(): void
    {
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        $connection->beginTransaction();
        try {
            $connection->update($resource->getTableName('ordo_score_rule'), ['enabled' => 0]);
            foreach (['equals' => 10, 'not_equals' => 1] as $operator => $points) {
                $connection->insert($resource->getTableName('ordo_score_rule'), [
                    'attribute_code' => 'taxvat',
                    'operator' => $operator,
                    'value' => 'PL123',
                    'points' => $points,
                    'enabled' => 1,
                ]);
            }
            $customerId = $this->createCustomer();
            self::assertSame(1, $this->score($resource, $customerId));

            $repository->save($repository->getById($customerId)->setTaxvat('PL123'));
            self::assertSame(10, $this->score($resource, $customerId));
        } finally {
            $connection->rollBack();
        }
    }

    private function createCustomer(): int
    {
        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertNotNull($store);
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-score-', true) . '@example.com')
            ->setFirstname('Score')
            ->setLastname('Test')
            ->setGroupId(1)
            ->setStoreId((int) $store->getId())
            ->setWebsiteId((int) $store->getWebsiteId());

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }

    private function reloadConfig(): void
    {
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    private function score(ResourceConnection $resource, int $customerId): int
    {
        return (int) $resource->getConnection()->fetchOne(
            $resource->getConnection()->select()
                ->from($resource->getTableName('ordo_customer_score'), 'score')
                ->where('customer_id = ?', $customerId)
        );
    }
}
