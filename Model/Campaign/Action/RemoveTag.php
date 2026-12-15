<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

/**
 * Params: {"tags": ["vip_candidate"]}. Context must include "customer_id". Removes every listed
 * tag the customer has; a tag the customer doesn't have is silently skipped. The counterpart of
 * add_tag - e.g. drop a "cart_abandoner" tag once the same customer places an order.
 */
class RemoveTag extends AbstractTagListAction
{
    protected function applyTags(int $customerId, array $tags): void
    {
        $this->customerTagManager->removeTags($customerId, $tags);
    }
}
