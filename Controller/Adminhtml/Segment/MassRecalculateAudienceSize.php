<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Phrase;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Controller\Adminhtml\Shared\RunsMassActionTrait;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;

/**
 * Grid mass action that recounts the selected segments' audience size right away and stores it,
 * through the same SegmentAudienceSizeRecalculator the hourly cron uses - so the grid's cached
 * "Estimated Audience Size" column doesn't have to wait for the next cron pass. Same
 * Ui\Component\MassAction\Filter shape as MassEnable/MassDisable.
 */
class MassRecalculateAudienceSize extends AbstractSegmentAction implements HttpPostActionInterface
{
    use RunsMassActionTrait;

    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentAudienceSizeRecalculator $segmentAudienceSizeRecalculator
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
        $this->segmentAudienceSizeRecalculator->recalculateSegment($entity);
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 segment(s) have had their audience size recalculated.', $count);
    }
}
