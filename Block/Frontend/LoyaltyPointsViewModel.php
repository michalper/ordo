<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Frontend;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Model\ReferralManager;

/**
 * Feeds the storefront "My Points" account page: balance, the redeem-for-a-coupon button,
 * points history, and the customer's referral code when the referral program is on.
 */
class LoyaltyPointsViewModel implements ArgumentInterface
{
    public const int HISTORY_LIMIT = 50;

    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly LoyaltyPointsManager $loyaltyPointsManager,
        private readonly ReferralManager $referralManager,
        private readonly Config $config,
        private readonly UrlInterface $url
    ) {
    }

    public function getBalance(): int
    {
        return $this->loyaltyPointsManager->getBalance($this->getCustomerId());
    }

    /**
     * 0 when redemption isn't set up (no cost or no cart price rule) - the page then shows no
     * redeem button at all.
     */
    public function getRedemptionCost(): int
    {
        if ($this->config->getLoyaltyPointsRedemptionRuleId() <= 0) {
            return 0;
        }

        return max(0, $this->config->getLoyaltyPointsRedemptionCost());
    }

    public function canRedeem(): bool
    {
        $cost = $this->getRedemptionCost();

        return $cost > 0 && $this->getBalance() >= $cost;
    }

    /**
     * @return array<int, array{date: string, description: Phrase, points: int}>
     */
    public function getHistory(): array
    {
        $rows = [];
        foreach ($this->loyaltyPointsManager->getHistory($this->getCustomerId(), self::HISTORY_LIMIT) as $row) {
            $rows[] = [
                'date' => $row['created_at'],
                'description' => $this->describe($row),
                'points' => $row['points_delta'],
            ];
        }

        return $rows;
    }

    /**
     * @return array{code: string, url: string}|null null when the referral program is off
     */
    public function getReferral(): ?array
    {
        if (!$this->config->isReferralEnabled()) {
            return null;
        }

        $code = $this->referralManager->getOrCreateCode($this->getCustomerId());

        return [
            'code' => $code,
            'url' => $this->url->getUrl('ordo/referral/track', ['_query' => ['ref' => $code]]),
        ];
    }

    /**
     * @param array{type: string, order_increment_id: ?string, coupon_code: ?string} $row
     */
    private function describe(array $row): Phrase
    {
        return match ($row['type']) {
            LoyaltyPointsManager::TYPE_REDEEM => __('Redeemed for coupon %1', (string) $row['coupon_code']),
            LoyaltyPointsManager::TYPE_EXPIRE => __('Points expired'),
            default => $row['order_increment_id'] !== null
                ? __('Order #%1', $row['order_increment_id'])
                : __('Bonus points'),
        };
    }

    private function getCustomerId(): int
    {
        return (int) $this->customerSession->getCustomerId();
    }
}
