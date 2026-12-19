<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\PushSubscription;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Phrase;
use Ordo\Automation\Controller\Adminhtml\Shared\DeletesSelectedGridRowsTrait;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\PushSubscription as PushSubscriptionResource;

/**
 * Grid mass-delete for the "ids" selectionsColumn — lets an admin remove a stale/unwanted push
 * subscription directly, without waiting for the browser's own unsubscribe
 * (Controller\Track\UnregisterPushSubscription) or for PushSubscriptionSender to prune it after a
 * SubscriptionGoneException.
 */
class MassDelete extends Action implements HttpPostActionInterface
{
    use DeletesSelectedGridRowsTrait;

    public const ADMIN_RESOURCE = 'Ordo_Automation::push_subscriptions';

    public function __construct(
        Context $context,
        private readonly SelectedGridRowsDeleter $selectedGridRowsDeleter,
        private readonly PushSubscriptionResource $pushSubscriptionResource
    ) {
        parent::__construct($context);
    }

    protected function getMassDeleteResource(): AbstractDb
    {
        return $this->pushSubscriptionResource;
    }

    protected function getMassActionSuccessMessage(int $count): Phrase
    {
        return __('A total of %1 push subscription(s) have been deleted.', $count);
    }
}
