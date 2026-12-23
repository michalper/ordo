<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\Store;
use Ordo\Automation\Model\Approval\ApprovalRateLimiter;
use Ordo\Automation\Model\OrderApproval;
use Ordo\Automation\Model\OrderApprovalDecisionLinks;
use Ordo\Automation\Model\OrderApprovalDecisionLinksFactory;
use Ordo\Automation\Model\OrderApprovalFactory;
use Ordo\Automation\Model\OrderApprovalManagement;
use Ordo\Automation\Model\ResourceModel\OrderApproval as OrderApprovalResource;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Collection as OrderApprovalCollection;
use Ordo\Automation\Model\ResourceModel\OrderApproval\CollectionFactory as OrderApprovalCollectionFactory;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class OrderApprovalManagementTest extends TestCase
{
    private OrderApprovalFactory $orderApprovalFactory;
    private OrderApprovalResource $orderApprovalResource;
    private OrderApprovalCollectionFactory $orderApprovalCollectionFactory;
    private OrderCollectionFactory $orderCollectionFactory;
    private OrderConfig $orderConfig;
    private OrderRepositoryInterface $orderRepository;
    private OrderApprovalDecisionLinksFactory $decisionLinksFactory;
    private ApprovalRateLimiter $rateLimiter;
    private RemoteAddress $remoteAddress;
    private OrderApprovalManagement $management;

    protected function setUp(): void
    {
        $this->orderApprovalFactory = $this->createMock(OrderApprovalFactory::class);
        $this->orderApprovalResource = $this->createMock(OrderApprovalResource::class);
        $this->orderApprovalCollectionFactory = $this->createStub(OrderApprovalCollectionFactory::class);
        $this->orderCollectionFactory = $this->createStub(OrderCollectionFactory::class);
        $this->orderConfig = $this->createMock(OrderConfig::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->decisionLinksFactory = $this->createStub(OrderApprovalDecisionLinksFactory::class);
        $this->rateLimiter = $this->createStub(ApprovalRateLimiter::class);
        $this->rateLimiter->method('isAllowed')->willReturn(true);
        $this->remoteAddress = $this->createStub(RemoteAddress::class);

        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );
    }

    /**
     * @param \PHPUnit\Framework\MockObject\MockObject&Order $order
     */
    private function makePendingOrder($order, int $orderId = 7): void
    {
        $order->method('getId')->willReturn($orderId);
        $order->method('getStatus')->willReturn(AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
    }

    private function makeOrderCollection(Order $order): OrderCollection
    {
        $orderCollection = $this->createStub(OrderCollection::class);
        $orderCollection->method('addFieldToFilter')->willReturnSelf();
        $orderCollection->method('getFirstItem')->willReturn($order);
        $this->orderCollectionFactory->method('create')->willReturn($orderCollection);

        return $orderCollection;
    }

    /**
     * Regression test: this used to be enforced only by Controller\Approval\AbstractApprovalAction's
     * own pre-check, leaving the REST API's approveByToken()/rejectByToken() (called directly by
     * webapi.xml, no controller in between) completely unthrottled - a real brute-force gap since
     * both channels share the same anonymous, token-only trust model. Checked BEFORE the token
     * lookup, so a rate-limited caller never even reveals whether the token happens to be valid.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrows429WhenRateLimited(): void
    {
        $this->rateLimiter = $this->createStub(ApprovalRateLimiter::class);
        $this->rateLimiter->method('isAllowed')->willReturn(false);
        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );

        $this->orderApprovalFactory->expects(self::never())->method('create');

        try {
            $this->management->approveByToken('tok');
            self::fail('Expected a WebapiException.');
        } catch (WebapiException $e) {
            self::assertSame(WebapiException::HTTP_TOO_MANY_REQUESTS, $e->getHttpCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenThrows429WhenRateLimited(): void
    {
        $this->rateLimiter = $this->createStub(ApprovalRateLimiter::class);
        $this->rateLimiter->method('isAllowed')->willReturn(false);
        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );

        $this->orderApprovalFactory->expects(self::never())->method('create');

        try {
            $this->management->rejectByToken('tok');
            self::fail('Expected a WebapiException.');
        } catch (WebapiException $e) {
            self::assertSame(WebapiException::HTTP_TOO_MANY_REQUESTS, $e->getHttpCode());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrowsWhenTokenEmpty(): void
    {
        $this->orderApprovalFactory->expects(self::never())->method('create');

        $this->expectException(NoSuchEntityException::class);
        $this->management->approveByToken('');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrowsWhenApprovalNotPending(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(null);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $this->expectException(NoSuchEntityException::class);
        $this->management->approveByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrowsWhenOrderNotFound(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);
        $this->orderApprovalResource->method('claimPending')->willReturn(true);

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(null);
        $this->makeOrderCollection($order);

        $this->expectException(LocalizedException::class);
        $this->management->approveByToken('tok');
    }

    /**
     * An order paid at checkout is already "processing" while it is held, so releasing it must not
     * put it back to the default status of a new order.
     */
    #[AllowMockObjectsWithoutExpectations]
    #[TestWith([Order::STATE_NEW, 'pending'])]
    #[TestWith([Order::STATE_PROCESSING, 'processing'])]
    public function testApproveByTokenReleasesOrderAndMarksApproved(string $state, string $expectedStatus): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $order = $this->createMock(Order::class);
        $this->makePendingOrder($order);
        $order->method('getState')->willReturn($state);
        $order->expects(self::once())->method('setStatus')->with($expectedStatus);
        $this->makeOrderCollection($order);

        $this->orderConfig->method('getStateDefaultStatus')->willReturnMap([
            [Order::STATE_NEW, 'pending'],
            [Order::STATE_PROCESSING, 'processing'],
        ]);
        $this->orderRepository->expects(self::once())->method('save')->with($order);
        $this->orderApprovalResource->expects(self::once())->method('claimPending')
            ->with($approval, OrderApproval::STATUS_APPROVED)->willReturn(true);

        self::assertSame($approval, $this->management->approveByToken('tok'));
    }

    /**
     * Regression test for a real bug a code audit found: approveByToken()/rejectByToken() used to
     * blindly overwrite the order's status once the approval-row claim succeeded, without
     * re-checking that the *order itself* was still in the held "pending approval" state. An
     * admin manually moving the order elsewhere (e.g. to Complete or Canceled) between the hold
     * and this decision - while `ordo_order_approval` still sat "pending" - meant a stale decision
     * link would silently revert that manual change.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrowsWhenOrderIsNoLongerAwaitingApproval(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);
        $this->orderApprovalResource->method('claimPending')->willReturn(true);

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(7);
        $order->method('getStatus')->willReturn('complete');
        $order->expects(self::never())->method('setStatus');
        $this->makeOrderCollection($order);

        $this->orderRepository->expects(self::never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->management->approveByToken('tok');
    }

    /**
     * Regression test for a real race-condition bug a code audit found: approveByToken()/
     * rejectByToken() used to load-then-save without a lock, so two concurrent requests for the
     * same token could both pass the "still pending" check before either wrote, and one order
     * could end up both approved and rejected. claimPending() returning false - meaning another
     * request's conditional UPDATE already won - must stop this request before it ever touches
     * the order.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testApproveByTokenThrowsWhenAnotherRequestAlreadyClaimedTheApproval(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $this->orderApprovalResource->method('claimPending')->willReturn(false);
        $this->orderRepository->expects(self::never())->method('save');

        $this->expectException(NoSuchEntityException::class);
        $this->management->approveByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenCancelsOrderAndMarksRejected(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $order = $this->createMock(Order::class);
        $this->makePendingOrder($order);
        $order->method('canCancel')->willReturn(true);
        $order->expects(self::once())->method('cancel');
        $this->makeOrderCollection($order);

        $this->orderRepository->expects(self::once())->method('save')->with($order);
        $this->orderApprovalResource->expects(self::once())->method('claimPending')
            ->with($approval, OrderApproval::STATUS_REJECTED)->willReturn(true);

        self::assertSame($approval, $this->management->rejectByToken('tok'));
    }

    /**
     * Order::cancel() silently does nothing for a paid order. The decision must not be claimed, so
     * the same link still works once the order was handled.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenLeavesTheDecisionOpenWhenThePaidOrderCannotBeCanceled(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $order = $this->createMock(Order::class);
        $this->makePendingOrder($order);
        $order->method('canCancel')->willReturn(false);
        $order->expects(self::never())->method('cancel');
        $this->makeOrderCollection($order);

        $this->orderApprovalResource->expects(self::never())->method('claimPending');
        $this->orderRepository->expects(self::never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This order is already paid');
        $this->management->rejectByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenThrowsWhenOrderIsNoLongerAwaitingApproval(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);
        $this->orderApprovalResource->method('claimPending')->willReturn(true);

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(7);
        $order->method('getStatus')->willReturn('canceled');
        $order->expects(self::never())->method('cancel');
        $this->makeOrderCollection($order);

        $this->orderRepository->expects(self::never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->management->rejectByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenThrowsWhenTokenEmpty(): void
    {
        $this->expectException(NoSuchEntityException::class);
        $this->management->rejectByToken('');
    }

    /**
     * Same race-condition guard as testApproveByTokenThrowsWhenAnotherRequestAlreadyClaimedTheApproval,
     * for the reject side.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenThrowsWhenAnotherRequestAlreadyClaimedTheApproval(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $order = $this->createMock(Order::class);
        $this->makePendingOrder($order);
        $order->method('canCancel')->willReturn(true);
        $order->expects(self::never())->method('cancel');
        $this->makeOrderCollection($order);

        $this->orderApprovalResource->method('claimPending')->willReturn(false);
        $this->orderRepository->expects(self::never())->method('save');

        $this->expectException(NoSuchEntityException::class);
        $this->management->rejectByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRejectByTokenThrowsWhenOrderNotFound(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(1);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);
        $this->orderApprovalResource->method('claimPending')->willReturn(true);

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(null);
        $this->makeOrderCollection($order);

        $this->expectException(LocalizedException::class);
        $this->management->rejectByToken('tok');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdThrowsWhenNotPending(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(null);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $this->expectException(NoSuchEntityException::class);
        $this->management->getDecisionLinksById(5);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdBuildsUrlsFromTheOrdersOwnStore(): void
    {
        $approval = $this->createMock(OrderApproval::class);
        $approval->method('getId')->willReturn(5);
        $approval->method('isPending')->willReturn(true);
        $approval->method('getToken')->willReturn('secret-token');
        $approval->method('getOrderId')->willReturn(7);
        $this->orderApprovalFactory->method('create')->willReturn($approval);

        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(7);
        $order->method('getStore')->willReturn($store);
        $this->makeOrderCollection($order);

        $links = $this->createMock(OrderApprovalDecisionLinks::class);
        $links->expects(self::once())->method('setApproveUrl')
            ->with('https://example.com/ordo/approval/approve/token/secret-token')
            ->willReturnSelf();
        $links->expects(self::once())->method('setRejectUrl')
            ->with('https://example.com/ordo/approval/reject/token/secret-token')
            ->willReturnSelf();
        $this->decisionLinksFactory->method('create')->willReturn($links);

        self::assertSame($links, $this->management->getDecisionLinksById(5));
    }

    /**
     * buildDecisionLinks() is public because the approval emails (Observer\HoldOrderForApproval,
     * Cron\EscalateStalePendingApprovals) build their links here too - this pins the exact URL
     * shape they all share.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testBuildDecisionLinksStripsTheTrailingSlashAndEmbedsTheToken(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');

        $links = $this->createMock(OrderApprovalDecisionLinks::class);
        $links->expects(self::once())->method('setApproveUrl')
            ->with('https://example.com/ordo/approval/approve/token/tok')->willReturnSelf();
        $links->expects(self::once())->method('setRejectUrl')
            ->with('https://example.com/ordo/approval/reject/token/tok')->willReturnSelf();
        $this->decisionLinksFactory->method('create')->willReturn($links);

        self::assertSame($links, $this->management->buildDecisionLinks($store, 'tok'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdsReturnsEmptyArrayForEmptyInputWithoutQuerying(): void
    {
        $approvalCollectionFactory = $this->createMock(OrderApprovalCollectionFactory::class);
        $approvalCollectionFactory->expects(self::never())->method('create');
        $this->orderApprovalCollectionFactory = $approvalCollectionFactory;

        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );

        self::assertSame([], $this->management->getDecisionLinksByIds([]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdsReturnsEmptyArrayWhenNoneOfTheIdsAreStillPending(): void
    {
        $approvalCollection = $this->createStub(OrderApprovalCollection::class);
        $approvalCollection->method('addFieldToFilter')->willReturnSelf();
        $approvalCollection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $approvalCollectionFactory = $this->createMock(OrderApprovalCollectionFactory::class);
        $approvalCollectionFactory->method('create')->willReturn($approvalCollection);
        $this->orderApprovalCollectionFactory = $approvalCollectionFactory;

        $orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $orderCollectionFactory->expects(self::never())->method('create');
        $this->orderCollectionFactory = $orderCollectionFactory;

        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );

        self::assertSame([], $this->management->getDecisionLinksByIds([5, 9]));
    }

    /**
     * The N+1 fix itself: one approval collection load and one order collection load for the
     * whole batch, not one of each per id - Ui\Component\Listing\Column\OrderApprovalActions is
     * this method's one real caller, and calls it once per grid page.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdsBuildsLinksForEveryStillPendingIdInOneBatch(): void
    {
        $approval5 = $this->createStub(OrderApproval::class);
        $approval5->method('getEntityId')->willReturn(5);
        $approval5->method('getOrderId')->willReturn(70);
        $approval5->method('getToken')->willReturn('tok-5');

        $approval9 = $this->createStub(OrderApproval::class);
        $approval9->method('getEntityId')->willReturn(9);
        $approval9->method('getOrderId')->willReturn(71);
        $approval9->method('getToken')->willReturn('tok-9');

        $approvalCollection = $this->createStub(OrderApprovalCollection::class);
        $approvalCollection->method('addFieldToFilter')->willReturnSelf();
        $approvalCollection->method('getIterator')->willReturn(new \ArrayIterator([$approval5, $approval9]));

        $approvalCollectionFactory = $this->createMock(OrderApprovalCollectionFactory::class);
        $approvalCollectionFactory->expects(self::once())->method('create')->willReturn($approvalCollection);
        $this->orderApprovalCollectionFactory = $approvalCollectionFactory;

        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');

        $order70 = $this->createStub(Order::class);
        $order70->method('getEntityId')->willReturn(70);
        $order70->method('getStore')->willReturn($store);

        $order71 = $this->createStub(Order::class);
        $order71->method('getEntityId')->willReturn(71);
        $order71->method('getStore')->willReturn($store);

        $orderCollection = $this->createStub(OrderCollection::class);
        $orderCollection->method('addFieldToFilter')->willReturnSelf();
        $orderCollection->method('getIterator')->willReturn(new \ArrayIterator([$order70, $order71]));

        $orderCollectionFactory = $this->createMock(OrderCollectionFactory::class);
        $orderCollectionFactory->expects(self::once())->method('create')->willReturn($orderCollection);
        $this->orderCollectionFactory = $orderCollectionFactory;

        $this->decisionLinksFactory->method('create')->willReturnCallback(
            fn () => $this->createMock(OrderApprovalDecisionLinks::class)
        );

        $this->management = new OrderApprovalManagement(
            $this->orderApprovalFactory,
            $this->orderApprovalResource,
            $this->orderApprovalCollectionFactory,
            $this->orderCollectionFactory,
            $this->orderConfig,
            $this->orderRepository,
            $this->decisionLinksFactory,
            $this->rateLimiter,
            $this->remoteAddress
        );

        $links = $this->management->getDecisionLinksByIds([5, 9]);

        self::assertSame([5, 9], array_keys($links));
    }

    /**
     * An approval whose order no longer exists (shouldn't normally happen - foreign key) is
     * skipped rather than building a broken link, same "no actions to show" outcome as any other
     * absent id.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetDecisionLinksByIdsSkipsAnApprovalWhoseOrderIsMissing(): void
    {
        $approval = $this->createStub(OrderApproval::class);
        $approval->method('getEntityId')->willReturn(5);
        $approval->method('getOrderId')->willReturn(70);
        $approval->method('getToken')->willReturn('tok-5');

        $approvalCollection = $this->createStub(OrderApprovalCollection::class);
        $approvalCollection->method('addFieldToFilter')->willReturnSelf();
        $approvalCollection->method('getIterator')->willReturn(new \ArrayIterator([$approval]));
        $this->orderApprovalCollectionFactory->method('create')->willReturn($approvalCollection);

        $orderCollection = $this->createStub(OrderCollection::class);
        $orderCollection->method('addFieldToFilter')->willReturnSelf();
        $orderCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->orderCollectionFactory->method('create')->willReturn($orderCollection);

        self::assertSame([], $this->management->getDecisionLinksByIds([5]));
    }
}
