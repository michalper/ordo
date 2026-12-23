<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\SegmentSaveProcessor;
use Psr\Log\LoggerInterface;

/**
 * Persists the segment row plus its condition child rows in one request. The actual
 * persistence logic lives in SegmentSaveProcessor — this controller only handles the HTTP
 * request/response, redirects, and admin messages.
 */
class Save extends AbstractSegmentAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly SegmentSaveProcessor $saveProcessor,
        private readonly SegmentAudienceSizePublisher $audienceSizePublisher,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var array<string, mixed> $data */
        $data = $this->getRequest()->getPostValue();
        $resultRedirect = $this->resultRedirectFactory->create();

        if (!$data) {
            return $resultRedirect->setPath('*/*/');
        }

        $entityId = (int) ($data['entity_id'] ?? 0);

        try {
            $segment = $this->saveProcessor->process($data);

            $this->requestRecount((int) $segment->getEntityId());

            $this->messageManager->addSuccessMessage(__('The segment has been saved.'));

            if ($this->getRequest()->getParam('back')) {
                return $resultRedirect->setPath('*/*/edit', ['entity_id' => $segment->getEntityId()]);
            }

            return $resultRedirect->setPath('*/*/');
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Could not save the segment: %1', $e->getMessage()));
            return $resultRedirect->setPath('*/*/edit', ['entity_id' => $entityId]);
        }
    }

    /**
     * The saved conditions have no count and no list of customers yet. The hourly cron would get to
     * it, so a queue that is down must not turn a saved segment into an error.
     */
    private function requestRecount(int $segmentId): void
    {
        try {
            $this->audienceSizePublisher->request($segmentId);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: could not queue the count of saved segment #%d: %s',
                $segmentId,
                $e->getMessage()
            ));
        }
    }
}
