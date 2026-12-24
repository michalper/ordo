<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Controller\Adminhtml\Shared\RunsMassActionTrait;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentDeleter;

/**
 * See Campaign\MassDelete's own docblock for the shared Filter/collection pattern - no cache tag
 * to flush here (segments have no equivalent of CampaignDispatcher's cached trigger lookup).
 * A segment that is still used is kept, and the message says where it is used.
 */
class MassDelete extends AbstractSegmentAction implements HttpPostActionInterface
{
    use RunsMassActionTrait;

    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentDeleter $segmentDeleter
    ) {
        parent::__construct($context);
    }

    protected function getMassActionCollection(): iterable
    {
        return $this->filter->getCollection($this->segmentCollectionFactory->create());
    }

    protected function applyToEntity(object $entity): void
    {
        /** @var Segment $entity */
        try {
            $this->segmentDeleter->delete($entity);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            throw $e;
        }
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 segment(s) have been deleted.', $count);
    }
}
