<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use PHPUnit\Framework\TestCase;

/**
 * Emails stopped by a permanent bounce start again when the customer's address really changes
 * through Magento's own customer save (docs/adr/0160).
 */
class StopEmailsToMissingAddressTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private ConsentManager $consentManager;
    private CustomerRepositoryInterface $customerRepository;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->consentManager = self::$objectManager->get(ConsentManager::class);
        $this->customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testAnAddressChangeStartsEmailsAgain(): void
    {
        $customerId = $this->createCustomer();
        $this->consentManager->stopBouncedEmail($customerId);
        self::assertFalse($this->isAllowed($customerId));

        $this->save($customerId, static fn (CustomerInterface $customer) => $customer->setFirstname('Other'));
        self::assertFalse($this->isAllowed($customerId));

        $this->save($customerId, fn (CustomerInterface $customer) => $customer->setEmail($this->email()));
        self::assertTrue($this->isAllowed($customerId));
    }

    public function testAnAddressChangeKeepsTheCustomersOwnOptOut(): void
    {
        $customerId = $this->createCustomer();
        $this->consentManager->setConsent($customerId, ConsentChannel::Email, false, 'unsubscribe_link');
        $this->consentManager->stopBouncedEmail($customerId);

        $this->save($customerId, fn (CustomerInterface $customer) => $customer->setEmail($this->email()));

        self::assertFalse($this->isAllowed($customerId));
    }

    private function isAllowed(int $customerId): bool
    {
        return $this->consentManager->hasConsent($customerId, ConsentChannel::Email);
    }

    /**
     * @param callable(CustomerInterface): mixed $change
     */
    private function save(int $customerId, callable $change): void
    {
        $customer = $this->customerRepository->getById($customerId);
        $change($customer);
        $this->customerRepository->save($customer);
    }

    private function createCustomer(): int
    {
        /** @var CustomerInterface $customer */
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail($this->email())->setFirstname('Bounce')->setLastname('Customer')->setWebsiteId(1);

        return (int) $this->customerRepository->save($customer)->getId();
    }

    private function email(): string
    {
        return uniqid('ordo-bounce-', true) . '@example.com';
    }
}
