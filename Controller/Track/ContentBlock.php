<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Track;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\ContentBlock as ContentBlockModel;
use Ordo\Automation\Model\ContentBlock\Producer\PersonalizedProducerInterface;
use Ordo\Automation\Model\ContentBlock\ProducerPool;
use Ordo\Automation\Model\ContentBlockRepository;

/**
 * The personalized half of a content block on a full-page-cached page (see
 * Block\Frontend\ContentBlock\Render's docblock): returns the logged-in customer's own variant
 * of one personalized content block, for content-block-personalize.js to swap in. Never cached
 * (Magento's JSON default), since the answer is per customer.
 *
 * Bounded cost: one content block lookup by identifier plus one producer render for one
 * customer (RecommendationProducer: the single-customer recommendation queries plus up to
 * `count` products). Only personalized, enabled blocks are served - anything else answers
 * html=null and the cached guest variant stays. A guest (expired session, stale flag cookie)
 * gets logged_in=false so the script can drop its flag.
 */
class ContentBlock extends Action implements HttpGetActionInterface
{
    private const int MAX_IDENTIFIER_LENGTH = 64;

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly CustomerSession $customerSession,
        private readonly ContentBlockRepository $contentBlockRepository,
        private readonly ProducerPool $producerPool
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->customerSession->isLoggedIn()) {
            return $result->setData(['logged_in' => false, 'html' => null]);
        }

        $identifier = $this->getRequest()->getParam('identifier');
        $identifier = is_scalar($identifier) ? substr((string) $identifier, 0, self::MAX_IDENTIFIER_LENGTH) : '';
        $block = $identifier !== '' ? $this->contentBlockRepository->getByIdentifier($identifier) : null;
        if (!$block instanceof ContentBlockModel || !$block->isEnabled()) {
            return $result->setData(['logged_in' => true, 'html' => null]);
        }

        $producer = $this->producerPool->get($block->getType());
        if (!$producer instanceof PersonalizedProducerInterface) {
            return $result->setData(['logged_in' => true, 'html' => null]);
        }

        $html = $producer->render($block, ['customer_id' => (int) $this->customerSession->getCustomerId()]);

        return $result->setData(['logged_in' => true, 'html' => $html]);
    }
}
