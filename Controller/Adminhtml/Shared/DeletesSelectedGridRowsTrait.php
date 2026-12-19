<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Shared;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Phrase;

/**
 * Shared execute() body for grid mass deletes of plain rows (no side effects beyond the row and
 * its ON DELETE CASCADE children): deletes the selection by id in chunks through
 * Model\MassAction\SelectedGridRowsDeleter instead of loading and deleting every selected row as
 * a model (RunsMassActionTrait), which runs out of memory on "select all" in a big table. The
 * using controller needs a `selectedGridRowsDeleter` property.
 */
trait DeletesSelectedGridRowsTrait
{
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();

        try {
            $count = $this->selectedGridRowsDeleter->delete($this->getMassDeleteResource());
            $this->messageManager->addSuccessMessage($this->getMassActionSuccessMessage($count));
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Could not delete the selected rows: %1', $e->getMessage()));
        }

        return $resultRedirect->setPath('*/*/');
    }

    /**
     * The resource model of the grid's rows - its main table and id field are what gets deleted.
     */
    abstract protected function getMassDeleteResource(): AbstractDb;

    abstract protected function getMassActionSuccessMessage(int $count): Phrase;
}
