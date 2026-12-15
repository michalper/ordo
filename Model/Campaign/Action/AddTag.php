<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

/**
 * Params: {"tags": ["vip", "loyal"]}. Context must include "customer_id". Adds every tag in the
 * list - no match_mode here, that's a condition-only concept (what you check for), not something
 * an action (what you do) needs.
 */
class AddTag extends AbstractTagListAction
{
    protected function applyTags(int $customerId, array $tags): void
    {
        $this->customerTagManager->addTags($customerId, $tags);
    }
}
