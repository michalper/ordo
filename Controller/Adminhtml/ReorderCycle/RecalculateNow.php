<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\ReorderCycle;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Ordo\Automation\Model\BackgroundJob\ReorderCycleRecalculationJob;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;

/**
 * On-demand "Recalculate Now" for reorder cycles, instead of waiting for Cron\CalculateReorderCycle's
 * nightly run - e.g. right after fixing a data issue. The recalculation walks every customer's
 * order history, so it is only queued here (BackgroundJobPublisher, deduplicated: a run already
 * queued or running, or one that finished minutes ago, is not queued again) and runs in the
 * background job consumer; the grid page shows its status (RecalculateStatus).
 */
class RecalculateNow extends Action implements HttpGetActionInterface
{
    // Same resource Controller\Adminhtml\ReorderCycle\Index already gates on.
    public const ADMIN_RESOURCE = 'Ordo_Automation::reorder_cycle';

    public function __construct(
        Context $context,
        private readonly BackgroundJobPublisher $backgroundJobPublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('ordo/reordercycle/index');

        try {
            if ($this->backgroundJobPublisher->request(ReorderCycleRecalculationJob::CODE)) {
                $this->messageManager->addSuccessMessage(
                    __(
                        'Reorder cycle recalculation queued.'
                        . ' It runs in the background; the status is shown next to the button.'
                    )
                );
            } else {
                $this->messageManager->addNoticeMessage(
                    __(
                        'A reorder cycle recalculation is already queued, running or just finished -'
                        . ' see the status next to the button.'
                    )
                );
            }
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(
                __('Could not queue the reorder cycle recalculation: %1', $e->getMessage())
            );
        }

        return $resultRedirect;
    }
}
