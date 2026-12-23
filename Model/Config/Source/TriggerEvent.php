<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;

class TriggerEvent implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => CampaignTriggerInterface::TRIGGER_ORDER_PLACED, 'label' => __('Order Placed')],
            ['value' => CampaignTriggerInterface::TRIGGER_ORDER_CANCELED, 'label' => __('Order Canceled')],
            ['value' => CampaignTriggerInterface::TRIGGER_CUSTOMER_REGISTERED, 'label' => __('Customer Registered')],
            ['value' => CampaignTriggerInterface::TRIGGER_TAG_ADDED, 'label' => __('Tag Added')],
            ['value' => CampaignTriggerInterface::TRIGGER_CART_ABANDONED, 'label' => __('Cart Abandoned')],
            [
                'value' => CampaignTriggerInterface::TRIGGER_BROWSE_ABANDONED,
                'label' => __('Browse Abandoned (viewed a product, no order since)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_CHECKOUT_ABANDONED,
                'label' => __('Checkout Abandoned (started checkout, no order since)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_VISITOR_TAG_ADDED,
                'label' => __('Visitor Tag Added (anonymous)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_SCORE_THRESHOLD_CROSSED,
                'label' => __('Score Threshold Crossed'),
            ],
            ['value' => CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, 'label' => __('Scheduled Date/Time')],
            [
                'value' => CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
                'label' => __('Recurring Schedule'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_WEBHOOK_RECEIVED,
                'label' => __('Webhook Received (signed, from an external system)'),
            ],
            ['value' => CampaignTriggerInterface::TRIGGER_PRICE_DROP, 'label' => __('Price Drop')],
            ['value' => CampaignTriggerInterface::TRIGGER_BACK_IN_STOCK, 'label' => __('Back In Stock')],
            [
                'value' => CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE,
                'label' => __('Review Request Due (N days after a completed order)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_REFERRAL_CONVERTED,
                'label' => __('Referral Converted (referred customer placed their first order)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_REFERRAL_SIGNED_UP,
                'label' => __('Referral Signed Up (new customer registered with a referral code)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_CUSTOMER_INACTIVE,
                'label' => __('Customer Inactive For N Days'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_EXIT_INTENT,
                'label' => __('Exit Intent (anonymous)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_CUSTOMER_ANNIVERSARY,
                'label' => __('Customer Birthday / Registration Anniversary'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_WISHLIST_ABANDONED,
                'label' => __('Wishlist Abandoned (added to wishlist, no order since)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST,
                'label' => __('Segment Blast (one-time/scheduled send to a segment)'),
            ],
            [
                'value' => CampaignTriggerInterface::TRIGGER_SEARCH_NO_RESULTS,
                'label' => __('On-Site Search, No Results'),
            ],
            ['value' => CampaignTriggerInterface::TRIGGER_ORDER_SHIPPED, 'label' => __('Order Shipped')],
            ['value' => CampaignTriggerInterface::TRIGGER_ORDER_REFUNDED, 'label' => __('Order Refunded')],
            [
                'value' => CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING,
                'label' => __('Loyalty Points Expiring Soon'),
            ],
            ['value' => CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING, 'label' => __('Coupon Expiring Soon')],
            ['value' => CampaignTriggerInterface::TRIGGER_SEGMENT_JOINED, 'label' => __('Joined a Segment')],
            ['value' => CampaignTriggerInterface::TRIGGER_SEGMENT_LEFT, 'label' => __('Left a Segment')],
        ];
    }
}
