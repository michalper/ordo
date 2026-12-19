<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\ReorderCycle;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Phrase;
use Ordo\Automation\Controller\Adminhtml\Shared\DeletesSelectedGridRowsTrait;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\ReorderCycle as ReorderCycleResource;

/**
 * Mass-delete for the "ids" selectionsColumn this grid's checkboxes render — closes the
 * ROADMAP.md admin-platform gap noting ReorderCycle had no mass action of any kind. Doesn't
 * extend AbstractReorderCycleAction: that class's loadCycleOrFail() is single-entity-id
 * boilerplate SendReminder/BuildCart share, nothing this mass action needs. Deleting a row here
 * just clears a Cron\CalculateReorderCycle prediction early — the same row (or a fresh one) is
 * recomputed on the next cron tick from real order history, same as ReorderCycleActions'
 * docblock already notes about why this grid has no single-row delete either. Deletes by id in
 * chunks (DeletesSelectedGridRowsTrait) - a cycle row has no delete side effects beyond its
 * ON DELETE CASCADE ordo_reorder_reminder_log rows.
 */
class MassDelete extends Action implements HttpPostActionInterface
{
    use DeletesSelectedGridRowsTrait;

    public const ADMIN_RESOURCE = 'Ordo_Automation::reorder_cycle';

    public function __construct(
        Context $context,
        private readonly SelectedGridRowsDeleter $selectedGridRowsDeleter,
        private readonly ReorderCycleResource $reorderCycleResource
    ) {
        parent::__construct($context);
    }

    protected function getMassDeleteResource(): AbstractDb
    {
        return $this->reorderCycleResource;
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 reorder cycle(s) have been deleted.', $count);
    }
}
