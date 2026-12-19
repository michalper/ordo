<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\ReorderCycle;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Model\BackgroundJob\ReorderCycleRecalculationJob;

/**
 * Polled by the Reorder Cycles grid page while a queued recalculation is queued/running:
 * {status, finished_at, result} from one primary-key read.
 */
class RecalculateStatus extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Ordo_Automation::reorder_cycle';

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly BackgroundJobState $jobState
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        return $this->resultJsonFactory->create()
            ->setData($this->jobState->getStatus(ReorderCycleRecalculationJob::CODE));
    }
}
