<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Plugin\Customer\ProtectAdminOnlyCustomerAttributesPlugin;
use PHPUnit\Framework\TestCase;

/**
 * The real customer object: its setCustomAttributes() never removes anything, which a mock hides.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CustomerCannotSetOwnLimitsTest.php
 */
class CustomerCannotSetOwnLimitsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
    }

    public function testACustomerCannotChangeTheirLimitsButAnIntegrationCan(): void
    {
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-limits-', true) . '@example.com')
            ->setFirstname('Own')
            ->setLastname('Limits')
            ->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId())
            ->setCustomAttribute('ordo_credit_limit', '100');
        $customerId = (int) $repository->save($customer)->getId();

        $this->saveAs(UserContextInterface::USER_TYPE_CUSTOMER, $customerId);
        self::assertEquals(100, $this->stored($customerId, 'ordo_credit_limit'));
        self::assertNull($this->stored($customerId, 'ordo_approval_admin_email'));

        $this->saveAs(UserContextInterface::USER_TYPE_INTEGRATION, $customerId);
        self::assertEquals(987654, $this->stored($customerId, 'ordo_credit_limit'));
        self::assertSame('me@example.com', $this->stored($customerId, 'ordo_approval_admin_email'));
    }

    private function saveAs(int $userType, int $customerId): void
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);
        $plugin = self::$objectManager->create(
            ProtectAdminOnlyCustomerAttributesPlugin::class,
            ['userContext' => $userContext]
        );
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customer = $repository->getById($customerId);
        $customer->setCustomAttribute('ordo_credit_limit', '987654');
        $customer->setCustomAttribute('ordo_approval_admin_email', 'me@example.com');
        [$customer] = $plugin->beforeSave($repository, $customer);
        $repository->save($customer);
    }

    private function stored(int $customerId, string $code): mixed
    {
        self::$objectManager->get(CustomerRegistry::class)->remove($customerId);

        return self::$objectManager->get(CustomerRepositoryInterface::class)
            ->getById($customerId)->getCustomAttribute($code)?->getValue();
    }
}
