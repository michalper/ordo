<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Campaign;

use Magento\Framework\Pricing\Helper\Data as PricingHelper;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\CampaignFunnelStats;

/**
 * Read-only view of one campaign's funnel (sent → delivered → opened → clicked → converted),
 * one row per split-test variant — reads the same 'ordo_campaign' registry entry
 * Block\Adminhtml\Campaign\Edit\Flow already reads, so this needs no controller changes of its
 * own to know which campaign is being edited.
 */
class FunnelViewModel implements ArgumentInterface
{
    /**
     * @var array<int, array{variant: string|null, sent: int, delivered: int, opened: int,
     *     clicked: int, converted: int, conversion_rate: float, revenue: float}>|null
     */
    private ?array $funnelRows = null;

    public function __construct(
        private readonly Registry $registry,
        private readonly CampaignFunnelStats $campaignFunnelStats,
        private readonly PricingHelper $pricingHelper
    ) {
    }

    private function getCampaign(): ?Campaign
    {
        $campaign = $this->registry->registry('ordo_campaign');
        return $campaign instanceof Campaign ? $campaign : null;
    }

    public function hasCampaign(): bool
    {
        $campaign = $this->getCampaign();
        return $campaign instanceof Campaign && (bool) $campaign->getEntityId();
    }

    /**
     * @return array<int, array{
     *     variant: string|null,
     *     sent: int,
     *     delivered: int,
     *     opened: int,
     *     clicked: int,
     *     converted: int,
     *     conversion_rate: float,
     *     revenue: float
     * }>
     */
    public function getFunnelRows(): array
    {
        // Memoized - found during a full-repo /simplify sweep: the template calls both this and
        // hasVariants() below (which itself calls this), so without caching the two aggregate
        // queries CampaignFunnelStats::getForCampaign() runs ran twice per campaign-edit page
        // load for no reason - the campaign being edited can't change mid-request.
        if ($this->funnelRows !== null) {
            return $this->funnelRows;
        }

        $campaign = $this->getCampaign();
        if (!$campaign instanceof Campaign || !$campaign->getEntityId()) {
            return $this->funnelRows = [];
        }

        return $this->funnelRows = $this->campaignFunnelStats->getForCampaign((int) $campaign->getEntityId());
    }

    /**
     * True once any row has a non-null variant — drives whether the template shows a "Variant"
     * column at all, so a campaign that never used a split action doesn't show an empty/dashed
     * column for no reason.
     */
    public function hasVariants(): bool
    {
        foreach ($this->getFunnelRows() as $row) {
            if ($row['variant'] !== null) {
                return true;
            }
        }

        return false;
    }

    public function formatCurrency(float $amount): string
    {
        return (string) $this->pricingHelper->currency($amount, true, false);
    }
}
