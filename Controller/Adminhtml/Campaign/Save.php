<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Campaign;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\Campaign\UnconfiguredChannelActionsChecker;

/**
 * Persists the campaign row plus its trigger/condition/action child rows in one request. The
 * actual persistence/normalization logic lives in CampaignSaveProcessor — this controller only
 * handles the HTTP request/response, redirects, and admin messages.
 */
class Save extends AbstractCampaignAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly CampaignSaveProcessor $saveProcessor,
        private readonly UnconfiguredChannelActionsChecker $unconfiguredChannelActionsChecker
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
            $campaign = $this->saveProcessor->process($data);

            $this->messageManager->addSuccessMessage(__('The campaign has been saved.'));

            // Non-blocking — the campaign still saves either way. Channel actions whose channel
            // isn't fully configured just silently never send at dispatch time otherwise (see
            // UnconfiguredChannelActionsChecker's own docblock), with nothing admin-visible until
            // someone notices messages never went out.
            $actionsField = $data['actions'] ?? [];
            $unconfiguredChannels = $this->unconfiguredChannelActionsChecker->findUnconfiguredChannelLabels(
                is_array($actionsField) ? (array) ($actionsField['actions'] ?? []) : []
            );
            if ($unconfiguredChannels !== []) {
                $this->messageManager->addWarningMessage(__(
                    'This campaign uses %1, which %2 not fully configured yet (Stores > Configuration > '
                    . 'Ordo Automation > Channels) — it will send nothing on that channel until configured.',
                    implode(', ', $unconfiguredChannels),
                    count($unconfiguredChannels) > 1 ? 'are' : 'is'
                ));
            }

            if ($this->getRequest()->getParam('back')) {
                return $resultRedirect->setPath('*/*/edit', ['entity_id' => $campaign->getEntityId()]);
            }

            return $resultRedirect->setPath('*/*/');
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Could not save the campaign: %1', $e->getMessage()));
            return $resultRedirect->setPath('*/*/edit', ['entity_id' => $entityId]);
        }
    }
}
