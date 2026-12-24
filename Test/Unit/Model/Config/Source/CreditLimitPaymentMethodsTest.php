<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Config\Source;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Config\Source\CreditLimitPaymentMethods;
use PHPUnit\Framework\TestCase;

class CreditLimitPaymentMethodsTest extends TestCase
{
    public function testListsMethodsOfEveryStoreAndKeepsChosenOnes(): void
    {
        $options = $this->source(
            [
                1 => [
                    'free' => ['active' => '1', 'title' => 'No Payment Needed'],
                    'off' => ['active' => '0', 'title' => 'Switched off'],
                    'checkmo' => ['active' => '1', 'title' => 'Check'],
                    'notitle' => ['active' => '1'],
                    'broken' => 'text',
                ],
                2 => [
                    'chosen_off' => ['active' => '0', 'title' => 'Transfer'],
                    'card' => ['active' => '1', 'title' => 'A card'],
                    'odd' => ['active' => '1', 'title' => ['x']],
                ],
            ],
            ['chosen_off', 'gone']
        )->toOptionArray();

        self::assertSame([
            ['value' => 'card', 'label' => 'A card (card)'],
            ['value' => 'checkmo', 'label' => 'Check (checkmo)'],
            ['value' => 'chosen_off', 'label' => 'Transfer (chosen_off)'],
            ['value' => 'gone', 'label' => 'gone'],
            ['value' => 'notitle', 'label' => 'notitle'],
            ['value' => 'odd', 'label' => 'odd'],
        ], $options);
    }

    public function testAStoreWithoutPaymentSettingsHasNoOptions(): void
    {
        self::assertSame([], $this->source([1 => null], [])->toOptionArray());
    }

    /**
     * @param array<int, mixed> $paymentByStore
     * @param string[] $chosen
     */
    private function source(array $paymentByStore, array $chosen): CreditLimitPaymentMethods
    {
        $stores = [];
        $map = [];
        foreach ($paymentByStore as $storeId => $payment) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($storeId);
            $stores[] = $store;
            $map[] = ['payment', 'store', $storeId, $payment];
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap($map);
        $config = $this->createStub(Config::class);
        $config->method('getCreditLimitPaymentMethods')->willReturn($chosen);

        return new CreditLimitPaymentMethods($scopeConfig, $storeManager, $config);
    }
}
