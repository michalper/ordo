<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\App\Emulation;
use Ordo\Automation\Model\Campaign\CustomerStoreRunner;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\WebsiteDefaultStores;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerStoreRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $steps = [];

    public function testRunsInTheStoreOfTheCustomerAndLeavesItAfterwards(): void
    {
        self::assertSame('result', $this->runner('2')->run(42, function (): string {
            $this->steps[] = 'callback';

            return 'result';
        }));
        self::assertSame(['start 2 frontend forced', 'callback', 'stop'], $this->steps);
    }

    public function testLeavesTheStoreAlsoAfterAnError(): void
    {
        try {
            $this->runner(2)->run(42, static fn () => throw new \RuntimeException('broken block'));
            self::fail('The error must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('broken block', $e->getMessage());
        }
        self::assertSame(['start 2 frontend forced', 'stop'], $this->steps);
    }

    #[DataProvider('customersWithoutAStore')]
    public function testStaysInTheCurrentStoreWhenTheCustomerHasNone(int $customerId, mixed $storeId): void
    {
        self::assertSame('result', $this->runner($storeId)->run($customerId, static fn (): string => 'result'));
        self::assertSame([], $this->steps);
    }

    /**
     * @return array<string, array{int, mixed}>
     */
    public static function customersWithoutAStore(): array
    {
        return [
            'no customer in this campaign' => [0, 2],
            'no store on the customer' => [42, null],
            'admin store' => [42, '0'],
            'deleted customer' => [42, false],
        ];
    }

    /**
     * @param mixed $storeId what the customer has, false when the customer doesn't exist
     */
    private function runner(mixed $storeId): CustomerStoreRunner
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getStoreId')->willReturn($storeId);
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(
            static fn (): CustomerInterface => $storeId === false ? throw new NoSuchEntityException() : $customer
        );
        $emulation = $this->createStub(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(
            function (int $store, string $area, bool $force): void {
                self::assertSame(Area::AREA_FRONTEND, $area);
                $this->steps[] = "start $store $area " . ($force ? 'forced' : 'not forced');
            }
        );
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation): Emulation {
            $this->steps[] = 'stop';

            return $emulation;
        });

        return new CustomerStoreRunner($repository, new CustomerStoreResolver($this->createStub(WebsiteDefaultStores::class)), $emulation);
    }
}
