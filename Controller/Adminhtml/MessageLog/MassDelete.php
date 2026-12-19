<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\MessageLog;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Phrase;
use Ordo\Automation\Controller\Adminhtml\Shared\DeletesSelectedGridRowsTrait;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\MessageLog as MessageLogResource;

/**
 * Mass-delete for the "ids" selectionsColumn this grid's checkboxes render — closes the
 * ROADMAP.md admin-platform gap noting MessageLog had no mass action of any kind. Unlike
 * Controller\Adminhtml\WhatsAppTemplate\MassDelete, this grid has no per-row actions column to
 * begin with (it's a read-only delivery log — Model\Sms\MessageLogWriter and friends are the
 * only writers, there was never a single-row delete to wire a mass counterpart onto), so
 * mass-delete is the entirety of what this pass adds here. Deletes by id in chunks
 * (DeletesSelectedGridRowsTrait) - a delivery log row has no delete side effects beyond its
 * ON DELETE CASCADE ordo_message_log_event rows, and "select all" can mean hundreds of thousands.
 */
class MassDelete extends Action implements HttpPostActionInterface
{
    use DeletesSelectedGridRowsTrait;

    public const ADMIN_RESOURCE = 'Ordo_Automation::message_log';

    public function __construct(
        Context $context,
        private readonly SelectedGridRowsDeleter $selectedGridRowsDeleter,
        private readonly MessageLogResource $messageLogResource
    ) {
        parent::__construct($context);
    }

    protected function getMassDeleteResource(): AbstractDb
    {
        return $this->messageLogResource;
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 message log entry(s) have been deleted.', $count);
    }
}
