<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\SenderHealth;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Ordo\Automation\Model\BackgroundJob\SenderHealthJob;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;

/**
 * Queues the check behind the Sender Health page; the status is shown next to the button.
 */
class CheckNow extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Ordo_Automation::message_log';

    public function __construct(
        Context $context,
        private readonly BackgroundJobPublisher $backgroundJobPublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('ordo/senderhealth/index');

        try {
            if ($this->backgroundJobPublisher->request(SenderHealthJob::CODE)) {
                $this->messageManager->addSuccessMessage(
                    __('Started. It runs in the background; the status is shown next to the button.')
                );
            } else {
                $this->messageManager->addNoticeMessage(
                    __('This is already running or has just finished - see the status next to the button.')
                );
            }
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(
                __('Could not start: %1', $e->getMessage())
            );
        }

        return $resultRedirect;
    }
}
