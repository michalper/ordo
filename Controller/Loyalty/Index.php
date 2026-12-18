<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Loyalty;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Result\Page;
use Ordo\Automation\Controller\AbstractCustomerAccountAction;
use Ordo\Automation\Helper\Config;

/**
 * "My Points" - storefront customer-account page: points balance, redeem for a coupon, points
 * history, and the referral code. Not found while loyalty points are switched off.
 */
class Index extends AbstractCustomerAccountAction implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        CustomerSession $customerSession,
        CustomerUrl $customerUrl,
        private readonly Config $config
    ) {
        parent::__construct($context, $customerSession, $customerUrl);
    }

    public function execute()
    {
        if (!$this->config->isLoyaltyPointsEnabled()) {
            /** @var Forward $forward */
            $forward = $this->resultFactory->create(ResultFactory::TYPE_FORWARD);

            return $forward->forward('noroute');
        }

        /** @var Page $resultPage */
        $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $resultPage->getConfig()->getTitle()->set((string) __('My Points'));

        return $resultPage;
    }
}
