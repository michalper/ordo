<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\AbandonedCart;

use Magento\Directory\Model\Currency;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;
use Ordo\Automation\Model\AbandonedCart\FallbackSmsText;
use PHPUnit\Framework\TestCase;

class FallbackSmsTextTest extends TestCase
{
    public function testTheTextIsWrittenInTheStoreViewOfTheCart(): void
    {
        $steps = [];
        $emulation = $this->createStub(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(
            static function (int $storeId, string $area, bool $force) use (&$steps): void {
                $steps[] = [$storeId, $area, $force];
            }
        );
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(
            static function () use (&$steps, $emulation): Emulation {
                $steps[] = 'stop';

                return $emulation;
            }
        );
        $store = $this->createStub(StoreInterface::class);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnMap([[2, $store]]);
        $currency = $this->createStub(Currency::class);
        $currency->method('formatTxt')->willReturnCallback(
            static function (float $amount) use (&$steps): string {
                $steps[] = 'price';

                return "$amount PLN";
            }
        );
        $currencyFactory = $this->createMock(CurrencyFactory::class);
        $currencyFactory->expects(self::once())->method('create')
            ->with(['data' => ['currency_code' => 'PLN']])->willReturn($currency);
        $token = $this->createMock(CartRestoreToken::class);
        $token->expects(self::once())->method('restoreUrl')->with(31, $store)->willReturn('https://shop.test/r?token=x');

        self::assertSame(
            'You left something in your cart (150 PLN). Complete your order: https://shop.test/r?token=x',
            (new FallbackSmsText($emulation, $storeManager, $currencyFactory, $token))->build(31, 2, 150.0, 'PLN')
        );
        self::assertSame([[2, 'frontend', true], 'price', 'stop'], $steps);
    }
}
