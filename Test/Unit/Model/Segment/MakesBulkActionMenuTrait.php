<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Framework\AuthorizationInterface;
use Ordo\Automation\Model\Segment\BulkActionMenu;

trait MakesBulkActionMenuTrait
{
    private function makeBulkActionMenu(bool $mayManageCustomers = true): BulkActionMenu
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([['Magento_Customer::manage', null, $mayManageCustomers]]);
        $groups = $this->createStub(GroupSourceLoggedInOnlyInterface::class);
        $groups->method('toOptionArray')->willReturn([
            ['value' => '1', 'label' => 'General'],
            ['value' => '2', 'label' => 'Wholesale'],
        ]);

        return new BulkActionMenu($authorization, $groups);
    }
}
