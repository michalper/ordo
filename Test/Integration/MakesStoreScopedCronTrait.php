<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\StoreSettingGroups;

/**
 * A feature that is on for the default store view and off for a second one. A test installation has
 * only one store view, so the admin store (ID 0) stands in for the second, together with the admin
 * website: store 0 on a real website means its default store view. Everything lives in one
 * transaction that is rolled back.
 */
trait MakesStoreScopedCronTrait
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private int $storeId;

    /** @var int customer of the store view where the feature is on */
    private int $customerId;

    /** @var int customer of the store view where it is off */
    private int $otherCustomerId;

    /** @var int[] customers who got an email or a campaign trigger */
    private array $reached = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();

        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertNotNull($store);
        $this->storeId = (int) $store->getId();
        $this->customerId = $this->createCustomer($this->storeId);
        $this->otherCustomerId = $this->createCustomer(0);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    private function createCustomer(int $storeId): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-store-', true) . '@example.com')
            ->setFirstname('Store')
            ->setLastname('Settings')
            ->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        // The birthday is today in the store's time zone, as the cron counts it.
        $storeToday = self::$objectManager->get(TimezoneInterface::class)->date();
        $this->connection->update(
            $this->resource->getTableName('customer_entity'),
            [
                'store_id' => $storeId,
                'created_at' => '2000-01-01 12:00:00',
                'dob' => $storeToday->format('2000-m-d'),
            ] + ($storeId === 0 ? ['website_id' => 0] : []),
            ['entity_id = ?' => $customerId]
        );

        return $customerId;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @param class-string $class
     * @param array<string, int> $settings value by Config getter
     */
    private function runStoreScopedCron(string $class, string $enabledMethod, array $settings = []): void
    {
        $config = $this->createStub(Config::class);
        $config->method($enabledMethod)->willReturnCallback(static fn (?int $storeId): bool => $storeId !== 0);
        foreach ($settings as $method => $value) {
            $config->method($method)->willReturn($value);
        }

        $realStoreManager = self::$objectManager->get(StoreManagerInterface::class);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(
            [$realStoreManager->getStore($this->storeId), $realStoreManager->getStore(0)]
        );

        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasTopicConsentForCustomers')->willReturn([]);
        $emailSender = $this->createStub(ReminderEmailSender::class);
        $emailSender->method('getStore')->willReturn($realStoreManager->getStore($this->storeId));
        $emails = [];
        $emailSender->method('send')->willReturnCallback(
            static function (string $template, array $vars, string $email) use (&$emails): void {
                $emails[] = $email;
            }
        );
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (string $trigger, array $context): void {
                $this->reached[] = (int) $context['customer_id'];
            }
        );
        $dispatcher->method('dispatchScheduledTrigger')->willReturnCallback(
            function (int $campaignId, array $context): void {
                $this->reached[] = (int) $context['customer_id'];
            }
        );

        $constructor = new \ReflectionMethod($class, '__construct');
        $names = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());
        self::$objectManager->create($class, array_intersect_key([
            'config' => $config,
            'storeSettingGroups' => new StoreSettingGroups($storeManager),
            'consentManager' => $consentManager,
            'emailSender' => $emailSender,
            'campaignDispatcher' => $dispatcher,
        ], array_flip($names)))->execute();

        if ($emails !== []) {
            $select = $this->connection->select()
                ->from($this->resource->getTableName('customer_entity'), ['entity_id'])
                ->where('email IN (?)', $emails);
            $this->reached = array_map('intval', $this->connection->fetchCol($select));
        }
    }

    private function assertOnlyTheFirstCustomerWasReached(): void
    {
        self::assertContains($this->customerId, $this->reached);
        self::assertNotContains($this->otherCustomerId, $this->reached);
    }
}
