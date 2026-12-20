<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Model\Customer;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Cron\SendSalesRepDigest;
use Ordo\Automation\Setup\Patch\Data\AddSalesRepAttributes;
use Ordo\Automation\Test\Integration\Fixture\RecordingReminderEmailSender;
use PHPUnit\Framework\TestCase;

/**
 * The digest's own query against the real customer EAV tables: tagged customers with a rep
 * email are grouped under that rep, customers without one are left out.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SendSalesRepDigestTest.php
 */
class SendSalesRepDigestTest extends TestCase
{
    private const string CONFIG_PATH_ENABLED = 'ordo_b2b/sales_rep/digest_enabled';

    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    private string $repEmail;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    protected function setUp(): void
    {
        $this->repEmail = 'rep-' . bin2hex(random_bytes(4)) . '@example.com';
        self::$objectManager->get(ConfigWriter::class)->save(self::CONFIG_PATH_ENABLED, 1);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        if ($this->customerIds !== []) {
            $connection->delete($resource->getTableName('ordo_customer_tag'), ['customer_id IN (?)' => $this->customerIds]);
            $connection->delete($resource->getTableName('customer_entity'), ['entity_id IN (?)' => $this->customerIds]);
        }
        self::$objectManager->get(ConfigWriter::class)->delete(self::CONFIG_PATH_ENABLED);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    private function createCustomer(string $firstname, ?string $repEmail, string $tag): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->insert($resource->getTableName('customer_entity'), [
            'website_id' => 1,
            'email' => 'digest-' . bin2hex(random_bytes(6)) . '@example.com',
            'group_id' => 1,
            'store_id' => 1,
            'firstname' => $firstname,
            'lastname' => 'Digest',
        ]);
        $customerId = (int) $connection->lastInsertId($resource->getTableName('customer_entity'));
        $this->customerIds[] = $customerId;

        if ($repEmail !== null) {
            $attribute = self::$objectManager->get(EavConfig::class)
                ->getAttribute(Customer::ENTITY, AddSalesRepAttributes::ATTRIBUTE_REP_EMAIL);
            $connection->insert($attribute->getBackendTable(), [
                'attribute_id' => (int) $attribute->getAttributeId(),
                'entity_id' => $customerId,
                'value' => $repEmail,
            ]);
        }
        $connection->insert($resource->getTableName('ordo_customer_tag'), ['customer_id' => $customerId, 'tag' => $tag]);

        return $customerId;
    }

    public function testGroupsTaggedCustomersWithARepUnderThatRep(): void
    {
        $inactive = $this->createCustomer('Anna', $this->repEmail, 'inactive');
        $churn = $this->createCustomer('Bartek', $this->repEmail, 'churn_risk');
        $this->createCustomer('Celina', null, 'inactive');
        $this->createCustomer('Damian', $this->repEmail, 'vip');

        $sender = self::$objectManager->create(RecordingReminderEmailSender::class);
        self::$objectManager->create(SendSalesRepDigest::class, ['emailSender' => $sender])->execute();

        self::assertArrayHasKey($this->repEmail, $sender->sent);
        $vars = $sender->sent[$this->repEmail]['vars'];
        self::assertSame('ordo_sales_rep_digest', $sender->sent[$this->repEmail]['template']);
        self::assertSame([['name' => "Anna Digest (#{$inactive})"]], $vars['customer_names']);
        self::assertSame([], $vars['at_risk_customer_names']);
        self::assertSame([['name' => "Bartek Digest (#{$churn})"]], $vars['churn_risk_customer_names']);
        self::assertSame(2, $vars['total_count']);
    }
}
