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
use Magento\Newsletter\Model\SubscriptionManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\BackgroundJob\NewsletterConsentJob;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use PHPUnit\Framework\TestCase;

/**
 * Joining and leaving Magento's own newsletter against a real database (docs/adr/0159), and the
 * job for customers who joined before. Needs `ordo_channels/email/newsletter_consent` on (default)
 * and no newsletter confirmation.
 */
class NewsletterConsentTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private ConsentManager $consentManager;
    private SubscriptionManagerInterface $subscriptionManager;
    private int $storeId;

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
        $this->subscriptionManager = self::$objectManager->get(SubscriptionManagerInterface::class);
        $this->storeId = (int) self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()?->getId();
        // Everything the job writes for customers this test did not create is rolled back.
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testJoiningAndLeavingTheNewsletterChangesTheConsent(): void
    {
        $customerId = $this->createCustomer();
        self::assertFalse($this->isAllowed($customerId));

        $this->subscriptionManager->subscribeCustomer($customerId, $this->storeId);
        self::assertTrue($this->isAllowed($customerId));

        $this->subscriptionManager->unsubscribeCustomer($customerId, $this->storeId);
        self::assertFalse($this->isAllowed($customerId));

        self::assertSame(
            [['1', 'newsletter'], ['0', 'newsletter']],
            array_map('array_values', $this->connection->fetchAll(
                $this->connection->select()
                    ->from($this->connection->getTableName('ordo_customer_consent_log'), ['consented', 'source'])
                    ->where('customer_id = ?', $customerId)
                    ->order('entity_id')
            ))
        );
    }

    public function testAnEmailOptOutStillWins(): void
    {
        $customerId = $this->createCustomer();
        $this->consentManager->setConsent($customerId, ConsentChannel::Email, false, 'unsubscribe_link');

        $this->subscriptionManager->subscribeCustomer($customerId, $this->storeId);

        self::assertFalse($this->isAllowed($customerId));
    }

    public function testAGuestSubscriberWhoCreatesAnAccountIsAllowed(): void
    {
        $email = uniqid('ordo-nl-', true) . '@example.com';
        $this->subscriptionManager->subscribe($email, $this->storeId);

        self::assertTrue($this->isAllowed($this->createCustomer($email)));
    }

    public function testTheJobAllowsExistingSubscribersButKeepsTheirOwnChoices(): void
    {
        $existing = $this->createSubscriberFromBefore();
        $declined = $this->createSubscriberFromBefore();
        $this->consentManager->setTopicConsent($declined, ConsentChannel::Email, ConsentTopic::Promotional, false);
        $optedOut = $this->createSubscriberFromBefore();
        $this->consentManager->setConsent($optedOut, ConsentChannel::Email, false);
        $notSubscribed = $this->createCustomer();

        $job = self::$objectManager->get(NewsletterConsentJob::class);
        self::assertMatchesRegularExpression('/^Allowed promotional emails for [1-9]\d* more customer\(s\)\.$/', $job->run());

        self::assertTrue($this->isAllowed($existing));
        self::assertFalse($this->isAllowed($declined));
        self::assertFalse($this->isAllowed($notSubscribed));
        self::assertSame(
            [],
            $this->consentManager->getTopicConsentStates($optedOut, ConsentChannel::Email)
        );
        self::assertSame('Allowed promotional emails for 0 more customer(s).', $job->run());
    }

    private function isAllowed(int $customerId): bool
    {
        return $this->consentManager->hasTopicConsent($customerId, ConsentChannel::Email, ConsentTopic::Promotional);
    }

    /**
     * Subscribed, but with no consent recorded: how a sign-up from before this feature looks.
     */
    private function createSubscriberFromBefore(): int
    {
        $customerId = $this->createCustomer();
        $this->subscriptionManager->subscribeCustomer($customerId, $this->storeId);
        $this->connection->delete(
            $this->connection->getTableName('ordo_customer_consent_topic'),
            ['customer_id = ?' => $customerId]
        );

        return $customerId;
    }

    private function createCustomer(?string $email = null): int
    {
        /** @var CustomerInterface $customer */
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail($email ?? uniqid('ordo-nl-', true) . '@example.com')
            ->setFirstname('Newsletter')
            ->setLastname('Customer')
            ->setStoreId($this->storeId)
            ->setWebsiteId(1);

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }
}
