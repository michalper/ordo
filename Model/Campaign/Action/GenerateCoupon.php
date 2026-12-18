<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;
use Ordo\Automation\Model\Config\Source\CartPriceRuleOptions;
use Ordo\Automation\Model\CouponGenerator;
use Psr\Log\LoggerInterface;

/**
 * Params: {"rule_id": "5", "prefix": "COMEBACK", "valid_days": "7"}. Writes "coupon_code" into
 * the context so a later "send_email" action on the same campaign can reference
 * {{var coupon_code}}. With "valid_days" the coupon stops working that many days later (see
 * docs/adr/0107), and "coupon_expires_at" (the date in the store's timezone) is written too.
 */
class GenerateCoupon implements ActionInterface
{
    public function __construct(
        private readonly CouponGenerator $couponGenerator,
        private readonly LoggerInterface $logger,
        private readonly CartPriceRuleOptions $cartPriceRuleOptions,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $ruleId = (int) ($params['rule_id'] ?? 0);
        if ($ruleId <= 0) {
            $this->logger->error('Ordo_Automation: generate_coupon action is missing a valid rule_id.');
            return;
        }

        $prefix = (string) ($params['prefix'] ?? 'ORDO');
        $campaignId = isset($context['campaign_id']) ? (int) $context['campaign_id'] : null;

        // Deliberately not caught here - found during a full-repo /code-review: this method
        // used to log-and-swallow a generate() failure, which meant CampaignDispatcher's own
        // fail-closed-on-action-exception design (ADR 0068) never saw anything wrong, and the
        // chain continued to a later send_email referencing {{var coupon_code}} with no code
        // ever set. CampaignDispatcher::runOneActionOrSplitStoppingChainOnFailure() is the one
        // place that's supposed to catch an action's own exception (and it logs the same failure
        // itself, so nothing is lost by not logging it twice here).
        $validDays = is_numeric($params['valid_days'] ?? null) ? (int) $params['valid_days'] : 0;
        $customerId = is_numeric($context['customer_id'] ?? null) ? (int) $context['customer_id'] : null;
        $context['coupon_code'] = $this->couponGenerator->generate(
            $ruleId,
            $prefix,
            campaignId: $campaignId,
            validDays: $validDays > 0 ? $validDays : null,
            customerId: $customerId
        );
        if ($validDays > 0) {
            $context['coupon_expires_at'] = $this->timezone->formatDate(
                $this->timezone->date(time() + $validDays * 86400),
                \IntlDateFormatter::MEDIUM
            );
        }
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'rule_id',
                'label' => (string) __('Cart price rule'),
                'options' => OptionSourceFlattener::toMap($this->cartPriceRuleOptions),
            ],
            ['name' => 'prefix', 'label' => (string) __('Coupon code prefix')],
            ['name' => 'valid_days', 'label' => (string) __('Valid for (days, empty = no expiry)')],
        ];
    }
}
