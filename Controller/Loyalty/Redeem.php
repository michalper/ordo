<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Loyalty;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Controller\AbstractCustomerAccountAction;
use Ordo\Automation\Model\LoyaltyPointsManager;

/**
 * The "My Points" page's redeem button - the same LoyaltyPointsManager::redeem() the REST and
 * GraphQL redemption call. Not enough points, or redemption switched off, is an error message on
 * the page, never a coupon.
 */
class Redeem extends AbstractCustomerAccountAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        CustomerSession $customerSession,
        CustomerUrl $customerUrl,
        private readonly LoyaltyPointsManager $loyaltyPointsManager
    ) {
        parent::__construct($context, $customerSession, $customerUrl);
    }

    public function execute()
    {
        try {
            $couponCode = $this->loyaltyPointsManager->redeem((int) $this->customerSession->getCustomerId());
            $this->messageManager->addSuccessMessage(
                __('Your coupon code is %1. Enter it in your cart to use it.', $couponCode)
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        return $resultRedirect->setPath('ordo/loyalty/index');
    }
}
