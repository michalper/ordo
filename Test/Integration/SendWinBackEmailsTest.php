<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendWinBackEmails;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Test\Integration\Fixture\RecordingCustomerMapBuilder;
use Ordo\Automation\Test\Integration\Fixture\RecordingTransportBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Real DI/DB coverage for Cron\SendWinBackEmails: real customers, real ordo_customer_tag rows,
 * real consent lookup and real CustomerMapBuilder - only the mail transport is faked
 * (RecordingTransportBuilder, same pattern as
 * PruneMessageLogSendStalledPaymentRemindersTagLoyaltyMilestonesTest), and CustomerMapBuilder is
 * wrapped only to record which customer ids it was asked to load.
 *
 * Pins the performance fix that drops already-emailed customers before loading anyone: who gets
 * an email, and with what recipient/name, must be exactly what it was before.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SendWinBackEmailsTest.php
 */
class SendWinBackEmailsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->customerIds === []) {
            return;
        }

        $resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $connection = $resourceConnection->getConnection();
        foreach (
            [
                'ordo_customer_tag',
                'ordo_trigger_outcome_log',
                'ordo_customer_consent_topic',
                'ordo_customer_consent_log',
            ] as $table
        ) {
            $connection->delete(
                $resourceConnection->getTableName($table),
                ['customer_id IN (?)' => $this->customerIds]
            );
        }

        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        foreach ($this->customerIds as $customerId) {
            try {
                $customerRepository->deleteById($customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
        }
        $this->customerIds = [];
    }

    public function testEmailsOnlyInactiveCustomersNotAlreadySentAndLoadsOnlyThem(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);

        $pendingA = $this->createCustomer('WinBackA');
        $alreadySent = $this->createCustomer('WinBackSent');
        $pendingB = $this->createCustomer('WinBackB');
        $consentManager = self::$objectManager->get(ConsentManager::class);
        foreach ([$pendingA, $alreadySent, $pendingB] as $customerId) {
            $tagManager->addTag($customerId, TagInactiveCustomers::TAG_INACTIVE);
            // Promotional is opt-in (ConsentTopic::defaultsToConsented()), so each needs an
            // explicit yes - the already-sent one too, so only the tag keeps it out.
            $consentManager->setTopicConsent($customerId, ConsentChannel::Email, ConsentTopic::Promotional, true);
        }
        $tagManager->addTag($alreadySent, SendWinBackEmails::TAG_WIN_BACK_SENT);

        $scopeConfig = self::$objectManager->create(MutableScopeConfig::class);
        $scopeConfig->setValue('ordo_automation/lifecycle/enabled', 1, ScopeInterface::SCOPE_STORE, '1');
        $config = self::$objectManager->create(Config::class, ['scopeConfig' => $scopeConfig]);

        $recordingBuilder = self::$objectManager->create(RecordingTransportBuilder::class);
        $mapBuilder = self::$objectManager->create(RecordingCustomerMapBuilder::class);
        self::$objectManager->create(SendWinBackEmails::class, [
            'config' => $config,
            'customerMapBuilder' => $mapBuilder,
            'emailSender' => self::$objectManager->create(ReminderEmailSender::class, [
                'transportBuilder' => $recordingBuilder,
            ]),
        ])->execute();

        $ours = [$pendingA, $alreadySent, $pendingB];
        $loadedOfOurs = array_values(array_intersect($mapBuilder->requestedIds, $ours));
        self::assertSame(
            [$pendingA, $pendingB],
            $loadedOfOurs,
            'The customer who already got the win-back email must not even be loaded.'
        );

        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $expectedRecipients = [];
        foreach ([$pendingA, $pendingB] as $customerId) {
            $customer = $customerRepository->getById($customerId);
            $expectedRecipients[] = [$customer->getEmail(), $customer->getFirstname()];
        }
        $sentEmail = $customerRepository->getById($alreadySent)->getEmail();

        $recipients = array_values(array_filter(
            $recordingBuilder->calls['to'] ?? [],
            static fn (array $to): bool => str_starts_with((string) $to[0], 'ordo-win-back-test-')
        ));
        self::assertSame($expectedRecipients, $recipients);
        self::assertNotContains($sentEmail, array_column($recipients, 0));

        foreach ([$pendingA, $pendingB] as $customerId) {
            self::assertTrue($tagManager->hasTag($customerId, SendWinBackEmails::TAG_WIN_BACK_SENT));
        }
    }

    private function createCustomer(string $firstname): int
    {
        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $customer = $customerFactory->create();
        $customer->setEmail('ordo-win-back-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname($firstname);
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $customerId = (int) $customerRepository->save($customer)->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }
}
