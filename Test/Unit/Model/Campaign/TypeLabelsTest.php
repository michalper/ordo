<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Ordo\Automation\Model\Campaign\TypeLabels;
use PHPUnit\Framework\TestCase;

class TypeLabelsTest extends TestCase
{
    public function testConditionLabelUsesKnownMapping(): void
    {
        self::assertSame('Order Total ≥', (new TypeLabels())->conditionLabel('order_total_gte'));
    }

    public function testActionLabelUsesKnownMapping(): void
    {
        self::assertSame('Send Email', (new TypeLabels())->actionLabel('send_email'));
    }

    public function testActionLabelUsesSendPushMapping(): void
    {
        self::assertSame('Send Push', (new TypeLabels())->actionLabel('send_push'));
    }

    public function testConditionLabelHumanizesUnknownType(): void
    {
        self::assertSame('Custom Loyalty Tier', (new TypeLabels())->conditionLabel('custom_loyalty_tier'));
    }

    public function testActionLabelHumanizesUnknownType(): void
    {
        self::assertSame('Push Notification', (new TypeLabels())->actionLabel('push_notification'));
    }

    public function testConditionLabelUsesVisitorTagMapping(): void
    {
        self::assertSame('Visitor Has Tag (anonymous)', (new TypeLabels())->conditionLabel('visitor_tag'));
    }

    public function testActionLabelUsesPopupMapping(): void
    {
        self::assertSame('Show Popup', (new TypeLabels())->actionLabel('popup'));
    }

    public function testConditionLabelUsesScoreAtLeastMapping(): void
    {
        self::assertSame('Score At Least', (new TypeLabels())->conditionLabel('score_at_least'));
    }

    public function testActionLabelUsesAddPointsMapping(): void
    {
        self::assertSame('Add score points', (new TypeLabels())->actionLabel('add_points'));
    }

    public function testConditionLabelUsesInSegmentMapping(): void
    {
        self::assertSame('In Segment', (new TypeLabels())->conditionLabel('in_segment'));
    }

    public function testActionLabelUsesAddProductRecommendationsMapping(): void
    {
        self::assertSame('Add Product Recommendations', (new TypeLabels())->actionLabel('add_product_recommendations'));
    }

    public function testConditionCategoryUsesKnownMapping(): void
    {
        self::assertSame('Order & Purchase History', (new TypeLabels())->conditionCategory('order_total_gte'));
    }

    /**
     * 'Other' is only a fallback for third-party condition types - every type this module itself
     * registers in ConditionPool must sit in a real category, or it silently drifts into 'Other'
     * in the grouped condition type dropdown (which had happened to five types).
     */
    public function testEveryConditionRegisteredInDiXmlHasARealCategory(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../../etc/di.xml');
        self::assertNotFalse($xml);
        $items = $xml->xpath(
            "//type[@name='Ordo\\Automation\\Model\\Campaign\\ConditionPool']"
            . "/arguments/argument[@name='conditions']/item"
        );
        self::assertNotEmpty($items);

        $labels = new TypeLabels();
        $uncategorized = [];
        foreach ($items as $item) {
            $type = (string) $item['name'];
            if ($labels->conditionCategory($type) === 'Other') {
                $uncategorized[] = $type;
            }
        }

        self::assertSame([], $uncategorized);
    }

    public function testConditionCategoryOrderListsCustomerProfileBeforeOther(): void
    {
        $order = (new TypeLabels())->conditionCategoryOrder();

        self::assertContains('Customer Profile', $order);
        self::assertSame('Other', end($order));
    }

    public function testConditionCategoryFallsBackToOtherForAnUnmappedType(): void
    {
        self::assertSame('Other', (new TypeLabels())->conditionCategory('custom_condition'));
    }

    public function testConditionCategoryOrderEndsWithOther(): void
    {
        $order = (new TypeLabels())->conditionCategoryOrder();

        self::assertSame('Other', end($order));
    }
}
