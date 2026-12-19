<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\PriceWatch;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Phrase;
use Ordo\Automation\Controller\Adminhtml\Shared\DeletesSelectedGridRowsTrait;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\PriceWatch\PriceWatchSubscription as PriceWatchSubscriptionResource;

/**
 * Grid mass-delete for the "ids" selectionsColumn — lets an admin remove a stale/unwanted
 * price-watch subscription directly, without waiting for the customer/guest to unsubscribe
 * themselves (there is no storefront unsubscribe flow for this entity today).
 */
class MassDelete extends Action implements HttpPostActionInterface
{
    use DeletesSelectedGridRowsTrait;

    public const ADMIN_RESOURCE = 'Ordo_Automation::price_watch_subscriptions';

    public function __construct(
        Context $context,
        private readonly SelectedGridRowsDeleter $selectedGridRowsDeleter,
        private readonly PriceWatchSubscriptionResource $priceWatchSubscriptionResource
    ) {
        parent::__construct($context);
    }

    protected function getMassDeleteResource(): AbstractDb
    {
        return $this->priceWatchSubscriptionResource;
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 price watch subscription(s) have been deleted.', $count);
    }
}
