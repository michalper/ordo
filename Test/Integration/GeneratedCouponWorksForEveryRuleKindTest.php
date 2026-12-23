<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\CouponGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A code minted for each kind of cart price rule the forms offer is found by the same rule lookup
 * Magento runs when a shopper enters it in the cart. Everything is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/GeneratedCouponWorksForEveryRuleKindTest.php
 */
class GeneratedCouponWorksForEveryRuleKindTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function ruleKinds(): array
    {
        return [
            'specific coupon' => [Rule::COUPON_TYPE_SPECIFIC, 0],
            'specific coupon with auto generation' => [Rule::COUPON_TYPE_SPECIFIC, 1],
            'auto' => [Rule::COUPON_TYPE_AUTO, 0],
        ];
    }

    #[DataProvider('ruleKinds')]
    public function testMagentoAcceptsTheCode(int $couponType, int $useAutoGeneration): void
    {
        $websiteId = (int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId();
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        $rule->setData([
            'name' => 'Ordo generated coupon test ' . uniqid('', true),
            'is_active' => 1,
            'website_ids' => [$websiteId],
            'customer_group_ids' => [0, 1],
            'coupon_type' => $couponType,
            'use_auto_generation' => $useAutoGeneration,
            'simple_action' => Rule::BY_PERCENT_ACTION,
            'discount_amount' => 10,
        ]);
        self::$objectManager->get(RuleResource::class)->save($rule);

        $code = self::$objectManager->get(CouponGenerator::class)->generate((int) $rule->getId(), 'ITEST');

        $matching = self::$objectManager->get(CollectionFactory::class)->create()
            ->setValidationFilter($websiteId, 1, $code)
            ->getColumnValues('rule_id');
        self::assertContains((int) $rule->getId(), array_map(intval(...), $matching));
    }
}
