<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Newsletter\Model\Subscriber;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Observer\SyncNewsletterConsent;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class SyncNewsletterConsentTest extends TestCase
{
    private Config&MockObject $config;
    private ConsentManager&MockObject $consentManager;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * Values are strings, as they come from the database and from requests.
     *
     * @param array<string, string> $saved
     * @param array<string, string> $before
     */
    private function save(array $saved, array $before = []): void
    {
        $subscriber = $this->createStub(Subscriber::class);
        $subscriber->method('getData')->willReturnCallback(static fn (string $key): ?string => $saved[$key] ?? null);
        $subscriber->method('getOrigData')->willReturnCallback(static fn (string $key): ?string => $before[$key] ?? null);

        $this->dispatch($subscriber);
    }

    private function dispatch(mixed $subscriber): void
    {
        $observer = new EventObserver(['event' => new Event(['subscriber' => $subscriber])]);

        (new SyncNewsletterConsent($this->config, $this->consentManager, $this->logger))->execute($observer);
    }

    private function enable(): void
    {
        $this->config->expects(self::once())->method('isNewsletterConsentEnabled')
            ->with(self::identicalTo(3))->willReturn(true);
    }

    private function expectConsent(bool $consented): void
    {
        $this->consentManager->expects(self::once())->method('setTopicConsent')->with(
            self::identicalTo(42),
            ConsentChannel::Email,
            ConsentTopic::Promotional,
            self::identicalTo($consented),
            'newsletter'
        );
    }

    public function testJoiningTheNewsletterAllowsPromotionalEmails(): void
    {
        $this->enable();
        $this->expectConsent(true);
        $this->consentManager->expects(self::never())->method('getTopicConsentStates');

        $this->save(['customer_id' => '42', 'subscriber_status' => '1', 'store_id' => '3']);
    }

    public function testLeavingTheNewsletterStopsThem(): void
    {
        $this->enable();
        $this->expectConsent(false);

        $this->save(
            ['customer_id' => '42', 'subscriber_status' => '3', 'store_id' => '3'],
            ['customer_id' => '42', 'subscriber_status' => '1']
        );
    }

    public function testAGuestSignUpLinkedToAnAccountCounts(): void
    {
        $this->enable();
        $this->consentManager->method('getTopicConsentStates')->with(self::identicalTo(42), ConsentChannel::Email)
            ->willReturn(['account_updates' => false]);
        $this->expectConsent(true);

        $this->save(
            ['customer_id' => '42', 'subscriber_status' => '1', 'store_id' => '3'],
            ['customer_id' => '0', 'subscriber_status' => '1']
        );
    }

    public function testAGuestSignUpLinkedToAnAccountDoesNotReplaceTheCustomersOwnChoice(): void
    {
        $this->enable();
        $this->consentManager->method('getTopicConsentStates')->willReturn(['promotional' => false]);
        $this->consentManager->expects(self::never())->method('setTopicConsent');

        $this->save(
            ['customer_id' => '42', 'subscriber_status' => '1', 'store_id' => '3'],
            ['customer_id' => '0', 'subscriber_status' => '1']
        );
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function savesWithoutADecision(): array
    {
        return [
            'guest' => [['customer_id' => '0', 'subscriber_status' => '1'], []],
            'waiting for confirmation' => [['customer_id' => '42', 'subscriber_status' => '2'], []],
            'account not confirmed' => [['customer_id' => '42', 'subscriber_status' => '4'], []],
            'nothing changed' => [
                ['customer_id' => '42', 'subscriber_status' => '1'],
                ['customer_id' => '42', 'subscriber_status' => '1'],
            ],
        ];
    }

    /**
     * @param array<string, string> $saved
     * @param array<string, string> $before
     */
    #[DataProvider('savesWithoutADecision')]
    public function testIgnoresSavesWithoutADecision(array $saved, array $before): void
    {
        $this->config->expects(self::never())->method('isNewsletterConsentEnabled');
        $this->consentManager->expects(self::never())->method('setTopicConsent');

        $this->save($saved, $before);
    }

    public function testDoesNothingWhenTurnedOff(): void
    {
        $this->config->method('isNewsletterConsentEnabled')->willReturn(false);
        $this->consentManager->expects(self::never())->method('setTopicConsent');

        $this->save(['customer_id' => '42', 'subscriber_status' => '1', 'store_id' => '3']);
    }

    public function testIgnoresAnEventWithoutASubscriber(): void
    {
        $this->config->expects(self::never())->method('isNewsletterConsentEnabled');

        $this->dispatch(new DataObject(['customer_id' => '42', 'subscriber_status' => '1']));
    }

    public function testAnErrorIsLoggedAndDoesNotBreakTheSave(): void
    {
        $this->config->method('isNewsletterConsentEnabled')->willReturn(true);
        $this->consentManager->method('setTopicConsent')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: could not record the newsletter consent of customer #42: db gone'
        );

        $this->save(['customer_id' => '42', 'subscriber_status' => '1', 'store_id' => '3']);
    }
}
