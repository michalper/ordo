<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ContentBlock\Producer;

/**
 * A producer whose output depends on context['customer_id'] (RecommendationProducer). On a
 * full-page-cached storefront page the customer session is always a guest while rendering, so
 * Block\Frontend\ContentBlock\Render puts the guest variant into the cached page and lets
 * view/frontend/web/js/content-block-personalize.js swap in the logged-in customer's own
 * variant from Controller\Track\ContentBlock - see docs/adr for the personalized content block
 * lazy-load.
 */
interface PersonalizedProducerInterface extends ProducerInterface
{
}
