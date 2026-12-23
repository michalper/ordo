<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Ordo\Automation\Api\Data\FreeGiftEligibilityInterface;
use Ordo\Automation\Api\Data\FreeGiftSelectionInterface;
use Ordo\Automation\Api\FreeGiftManagementInterface;
use Ordo\Automation\Api\GuestFreeGiftManagementInterface;

/**
 * FreeGiftManagement::assertOwnership() still applies: a masked id of a customer's cart is refused.
 */
class GuestFreeGiftManagement implements GuestFreeGiftManagementInterface
{
    public function __construct(
        private readonly FreeGiftManagementInterface $freeGiftManagement,
        private readonly MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId
    ) {
    }

    public function getEligibility(string $cartId): FreeGiftEligibilityInterface
    {
        return $this->freeGiftManagement->getEligibility($this->maskedQuoteIdToQuoteId->execute($cartId));
    }

    public function selectGifts(string $cartId, FreeGiftSelectionInterface $selection): FreeGiftEligibilityInterface
    {
        return $this->freeGiftManagement->selectGifts($this->maskedQuoteIdToQuoteId->execute($cartId), $selection);
    }
}
