<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\CustomerTagManager;

/**
 * Shared shape of add_tag/remove_tag: params {"tags": [...]}, context "customer_id". Trims the
 * list, drops blanks, and hands the rest to applyTags() - the only part that differs.
 */
abstract class AbstractTagListAction implements ActionInterface
{
    public function __construct(
        protected readonly CustomerTagManager $customerTagManager
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $customerId = (int) ($context['customer_id'] ?? 0);
        $tags = $this->tagsFrom($params);

        if ($customerId <= 0 || $tags === []) {
            return;
        }

        $this->applyTags($customerId, $tags);
    }

    /**
     * @param array<string, mixed> $params
     * @return string[] trimmed, without blanks
     */
    protected function tagsFrom(array $params): array
    {
        $tags = $params['tags'] ?? [];
        if (!is_array($tags)) {
            return [];
        }

        $tags = array_map(static fn (mixed $tag): string => trim((string) $tag), $tags);

        return array_values(array_filter($tags, static fn (string $tag): bool => $tag !== ''));
    }

    public function getParamFields(): array
    {
        return [
            ['name' => 'tags', 'label' => (string) __('Tags'), 'type' => 'tag_multiselect'],
        ];
    }

    /**
     * @param string[] $tags non-empty, trimmed
     */
    abstract protected function applyTags(int $customerId, array $tags): void;
}
