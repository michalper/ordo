<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Customer\Model\Data\Customer;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Model\Campaign\Action\ChangeCustomerGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChangeCustomerGroupTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function testMovesTheCustomerWithoutValidatingTheRestOfTheAccount(): void
    {
        $customer = $this->createMock(Customer::class);
        $customer->method('getGroupId')->willReturn('1');
        $customer->expects(self::once())->method('setGroupId')->with(self::identicalTo(2));
        $customer->expects(self::once())->method('setData')->with('ignore_validation_flag', true);

        $this->runAction($customer, ['customer_id' => '7'], ['group_id' => '2']);

        // Read fresh, and not kept in the memory of a long-running consumer.
        self::assertSame(['forget 7', 'read 7', 'save', 'forget 7'], $this->calls);
    }

    public function testWorksWithACustomerObjectOfAnotherExtension(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getGroupId')->willReturn(1);

        $this->runAction($customer, ['customer_id' => 1], ['group_id' => 2]);

        self::assertContains('save', $this->calls);
    }

    public function testACustomerAlreadyInTheGroupIsNotSaved(): void
    {
        $customer = $this->createStub(Customer::class);
        $customer->method('getGroupId')->willReturn('2');

        $this->runAction($customer, ['customer_id' => 7], ['group_id' => 2]);

        self::assertSame(['forget 7', 'read 7'], $this->calls);
    }

    public function testADeletedCustomerIsSkipped(): void
    {
        $this->runAction(null, ['customer_id' => 7], ['group_id' => 2]);

        self::assertSame(['forget 7', 'read 7'], $this->calls);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    #[DataProvider('incomplete')]
    public function testDoesNothingWithoutACustomerOrAGroup(array $context, array $params): void
    {
        $this->runAction(null, $context, $params);

        self::assertSame([], $this->calls);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function incomplete(): array
    {
        return [
            'a guest' => [[], ['group_id' => '2']],
            'no group' => [['customer_id' => 7], []],
            'the group for guests' => [['customer_id' => 7], ['group_id' => '0']],
            'not a group' => [['customer_id' => 7], ['group_id' => '-1']],
            'not a number' => [['customer_id' => 7], ['group_id' => 'Wholesale']],
        ];
    }

    public function testOffersTheGroupsOfTheStore(): void
    {
        self::assertSame(
            [['name' => 'group_id', 'label' => 'Customer group', 'options' => [2 => 'Wholesale']]],
            $this->action(null)->getParamFields()
        );
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    private function runAction(?CustomerInterface $customer, array $context, array $params): void
    {
        $this->action($customer)->execute($context, $params);
    }

    private function action(?CustomerInterface $customer): ChangeCustomerGroup
    {
        $repository = $this->createStub(CustomerRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function (int $id) use ($customer): CustomerInterface {
            $this->calls[] = 'read ' . $id;

            return $customer ?? throw new NoSuchEntityException();
        });
        $repository->method('save')->willReturnCallback(function (CustomerInterface $saved) use ($customer) {
            self::assertSame($customer, $saved);
            $this->calls[] = 'save';

            return $saved;
        });
        $registry = $this->createStub(CustomerRegistry::class);
        $registry->method('remove')->willReturnCallback(function (int $id): void {
            $this->calls[] = 'forget ' . $id;
        });
        $groups = $this->createStub(GroupSourceLoggedInOnlyInterface::class);
        $groups->method('toOptionArray')->willReturn([['value' => '2', 'label' => 'Wholesale']]);

        return new ChangeCustomerGroup($repository, $registry, $groups);
    }
}
