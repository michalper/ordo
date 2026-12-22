<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\ProductFeed;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Ordo\Automation\Model\BackgroundJob\ProductFeedRefreshJob;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;

/**
 * On-demand "Refresh Now" for every registered product feed format, across every store, instead of
 * waiting for Cron\RefreshProductFeed's schedule - e.g. right after fixing a product or config
 * issue. Generating the feeds walks the whole catalog of every store, so it is only queued here
 * (BackgroundJobPublisher, deduplicated: a refresh already queued or running, or one that finished
 * minutes ago, is not queued again) and runs in the background job consumer. Redirects to the
 * Product Feed page, which shows the job's status next to the button and every store's result in
 * the run log grid.
 */
class RefreshNow extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Ordo_Automation::product_feed';

    public function __construct(
        Context $context,
        private readonly BackgroundJobPublisher $backgroundJobPublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('ordo/productfeed/index');

        try {
            if ($this->backgroundJobPublisher->request(ProductFeedRefreshJob::CODE)) {
                $this->messageManager->addSuccessMessage(
                    __(
                        'Product feed refresh queued.'
                        . ' It runs in the background; the status is shown next to the button.'
                    )
                );
            } else {
                $this->messageManager->addNoticeMessage(
                    __(
                        'A product feed refresh is already queued, running or just finished -'
                        . ' see the status next to the button.'
                    )
                );
            }
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(
                __('Could not queue the product feed refresh: %1', $e->getMessage())
            );
        }

        return $resultRedirect;
    }
}
