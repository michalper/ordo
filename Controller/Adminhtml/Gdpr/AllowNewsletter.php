<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Gdpr;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Ordo\Automation\Model\BackgroundJob\NewsletterConsentJob;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;

/**
 * Queues Model\BackgroundJob\NewsletterConsentJob: promotional email consent for the customers who
 * are already newsletter subscribers. The status is shown next to the button.
 */
class AllowNewsletter extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Ordo_Automation::gdpr';

    public function __construct(
        Context $context,
        private readonly BackgroundJobPublisher $backgroundJobPublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('ordo/gdpr/index');

        try {
            if ($this->backgroundJobPublisher->request(NewsletterConsentJob::CODE)) {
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
