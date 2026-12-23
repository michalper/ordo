<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\Store;
use Ordo\Automation\Api\Data\OrderApprovalDecisionLinksInterface;
use Ordo\Automation\Api\Data\OrderApprovalInterface;
use Ordo\Automation\Api\OrderApprovalManagementInterface;
use Ordo\Automation\Model\Approval\ApprovalRateLimiter;
use Ordo\Automation\Model\ResourceModel\OrderApproval as OrderApprovalResource;
use Ordo\Automation\Model\ResourceModel\OrderApproval\CollectionFactory as OrderApprovalCollectionFactory;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;

/**
 * The one place the approve/reject decision is actually made — both the email-link controllers
 * (Controller/Approval/{Approve,Reject}.php) and the REST API (webapi.xml) call into this, so
 * the business logic (token lookup, order release/cancel, approval bookkeeping) exists exactly
 * once regardless of which channel triggered it.
 *
 * Rate limiting (ApprovalRateLimiter) lives here rather than being duplicated per-channel - it
 * used to be enforced only by Controller\Approval\{Approve,Reject}'s own pre-check, leaving the
 * REST API's own `/V1/ordo/order-approvals/:token/approve`/`:token/reject` (same anonymous,
 * token-only trust model) with no throttling at all, a real brute-force gap. Both callers now go
 * through the same check, keyed the same way (token+IP), instead of each channel needing its own.
 */
class OrderApprovalManagement implements OrderApprovalManagementInterface
{
    public function __construct(
        private readonly OrderApprovalFactory $orderApprovalFactory,
        private readonly OrderApprovalResource $orderApprovalResource,
        private readonly OrderApprovalCollectionFactory $orderApprovalCollectionFactory,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly OrderConfig $orderConfig,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderApprovalDecisionLinksFactory $decisionLinksFactory,
        private readonly ApprovalRateLimiter $rateLimiter,
        private readonly RemoteAddress $remoteAddress
    ) {
    }

    public function approveByToken(string $token): OrderApprovalInterface
    {
        $this->enforceRateLimit($token);
        $approval = $this->loadPendingApprovalByToken($token);

        // Claim the decision atomically BEFORE touching the order - two concurrent requests for
        // the same token (double click, a forwarded email opened twice) must never both pass
        // this and both release/cancel the same order. Only the request whose conditional UPDATE
        // actually matches a row (still "pending" at that instant) may proceed.
        if (!$this->orderApprovalResource->claimPending($approval, OrderApproval::STATUS_APPROVED)) {
            throw new NoSuchEntityException(__('Invalid or already-used approval token.'));
        }

        $order = $this->loadOrder($approval->getOrderId());
        $this->assertOrderStillAwaitingApproval($order);

        // Release the order into whatever status is normally the default for its current state —
        // i.e. exactly where it would have landed if it had never been held. Not always "new": an
        // order paid at checkout is already "processing" while it waits here.
        $order->setStatus($this->orderConfig->getStateDefaultStatus((string) $order->getState()));
        $this->orderRepository->save($order);

        return $approval;
    }

    public function rejectByToken(string $token): OrderApprovalInterface
    {
        $this->enforceRateLimit($token);
        $approval = $this->loadPendingApprovalByToken($token);
        $order = $this->loadOrder($approval->getOrderId());

        // Checked before the claim, so the link stays usable: Order::cancel() silently does nothing
        // for a paid order, which used to be recorded as rejected while the order stayed as it was.
        if ($order->getStatus() === AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL && !$order->canCancel()) {
            throw new LocalizedException(
                __('This order is already paid, so it cannot be canceled here. Refund it or handle it in the admin.')
            );
        }

        // Same claim-before-acting reasoning as approveByToken() above.
        if (!$this->orderApprovalResource->claimPending($approval, OrderApproval::STATUS_REJECTED)) {
            throw new NoSuchEntityException(__('Invalid or already-used approval token.'));
        }

        $this->assertOrderStillAwaitingApproval($order);

        // cancel() also releases any reserved inventory back to stock.
        $order->cancel();
        $this->orderRepository->save($order);

        return $approval;
    }

    public function getDecisionLinksById(int $entityId): OrderApprovalDecisionLinksInterface
    {
        /** @var OrderApproval $approval */
        $approval = $this->orderApprovalFactory->create();
        $this->orderApprovalResource->load($approval, $entityId);

        if (!$approval->getId() || !$approval->isPending()) {
            throw new NoSuchEntityException(
                __('Order approval with id "%1" does not exist or is no longer pending.', $entityId)
            );
        }

        // The order's own store, not "whatever store happens to be in scope right now" - see
        // Observer\HoldOrderForApproval::sendApprovalRequestEmail()'s own comment for the same
        // fix and the multi-store bug it closes.
        $order = $this->loadOrder($approval->getOrderId());

        return $this->buildDecisionLinks($order->getStore(), (string) $approval->getToken());
    }

