<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Email;

use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\ResourceModel\Subscriber as SubscriberResource;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Email\GuestEmailConsent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GuestEmailConsentTest extends TestCase
{
    private const string EMAIL = 'guest@example.test';

    #[DataProvider('statuses')]
    public function testWhatAGuestMayGet(?int $status, bool $marketing, bool $accountUpdates): void
    {
        $subscriber = $this->subscriber();
        $subscriber->setData(['subscriber_status' => $status]);
        $consent = $this->consent($subscriber, 0);

        self::assertSame($marketing, $consent->allows(self::EMAIL, 4, ConsentTopic::Promotional));
        self::assertSame($accountUpdates, $consent->allows(self::EMAIL, 4, ConsentTopic::AccountUpdates));
    }

    /**
     * @return array<string, array{int|null, bool, bool}>
     */
    public static function statuses(): array
    {
        return [
            'never on the list' => [null, false, true],
            'subscribed' => [Subscriber::STATUS_SUBSCRIBED, true, true],
            'not confirmed yet' => [Subscriber::STATUS_UNCONFIRMED, false, true],
            'unsubscribed' => [Subscriber::STATUS_UNSUBSCRIBED, false, false],
        ];
    }

    public function testAnUnknownAddressIsRememberedAsUnsubscribed(): void
    {
        $subscriber = $this->subscriber();

        $this->consent($subscriber, 1)->withdraw(self::EMAIL, 4);

        self::assertSame(
            ['subscriber_email' => self::EMAIL, 'store_id' => 4, 'subscriber_status' => Subscriber::STATUS_UNSUBSCRIBED],
            $subscriber->getData()
        );
        self::assertTrue($subscriber->isStatusChanged());
    }

    public function testAKnownAddressKeepsItsOwnEntry(): void
    {
        $subscriber = $this->subscriber();
        $subscriber->setData(['subscriber_id' => 9, 'subscriber_email' => 'Guest@example.test', 'store_id' => 1]);

        $this->consent($subscriber, 1)->withdraw(self::EMAIL, 4);

        self::assertSame('Guest@example.test', $subscriber->getData('subscriber_email'));
        self::assertSame(1, $subscriber->getData('store_id'));
        self::assertSame(Subscriber::STATUS_UNSUBSCRIBED, $subscriber->getData('subscriber_status'));
    }

    private function subscriber(): Subscriber&\PHPUnit\Framework\MockObject\MockObject
    {
        $subscriber = $this->createPartialMock(Subscriber::class, ['loadBySubscriberEmail']);
        $subscriber->expects(self::atLeastOnce())->method('loadBySubscriberEmail')->willReturnMap([[self::EMAIL, 2, $subscriber]]);
        $subscriber->setIdFieldName('subscriber_id');

        return $subscriber;
    }

    private function consent(Subscriber $subscriber, int $saves): GuestEmailConsent
    {
        $resource = $this->createMock(SubscriberResource::class);
        $resource->expects(self::exactly($saves))->method('save')->with($subscriber);
        $subscribers = $this->createStub(SubscriberFactory::class);
        $subscribers->method('create')->willReturn($subscriber);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn('2');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnMap([[4, $store]]);

        return new GuestEmailConsent($subscribers, $resource, $stores);
    }
}
