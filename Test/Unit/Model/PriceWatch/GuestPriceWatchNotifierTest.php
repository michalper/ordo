<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\PriceWatch;

use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Directory\Model\Currency;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Ordo\Automation\Model\WebsiteDefaultStores;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GuestPriceWatchNotifierTest extends TestCase
{
    private function makeNotifier(
        TransportBuilder $transportBuilder,
        ?CustomerRepositoryInterface $customerRepository = null
    ): GuestPriceWatchNotifier {
        $currency = $this->createStub(Currency::class);
        $currency->method('formatTxt')->willReturnCallback(fn (float $amount) => sprintf('%.2F PLN', $amount));
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function (?int $storeId = null) use ($currency): Store {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($storeId ?? 1);
            $store->method('getBaseCurrency')->willReturn($currency);

            return $store;
        });

        $reminderEmailSender = new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new \Ordo\Automation\Model\Email\PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );

        return new GuestPriceWatchNotifier(
            $reminderEmailSender,
            $customerRepository ?? $this->createStub(CustomerRepositoryInterface::class),
            new CustomerStoreResolver($this->createStub(WebsiteDefaultStores::class))
        );
    }

    private function makeProduct(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('Widget');
        $product->method('getUrlInStore')->willReturnCallback(
            static fn (array $params): string => "https://shop.example.com/widget.html?store={$params['_scope']}"
        );

        return $product;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotifySendsPriceDropMessageToGuestAddress(): void
    {
        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::once())->method('setTemplateIdentifier')
            ->with('ordo_price_watch_guest_alert')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')->with(self::callback(
            function (array $vars): bool {
                self::assertSame('Widget', $vars['product_name']);
                self::assertSame('https://shop.example.com/widget.html?store=1', $vars['product_url']);
                self::assertStringContainsString('80.00 PLN', $vars['message']);
                return true;
            }
        ))->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('guest@example.com')->willReturnSelf();
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $this->makeNotifier($transportBuilder)->notify(
            'guest@example.com',
            $this->makeProduct(),
            PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            ['old_price' => 100.0, 'new_price' => 80.0]
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotifySendsBackInStockMessage(): void
    {
        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')->with(self::callback(
            function (array $vars): bool {
                self::assertStringContainsString('back in stock', $vars['message']);
                return true;
            }
        ))->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->method('addTo')->willReturnSelf();
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $this->makeNotifier($transportBuilder)->notify(
            'guest@example.com',
            $this->makeProduct(),
            PriceWatchSubscription::WATCH_TYPE_BACK_IN_STOCK,
            ['old_in_stock' => false, 'new_in_stock' => true]
        );
    }

    public function testACustomerGetsItInTheStoreViewOfTheirAccount(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('customer@example.com');
        $customer->method('getStoreId')->willReturn('2');
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects(self::once())->method('getById')->with(5)->willReturn($customer);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateOptions')
            ->with(['area' => 'frontend', 'store' => 2])->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')->with(self::callback(
            static fn (array $vars): bool => $vars['product_url'] === 'https://shop.example.com/widget.html?store=2'
        ))->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setFromByScope')->with('general', 2)->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('customer@example.com')->willReturnSelf();
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $this->makeNotifier($transportBuilder, $customerRepository)->notifyCustomer(
            5,
            $this->makeProduct(),
            PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            ['old_price' => 100.0, 'new_price' => 80.0]
        );
    }
}
