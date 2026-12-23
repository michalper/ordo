<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Gdpr\CustomerDataEraser;
use PHPUnit\Framework\TestCase;

/**
 * A customer who opted out and then has their data erased stays opted out (docs/adr/0158).
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/GdprEraseKeepsOptOutTest.php
 */
class GdprEraseKeepsOptOutTest extends TestCase
{
    private const int CUSTOMER_ID = 990201;

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
    }

    public function testOnlyGivenConsentsAreErased(): void
    {
        $consent = self::$objectManager->get(ConsentManager::class);
        $consent->setConsent(self::CUSTOMER_ID, ConsentChannel::Email, false, 'unsubscribe');
        $consent->setConsent(self::CUSTOMER_ID, ConsentChannel::Sms, true, 'admin');
        $consent->setTopicConsent(self::CUSTOMER_ID, ConsentChannel::Push, ConsentTopic::AccountUpdates, false);
        $consent->setTopicConsent(self::CUSTOMER_ID, ConsentChannel::Push, ConsentTopic::Promotional, true);

        $deleted = self::$objectManager->get(CustomerDataEraser::class)->erase(self::CUSTOMER_ID);

        self::assertSame(1, $deleted['ordo_customer_consent']);
        self::assertSame(1, $deleted['ordo_customer_consent_topic']);
        self::assertSame(4, $deleted['ordo_customer_consent_log']);
        self::assertSame(['email' => false], $consent->getConsentStates(self::CUSTOMER_ID));
        self::assertSame(
            ['account_updates' => false],
            $consent->getAllTopicConsentStates(self::CUSTOMER_ID)['push']
        );
    }
}
