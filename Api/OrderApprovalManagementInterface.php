<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\OrderApprovalDecisionLinksInterface;
use Ordo\Automation\Api\Data\OrderApprovalInterface;

/**
 * Token-authenticated decision endpoints — mirrors the email approve/reject links
 * (Controller/Approval/{Approve,Reject}.php), which delegate to this same service. Possession
 * of the token is the credential, matching the original "no login required" email-link design,
 * so these routes are intentionally anonymous in webapi.xml, not admin-token protected.
 */
interface OrderApprovalManagementInterface
{
    /**
     * Releases the order into whatever status is normally the default for the "new" state.
     *
     * @param string $token
     * @return \Ordo\Automation\Api\Data\OrderApprovalInterface
     * @throws NoSuchEntityException if the token doesn't match a still-pending approval
     * @throws LocalizedException if the held order itself can no longer be found
     */
    public function approveByToken(string $token): OrderApprovalInterface;

    /**
     * Cancels the order (releasing reserved inventory).
     *
     * @param string $token
     * @return \Ordo\Automation\Api\Data\OrderApprovalInterface
     * @throws NoSuchEntityException if the token doesn't match a still-pending approval
     * @throws LocalizedException if the held order itself can no longer be found
     */
    public function rejectByToken(string $token): OrderApprovalInterface;

    /**
     * Admin-only (unlike approveByToken/rejectByToken above) — retrieves the approve/reject
     * URLs for a still-pending approval by its entity_id, without needing the original email.
     * Closes the gap documented in API.md: a headless client (e.g. a sales-rep mobile app)
     * previously had no way to act on a pending approval except through the email link.
     *
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\OrderApprovalDecisionLinksInterface
     * @throws NoSuchEntityException if the approval doesn't exist or is no longer pending
     */
    public function getDecisionLinksById(int $entityId): OrderApprovalDecisionLinksInterface;

    /**
     * Batched form of getDecisionLinksById() — one call for a whole grid page's pending rows
     * instead of one per row (Ui\Component\Listing\Column\OrderApprovalActions's own reason for
     * needing this — an N+1 found by a code audit). An id from $entityIds that's since been
     * decided (or never existed) is simply absent from the returned array, not an error, same
     * "no actions to show" as getDecisionLinksById()'s own NoSuchEntityException means there.
     *
     * @param int[] $entityIds
     * @return array<int, OrderApprovalDecisionLinksInterface> keyed by entity_id
     */
    public function getDecisionLinksByIds(array $entityIds): array;
}
