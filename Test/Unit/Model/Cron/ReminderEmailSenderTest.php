<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Cron;

use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\TestMode\SendTestMode;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReminderEmailSenderTest extends TestCase
{
    public function testSendBuildsTransportWithTemplateVarsAndStoreThenSendsAndResumesTranslation(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $inlineTranslation = $this->createMock(StateInterface::class);
        $inlineTranslation->expects(self::once())->method('suspend');
        $inlineTranslation->expects(self::once())->method('resume');

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::once())->method('setTemplateIdentifier')
            ->with('ordo_some_template')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateOptions')
            ->with(['area' => 'frontend', 'store' => 1])->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(['customer_name' => 'Jan', 'store' => $store])->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setFromByScope')
            ->with('general', 1)->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')
            ->with('jan@example.com', 'Jan')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($transport);

        $sender = new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $inlineTranslation,
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        $sender->send('ordo_some_template', ['customer_name' => 'Jan'], 'jan@example.com', 'Jan');
    }

    public function testSendDefaultsToEmptyRecipientName(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transport = $this->createStub(TransportInterface::class);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->method('setTemplateVars')->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('rep@example.com', '')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($transport);

        $sender = new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        $sender->send('ordo_digest', [], 'rep@example.com');
    }

    public function testSendUsesThePassedStoreForScopeSenderAndTemplateVarInsteadOfTheCurrentOne(): void
    {
        $orderStore = $this->createStub(Store::class);
        $orderStore->method('getId')->willReturn(5);

        // The whole point of the override: the "current" store must not even be consulted.
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::never())->method('getStore');

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::once())->method('setTemplateIdentifier')
            ->with('ordo_order_approval_request')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateOptions')
            ->with(['area' => 'frontend', 'store' => 5])->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(['order_increment_id' => '000000007', 'store' => $orderStore])->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setFromByScope')
            ->with('general', 5)->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')
            ->with('admin@example.com', '')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($transport);

        $sender = new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        $sender->send(
            'ordo_order_approval_request',
            ['order_increment_id' => '000000007'],
            'admin@example.com',
            store: $orderStore
        );
    }

    /**
     * Test mode: the email goes to the test address instead of the real recipient.
     */
    public function testSendDeliversToTheTestAddressInTestMode(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->method('setTemplateVars')->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('qa@example.test', 'Jan')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));

        $testMode = $this->createStub(SendTestMode::class);
        $testMode->method('emailRecipient')->willReturnMap([['jan@example.com', 'qa@example.test']]);

        (new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            $testMode
        ))->send('ordo_some_template', [], 'jan@example.com', 'Jan');
    }

    /**
     * Test mode with no test address: nothing is built or sent, and translation is never
     * suspended (so it can't be left suspended either).
     */
    public function testSendSendsNothingInTestModeWithoutATestAddress(): void
    {
        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::never())->method('getTransport');
        $inlineTranslation = $this->createMock(StateInterface::class);
        $inlineTranslation->expects(self::never())->method('suspend');

        $testMode = $this->createStub(SendTestMode::class);
        $testMode->method('emailRecipient')->willReturn(null);

        (new ReminderEmailSender(
            $transportBuilder,
            $this->createStub(StoreManagerInterface::class),
            $inlineTranslation,
            new PendingMessageIdHolder(),
            $testMode
        ))->send('ordo_some_template', [], 'jan@example.com', 'Jan');
    }

    public function testGetStoreReturnsCurrentStore(): void
    {
        $store = $this->createStub(Store::class);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $sender = new ReminderEmailSender(
            $this->createStub(TransportBuilder::class),
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        self::assertSame($store, $sender->getStore());
    }

    public function testGetStoreWithAnIdResolvesThatSpecificStore(): void
    {
        $store = $this->createStub(Store::class);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects(self::once())->method('getStore')->with(7)->willReturn($store);

        $sender = new ReminderEmailSender(
            $this->createStub(TransportBuilder::class),
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        self::assertSame($store, $sender->getStore(7));
    }

    /**
     * The optional Message-ID path: the id is held for Plugin\Email\EmailMessageMessageIdPlugin
     * exactly for the duration of the send, then consumed — even when the transport throws, so
     * a failed send can never leak its id onto the next unrelated email.
     */
    public function testSendWithMessageIdHoldsItDuringTheSendAndConsumesItOnFailureToo(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $holder = new PendingMessageIdHolder();

        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->method('setTemplateVars')->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->method('addTo')->willReturnSelf();

        $transport = $this->createStub(\Magento\Framework\Mail\TransportInterface::class);
        $heldDuringSend = null;
        $storeDuringSend = null;
        $transport->method('sendMessage')->willReturnCallback(
            function () use ($holder, &$heldDuringSend, &$storeDuringSend): void {
                $storeDuringSend = $holder->getStoreId();
                $heldDuringSend = $holder->consume();
                $holder->set((string) $heldDuringSend);
            }
        );
        $transportBuilder->method('getTransport')->willReturn($transport);

        $inlineTranslation = $this->createMock(StateInterface::class);
        $inlineTranslation->expects(self::once())->method('resume');

        $sender = new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $inlineTranslation,
            $holder,
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );
        $sender->send('ordo_abandoned_cart_reminder', [], 'jan@example.com', messageId: 'ordo.abc@shop.test');

        self::assertSame('ordo.abc@shop.test', $heldDuringSend);
        self::assertSame(1, $storeDuringSend);
        self::assertNull($holder->consume(), 'the id must be consumed after the send');

        // Failure path: a throwing transport still consumes the held id.
        $failingTransport = $this->createStub(\Magento\Framework\Mail\TransportInterface::class);
        $failingTransport->method('sendMessage')->willThrowException(new \RuntimeException('smtp down'));
        $failingBuilder = $this->createStub(TransportBuilder::class);
        $failingBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $failingBuilder->method('setTemplateOptions')->willReturnSelf();
        $failingBuilder->method('setTemplateVars')->willReturnSelf();
        $failingBuilder->method('setFromByScope')->willReturnSelf();
        $failingBuilder->method('addTo')->willReturnSelf();
        $failingBuilder->method('getTransport')->willReturn($failingTransport);

        $failingSender = new ReminderEmailSender(
            $failingBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            $holder,
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        try {
            $failingSender->send('ordo_abandoned_cart_reminder', [], 'jan@example.com', messageId: 'ordo.x@shop.test');
            self::fail('expected the transport failure to propagate');
        } catch (\RuntimeException) {
            self::assertNull($holder->consume(), 'a failed send must not leak its id');
        }
    }
}
