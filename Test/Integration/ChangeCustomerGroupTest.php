<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use PHPUnit\Framework\TestCase;

/**
 * The "Change the customer group" action on a real customer: the group changes, everything else on
 * the account stays. Everything lives in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ChangeCustomerGroupTest.php
 */
class ChangeCustomerGroupTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private string $customerTable;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $resource->getConnection();
        $this->customerTable = $resource->getTableName('customer_entity');
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testOnlyTheGroupChanges(): void
    {
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $address = self::$objectManager->get(AddressInterfaceFactory::class)->create()
            ->setFirstname('Anna')->setLastname('Nowak')->setStreet(['Main 1'])->setCity('Warsaw')
            ->setPostcode('00-001')->setCountryId('PL')->setTelephone('1')
            ->setIsDefaultBilling(true)->setIsDefaultShipping(true);
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create()
            ->setEmail(uniqid('ordo-group-') . '@example.test')
            ->setFirstname('Anna')->setLastname('Nowak')->setGroupId(1)
            ->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId())
            ->setAddresses([$address]);
        $id = (int) $repository->save($customer)->getId();
        // Remembered by this process, then changed by another one.
        $repository->getById($id);
        $this->connection->update($this->customerTable, ['lastname' => 'Kowalska'], ['entity_id = ?' => $id]);

        $context = ['customer_id' => $id];
        self::$objectManager->get(ActionPool::class)->get('change_customer_group')
            ->execute($context, ['group_id' => '2']);

        self::assertSame(
            ['group_id' => '2', 'lastname' => 'Kowalska'],
            array_map(strval(...), $this->connection->fetchRow(
                $this->connection->select()->from($this->customerTable, ['group_id', 'lastname'])->where('entity_id = ?', $id)
            ))
        );
        $saved = $repository->getById($id);
        self::assertCount(1, $saved->getAddresses());
        self::assertNotNull($saved->getDefaultBilling());
        self::assertNotNull($saved->getDefaultShipping());
    }
}
