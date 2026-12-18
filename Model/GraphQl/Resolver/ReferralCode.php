<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\GraphQl\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\UrlInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\ReferralManager;

/**
 * GraphQL counterpart of the storefront's ordo/referral/myCode JSON endpoint: the logged-in
 * customer's own referral code (created on first request) and the link to share. A guest, or an
 * admin token, is an authorization error.
 */
class ReferralCode implements ResolverInterface
{
    public function __construct(
        private readonly CustomerIdResolver $customerIdResolver,
        private readonly ReferralManager $referralManager,
        private readonly Config $config,
        private readonly UrlInterface $url,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param array<string, mixed>|null $value
     * @param array<string, mixed>|null $args
     * @return array{ok: bool, reason?: string, code?: string, shareUrl?: string}
     * @inheritDoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        /** @var ContextInterface $context */
        $customerId = $this->customerIdResolver->requireCustomerId($context);
        // GraphQL sets the current store from the request's Store header.
        if (!$this->config->isReferralEnabled((int) $this->storeManager->getStore()->getId())) {
            return ['ok' => false, 'reason' => 'referral_disabled'];
        }

        $code = $this->referralManager->getOrCreateCode($customerId);

        return [
            'ok' => true,
            'code' => $code,
            'shareUrl' => $this->url->getUrl('ordo/referral/track', ['_query' => ['ref' => $code]]),
        ];
    }
}