    public function getDecisionLinksByIds(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        $approvals = $this->orderApprovalCollectionFactory->create();
        $approvals->addFieldToFilter('entity_id', ['in' => $entityIds]);
        $approvals->addFieldToFilter('status', OrderApproval::STATUS_PENDING);

        $orderIdByApprovalId = [];
        foreach ($approvals as $approval) {
            /** @var OrderApproval $approval */
            $orderIdByApprovalId[(int) $approval->getEntityId()] = (int) $approval->getOrderId();
        }

        if ($orderIdByApprovalId === []) {
            return [];
        }

        // One batched order load for the whole page instead of one per row - the actual N+1
        // this method exists to close (Ui\Component\Listing\Column\OrderApprovalActions used to
        // call getDecisionLinksById(), and so this same loadOrder()-per-call, once per grid row).
        $orders = $this->orderCollectionFactory->create();
        $orders->addFieldToFilter('entity_id', ['in' => array_unique(array_values($orderIdByApprovalId))]);

        $storeByOrderId = [];
        foreach ($orders as $order) {
            /** @var Order $order */
            $storeByOrderId[(int) $order->getEntityId()] = $order->getStore();
        }

        $links = [];
        foreach ($approvals as $approval) {
            /** @var OrderApproval $approval */
            $entityId = (int) $approval->getEntityId();
            $store = $storeByOrderId[$orderIdByApprovalId[$entityId]] ?? null;

            // The referenced order no longer exists - shouldn't normally happen (foreign key),
            // but skip rather than build a broken link if it somehow does.
            if ($store === null) {
                continue;
            }

            $links[$entityId] = $this->buildDecisionLinks($store, (string) $approval->getToken());
        }

        return $links;
    }

    /**
     * The single place the approve/reject token-link URLs are spelled out - the email senders
     * (Observer\HoldOrderForApproval, Cron\EscalateStalePendingApprovals) build theirs here too,
     * so a route change can't leave the emails and the REST payload disagreeing.
     */
    public function buildDecisionLinks(Store $store, string $token): OrderApprovalDecisionLinksInterface
    {
        $baseUrl = rtrim((string) $store->getBaseUrl(), '/');

        /** @var OrderApprovalDecisionLinks $links */
        $links = $this->decisionLinksFactory->create();
        $links->setApproveUrl($baseUrl . '/ordo/approval/approve/token/' . $token);
        $links->setRejectUrl($baseUrl . '/ordo/approval/reject/token/' . $token);

        return $links;
    }

    /**
     * @throws WebapiException HTTP 429 once this token+IP has exceeded
     *  ApprovalRateLimiter::MAX_ATTEMPTS within its window - the same message/reasoning
     *  Controller\Approval\AbstractApprovalAction's own (now-removed) pre-check used, but a real
     *  HTTP status code matters here since this path is also reached directly over REST, not
     *  just through a controller redirect.
     */
    private function enforceRateLimit(string $token): void
    {
        $ip = (string) $this->remoteAddress->getRemoteAddress();

        if (!$this->rateLimiter->isAllowed($token, $ip)) {
            throw new WebapiException(
                __('Too many attempts. Please wait a while and try again.'),
                0,
                WebapiException::HTTP_TOO_MANY_REQUESTS
            );
        }
    }

    /**
     * Looks up the approval by its token, only if it's still pending — an already-decided
     * token is not reusable, so a second click (or a forwarded email) can't flip the decision.
     */
    private function loadPendingApprovalByToken(string $token): OrderApproval
    {
        if ($token === '') {
            throw new NoSuchEntityException(__('Invalid or already-used approval token.'));
        }

        /** @var OrderApproval $approval */
        $approval = $this->orderApprovalFactory->create();
        $this->orderApprovalResource->loadByToken($approval, $token);

        if (!$approval->getId() || !$approval->isPending()) {
            throw new NoSuchEntityException(__('Invalid or already-used approval token.'));
        }

        return $approval;
    }

    /**
     * `claimPending()` guards against two concurrent requests both acting on the same *approval*
     * row, but that's a different state machine than the *order's* own status - an admin could
     * have manually moved the order elsewhere (e.g. straight to Complete, or Canceled) between
     * the hold and this decision while the `ordo_order_approval` row was still sitting "pending".
     * Without this check, a stale decision link would silently overwrite whatever status the
     * admin had already set, back to "released"/"canceled" as if nothing had happened since.
     */
    private function assertOrderStillAwaitingApproval(Order $order): void
    {
        if ($order->getStatus() !== AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL) {
            throw new LocalizedException(
                __('This order is no longer awaiting approval and cannot be acted on via this link.')
            );
        }
    }

    private function loadOrder(int $orderId): Order
    {
        /** @var Order|null $order */
        $order = $this->orderCollectionFactory->create()
            ->addFieldToFilter('entity_id', $orderId)
            ->getFirstItem();

        if (!$order || !$order->getId()) {
            throw new LocalizedException(__('The order for this approval could not be found.'));
        }

        return $order;
    }
}
