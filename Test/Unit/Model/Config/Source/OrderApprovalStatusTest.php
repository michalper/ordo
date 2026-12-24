<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Config\Source;

use Ordo\Automation\Model\Config\Source\OrderApprovalStatus;
use Ordo\Automation\Model\OrderApproval;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Grid\Collection;
use PHPUnit\Framework\TestCase;

class OrderApprovalStatusTest extends TestCase
{
    public function testToOptionArrayListsEveryStatusOfTheGrid(): void
    {
        self::assertSame(
            [
                OrderApproval::STATUS_PENDING => 'Pending',
                OrderApproval::STATUS_APPROVED => 'Approved',
                OrderApproval::STATUS_REJECTED => 'Rejected',
                Collection::STATUS_NO_LONGER_WAITING => 'No Longer Waiting',
            ],
            array_map(strval(...), array_column((new OrderApprovalStatus())->toOptionArray(), 'label', 'value'))
        );
    }
}
