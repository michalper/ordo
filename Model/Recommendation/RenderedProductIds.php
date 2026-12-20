<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

/**
 * Lets a storefront block learn which products ProductRecommendationRenderer just put into its
 * HTML, so the block can tag the cached page with those products (cat_p_{id}) and a price or
 * name change purges it - see Block\Frontend\ContentBlock\Render::getIdentities().
 *
 * Records only between begin() and end(): the renderer also runs inside the long-lived campaign
 * queue consumer, where nobody calls begin(), so nothing accumulates there.
 */
class RenderedProductIds
{
    /** @var array<int, true>|null */
    private ?array $ids = null;

    public function begin(): void
    {
        $this->ids = [];
    }

    public function record(int $productId): void
    {
        if ($this->ids !== null) {
            $this->ids[$productId] = true;
        }
    }

    /**
     * @return int[] the product ids recorded since begin(), each once; recording stops
     */
    public function end(): array
    {
        $ids = array_keys($this->ids ?? []);
        $this->ids = null;

        return $ids;
    }
}
