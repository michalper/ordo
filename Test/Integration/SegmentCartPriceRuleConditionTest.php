<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Quote\Model\QuoteFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * The segment condition inside a real Magento cart price rule, with real DI: offered in the
 * rule's condition picker, and matching a cart's customer against a real segment.
 */
class SegmentCartPriceRuleConditionTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    private ?int $segmentId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        foreach ($this->customerIds as $customerId) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($customerId);
        }
        if ($this->segmentId !== null) {
            $segment = self::$objectManager->get(SegmentFactory::class)->create();
            $resource = self::$objectManager->get(SegmentResource::class);
            $resource->load($segment, $this->segmentId);
            $resource->delete($segment);
        }
    }

    public function testTheRuleEditorOffersTheSegmentCondition(): void
    {
        $options = self::$objectManager->create(Combine::class)->getNewChildSelectOptions();

        self::assertContains(
            CustomerSegment::class . '|' . CustomerSegment::ATTRIBUTE,
            array_column(array_merge(...array_map(
                fn (array $group) => is_array($group['value']) ? $group['value'] : [],
                $options
            )), 'value')
        );
    }

    public function testTheRuleMatchesOnlyTheSegmentsCustomers(): void
    {
        $this->segmentId = $this->createSegmentOfCustomerGroup(2);
        $member = $this->createCustomer(2);
        $other = $this->createCustomer(1);

        $isIn = $this->rule('==');
        $isNotIn = $this->rule('!=');

        self::assertTrue($isIn->getConditions()->validate($this->cartAddress($member)));
        self::assertFalse($isIn->getConditions()->validate($this->cartAddress($other)));
        self::assertFalse($isIn->getConditions()->validate($this->cartAddress(null)));
        self::assertFalse($isNotIn->getConditions()->validate($this->cartAddress($member)));
        self::assertTrue($isNotIn->getConditions()->validate($this->cartAddress(null)));
    }

    public function testADisabledSegmentGivesTheDiscountToNobodyEitherWay(): void
    {
        $this->segmentId = $this->createSegmentOfCustomerGroup(2);
        $member = $this->createCustomer(2);
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $resource = self::$objectManager->get(SegmentResource::class);
        $resource->load($segment, $this->segmentId);
        $segment->setEnabled(false);
        $resource->save($segment);

        self::assertFalse($this->rule('==')->getConditions()->validate($this->cartAddress($member)));
        self::assertFalse($this->rule('!=')->getConditions()->validate($this->cartAddress($member)));
        self::assertFalse($this->rule('!=')->getConditions()->validate($this->cartAddress(null)));
    }

    private function rule(string $operator): Rule
    {
        $rule = self::$objectManager->create(Rule::class);
        // The same shape the cart price rule form posts.
        $rule->loadPost(['conditions' => [
            '1' => ['type' => Combine::class, 'aggregator' => 'all', 'value' => '1', 'new_child' => ''],
            '1--1' => [
                'type' => CustomerSegment::class,
                'attribute' => CustomerSegment::ATTRIBUTE,
                'operator' => $operator,
                'value' => (string) $this->segmentId,
            ],
        ]]);

        return $rule;
    }

    private function cartAddress(?int $customerId): \Magento\Quote\Model\Quote\Address
    {
        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setCustomerId($customerId);

        return $quote->getShippingAddress();
    }

    private function createSegmentOfCustomerGroup(int $groupId): int
    {
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setName('Ordo cart rule test segment ' . uniqid('', true));
        self::$objectManager->get(SegmentResource::class)->save($segment);
        $segmentId = (int) $segment->getEntityId();

        $condition = self::$objectManager->get(SegmentConditionFactory::class)->create();
        $condition->setData([
            'segment_id' => $segmentId,
            'type' => 'customer_group_is',
            'params' => json_encode(['group_id' => (string) $groupId]),
        ]);
        self::$objectManager->get(SegmentConditionResource::class)->save($condition);

        return $segmentId;
    }

    private function createCustomer(int $groupId): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-cart-rule-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setGroupId($groupId);
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }
}
