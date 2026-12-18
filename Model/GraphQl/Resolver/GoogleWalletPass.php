<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\GraphQl\Resolver;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Ordo\Automation\Api\LoyaltyWalletPassManagementInterface;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;

/**
 * GraphQL counterpart of GET /V1/ordo/loyalty-wallet-pass/google - the same
 * LoyaltyWalletPassManagementInterface::getMyGoogleWalletSaveUrl(). ok: false with the reason for
 * a feature that's off or not configured; a guest, or an admin token, is an authorization error.
 */
class GoogleWalletPass implements ResolverInterface
{
    public function __construct(
        private readonly CustomerIdResolver $customerIdResolver,
        private readonly LoyaltyWalletPassManagementInterface $walletPassManagement
    ) {
    }

    /**
     * @param array<string, mixed>|null $value
     * @param array<string, mixed>|null $args
     * @return array{ok: bool, reason?: string, saveUrl?: string}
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
        $this->customerIdResolver->requireCustomerId($context);

        try {
            $saveUrl = $this->walletPassManagement->getMyGoogleWalletSaveUrl();
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__($e->getMessage()));
        } catch (LocalizedException $e) {
            return ['ok' => false, 'reason' => $e->getMessage()];
        }

        return ['ok' => true, 'saveUrl' => $saveUrl];
    }
}
