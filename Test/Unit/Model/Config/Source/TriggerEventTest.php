<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Config\Source;

use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Model\Config\Source\TriggerEvent;
use PHPUnit\Framework\TestCase;

class TriggerEventTest extends TestCase
{
    public function testToOptionArrayContainsAllTriggers(): void
    {
        $values = array_column((new TriggerEvent())->toOptionArray(), 'value');

        self::assertSame(
            [
                CampaignTriggerInterface::TRIGGER_ORDER_PLACED,
                CampaignTriggerInterface::TRIGGER_ORDER_CANCELED,
                CampaignTriggerInterface::TRIGGER_CUSTOMER_REGISTERED,
                CampaignTriggerInterface::TRIGGER_TAG_ADDED,
                CampaignTriggerInterface::TRIGGER_CART_ABANDONED,
                CampaignTriggerInterface::TRIGGER_BROWSE_ABANDONED,
                CampaignTriggerInterface::TRIGGER_CHECKOUT_ABANDONED,
                CampaignTriggerInterface::TRIGGER_VISITOR_TAG_ADDED,
                CampaignTriggerInterface::TRIGGER_SCORE_THRESHOLD_CROSSED,
                CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
                CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
                CampaignTriggerInterface::TRIGGER_WEBHOOK_RECEIVED,
                CampaignTriggerInterface::TRIGGER_PRICE_DROP,
                CampaignTriggerInterface::TRIGGER_BACK_IN_STOCK,
                CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE,
                CampaignTriggerInterface::TRIGGER_REFERRAL_CONVERTED,
                CampaignTriggerInterface::TRIGGER_REFERRAL_SIGNED_UP,
                CampaignTriggerInterface::TRIGGER_CUSTOMER_INACTIVE,
                CampaignTriggerInterface::TRIGGER_EXIT_INTENT,
                CampaignTriggerInterface::TRIGGER_CUSTOMER_ANNIVERSARY,
                CampaignTriggerInterface::TRIGGER_WISHLIST_ABANDONED,
                CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST,
                CampaignTriggerInterface::TRIGGER_SEARCH_NO_RESULTS,
                CampaignTriggerInterface::TRIGGER_ORDER_SHIPPED,
                CampaignTriggerInterface::TRIGGER_ORDER_REFUNDED,
                CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING,
                CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
                CampaignTriggerInterface::TRIGGER_SEGMENT_JOINED,
                CampaignTriggerInterface::TRIGGER_SEGMENT_LEFT,
            ],
            $values
        );
    }
}
