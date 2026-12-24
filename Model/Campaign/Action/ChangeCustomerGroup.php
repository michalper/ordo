<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Customer\Model\Data\Customer;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;

/**
 * Params: {"group_id": "2"}. Context must include "customer_id". Saves the customer the way
 * Magento's own "Assign a Customer Group" does, so everything that listens to a customer save runs.
 * A customer already in the group is not saved again (docs/adr/0168).
 */
class ChangeCustomerGroup implements ActionInterface
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly CustomerRegistry $customerRegistry,
        private readonly GroupSourceLoggedInOnlyInterface $groupOptions
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $customerId = $this->toId($context['customer_id'] ?? null);
        $groupId = $this->toId($params['group_id'] ?? null);
        if ($customerId === 0 || $groupId === 0) {
            return;
        }

        // A queue consumer lives long: a copy remembered from an earlier message would overwrite
        // what the customer has changed since.
        $this->customerRegistry->remove($customerId);
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException) {
            return;
        }
        if ((int) $customer->getGroupId() === $groupId) {
            return;
        }

        $customer->setGroupId($groupId);
        if ($customer instanceof Customer) {
            // An old account may lack a field that is required today. The group has nothing to do with it.
            $customer->setData('ignore_validation_flag', true);
        }
        $this->customerRepository->save($customer);
        $this->customerRegistry->remove($customerId);
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'group_id',
                'label' => (string) __('Customer group'),
                'options' => OptionSourceFlattener::toMap($this->groupOptions),
            ],
        ];
    }

    private function toId(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
