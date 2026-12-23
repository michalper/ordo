<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\Campaign\CustomerStoreRunner;
use Ordo\Automation\Model\ContentBlock;
use Ordo\Automation\Model\ContentBlock\Producer\ProducerInterface;
use Ordo\Automation\Model\ContentBlock\ProducerPool;
use Ordo\Automation\Model\ContentBlockRepository;
use Ordo\Automation\Model\ResourceModel\ContentBlock\CollectionFactory as ContentBlockCollectionFactory;

/**
 * Params: {"content_block_id": 3, "output_key": "dynamic_content_html"} — output_key defaults
 * to "dynamic_content_html" so a "send_email" action after this one on the same campaign can
 * render {{var dynamic_content_html|raw}} without any per-campaign configuration, same
 * always-write-something-into-context convention as AddProductRecommendations. A missing/
 * disabled/unresolvable content block is a fail-quiet no-op (empty string written, not an
 * exception) — the email template's own {{depend}} block handles the empty case.
 */
class AddDynamicContent implements ActionInterface
{
    private const string DEFAULT_OUTPUT_KEY = 'dynamic_content_html';

    public function __construct(
        private readonly ContentBlockRepository $contentBlockRepository,
        private readonly ProducerPool $producerPool,
        private readonly ContentBlockCollectionFactory $contentBlockCollectionFactory,
        private readonly CustomerStoreRunner $customerStoreRunner
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $outputKey = (string) ($params['output_key'] ?? self::DEFAULT_OUTPUT_KEY);
        $blockId = (int) ($params['content_block_id'] ?? 0);
        if ($blockId <= 0) {
            $context[$outputKey] = '';
            return;
        }

        $block = $this->contentBlockRepository->getById($blockId);
        if (!$block instanceof ContentBlock || !$block->isEnabled()) {
            $context[$outputKey] = '';
            return;
        }

        $producer = $this->producerPool->get($block->getType());
        $customerId = $context['customer_id'] ?? 0;
        $context[$outputKey] = $producer instanceof ProducerInterface
            ? $this->customerStoreRunner->run(
                is_numeric($customerId) ? (int) $customerId : 0,
                static fn (): string => $producer->render($block, $context)
            )
            : '';
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'content_block_id',
                'label' => (string) __('Content block'),
                'options' => $this->getContentBlockOptions(),
            ],
            ['name' => 'output_key', 'label' => (string) __('Output variable name (optional)')],
        ];
    }

    /**
     * entity_id => "name (type)" for every enabled content block - same query
     * Block\Adminhtml\Campaign\Edit\Flow::getContentBlockOptions() used to run itself, before
     * this method moved here.
     *
     * @return array<int, string>
     */
    private function getContentBlockOptions(): array
    {
        $collection = $this->contentBlockCollectionFactory->create();
        $collection->addFieldToFilter('enabled', 1);

        $options = [];
        foreach ($collection as $block) {
            /** @var ContentBlock $block */
            $options[(int) $block->getEntityId()] = $block->getName() . ' (' . $block->getType() . ')';
        }

        return $options;
    }
}
