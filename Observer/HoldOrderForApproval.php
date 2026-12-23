<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Approval\ApprovalTokenGenerator;
use Ordo\Automation\Model\OrderApproval;
use Ordo\Automation\Model\OrderApprovalFactory;
use Ordo\Automation\Model\OrderApprovalManagement;
use Ordo\Automation\Model\Queue\QueuedEmailPublisher;
use Ordo\Automation\Model\ResourceModel\OrderApproval as OrderApprovalResource;
use Ordo\Automation\Setup\Patch\Data\AddCustomerSpendLimitAttributes;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use Psr\Log\LoggerInterface;

/**
 * Fires right after an order is placed. If the ordering customer has both a spend limit and
 * an approval-admin email configured, and this order is over the limit, the order is held
 * (status -> pending approval, same "new" state so inventory reservation is untouched) and an
 * approve/reject email is queued for the admin with a token-based link — no login required, so a
 * busy admin can act from their phone without hunting for credentials. Queued, not sent here: the
 * customer placing the order must not wait for the mail server (docs/adr/0139).
 */
class HoldOrderForApproval implements ObserverInterface
{
    private const string XML_PATH_EMAIL_TEMPLATE = 'ordo_order_approval_request';

    public function __construct(
        private readonly Config $config,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly OrderResource $orderResource,
        private readonly OrderApprovalFactory $orderApprovalFactory,
        private readonly OrderApprovalResource $orderApprovalResource,
        private readonly ApprovalTokenGenerator $tokenGenerator,
        private readonly QueuedEmailPublisher $queuedEmailPublisher,
        private readonly OrderApprovalManagement $orderApprovalManagement,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order) {
            return;
        }

        // This order's own store, not the ambient ScopeInterface::SCOPE_STORE default - same
        // reasoning as queueApprovalRequestEmail()'s own $order->getStore() use below.
        if (!$this->config->isOrderApprovalEnabled((int) $order->getStore()->getId())) {
            return;
        }

        $customer = $this->resolveCustomer($order);
        if (!$customer instanceof \Magento\Customer\Api\Data\CustomerInterface) {
            return;
        }

        $spendLimitAttribute = $customer->getCustomAttribute(AddCustomerSpendLimitAttributes::ATTRIBUTE_SPEND_LIMIT);
        $adminEmailAttribute = $customer->getCustomAttribute(
            AddCustomerSpendLimitAttributes::ATTRIBUTE_APPROVAL_ADMIN_EMAIL
        );

        $spendLimit = $spendLimitAttribute ? (float) $spendLimitAttribute->getValue() : 0.0;
        $adminEmail = $adminEmailAttribute ? (string) $adminEmailAttribute->getValue() : '';

        // getBaseGrandTotal(), not getGrandTotal() - same reasoning as CreditLimitCalculator's
        // own base_total_due choice: spend_limit is one flat attribute value, not a per-currency
        // one, so comparing it against the order's own (possibly foreign) currency total on a
        // multi-currency/multi-website install would hold orders incorrectly, in either
        // direction, depending on the exchange rate.
        if ($spendLimit <= 0.0 || $adminEmail === '' || (float) $order->getBaseGrandTotal() <= $spendLimit) {
            return;
        }

        $token = $this->tokenGenerator->generate();

        // Order the two saves this way deliberately: at this point in the order-placement
        // flow (sales_order_place_after, dispatched from within Order's own save process),
        // $order->getEntityId() is reliably still null — this save() call is what actually
        // performs the insert and assigns it. Building the approval row before this point
        // would silently record order_id as 0 (found running this against a real checkout;
        // see VERIFICATION.md). Reading getEntityId() only after this save is what makes it
        // safe.
        $order->setStatus(AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
        $this->orderResource->save($order);

        /** @var OrderApproval $approval */
        $approval = $this->orderApprovalFactory->create();
        $approval->setData([
            'order_id' => $order->getEntityId(),
            'admin_email' => $adminEmail,
            'token' => $token,
            'status' => OrderApproval::STATUS_PENDING,
        ]);
        $this->orderApprovalResource->save($approval);

        try {
            $this->queueApprovalRequestEmail($order, $adminEmail, $token);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: failed to queue the approval request email for order #%d: %s',
                $order->getEntityId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * A spend-limit/approval-admin-email attribute only exists on a *registered* customer record
     * - so before this method resolved strictly by `$order->getCustomerId()`, anyone with those
     * attributes configured could dodge approval entirely just by checking out as a guest with
     * the same email (no login required, `getCustomerId()` stays null). Falling back to an
     * email+website lookup closes that: a guest order whose email matches a real customer
     * account is still checked against that account's limit. A genuine one-off guest with no
     * matching account (the common case) simply won't resolve to anything here, same as before.
     */
    private function resolveCustomer(Order $order): ?CustomerInterface
    {
        $customerId = (int) $order->getCustomerId();
        if ($customerId > 0) {
            try {
                return $this->customerRepository->getById($customerId);
            } catch (\Throwable) {
                return null;
            }
        }

        $email = (string) $order->getCustomerEmail();
        if ($email === '') {
            return null;
        }

        try {
            $websiteId = (int) $order->getStore()->getWebsiteId();
            return $this->customerRepository->get($email, $websiteId);
        } catch (\Throwable) {
            return null;
        }
    }

    private function queueApprovalRequestEmail(Order $order, string $adminEmail, string $token): void
    {
        // This order's own store, not StoreManagerInterface::getStore()'s "current" store - the
        // latter is whatever store happened to be in scope on whatever process/request runs this
        // observer (a cron-driven reindex, a different storefront's checkout, an admin action),
        // not necessarily the store the order was actually placed on. On a multi-store install
        // that mismatch sent decision-link emails pointing at the wrong storefront's base URL.
        $store = $order->getStore();
        $links = $this->orderApprovalManagement->buildDecisionLinks($store, $token);

        $this->queuedEmailPublisher->publish(
            self::XML_PATH_EMAIL_TEMPLATE,
            [
                'order_increment_id' => $order->getIncrementId(),
                'order_total' => $order->formatPriceTxt((float) $order->getGrandTotal()),
                'customer_name' => trim(
                    $order->getCustomerFirstname() . ' ' . $order->getCustomerLastname()
                ),
                'approve_url' => $links->getApproveUrl(),
                'reject_url' => $links->getRejectUrl(),
            ],
            $adminEmail,
            store: $store
        );
    }
}
