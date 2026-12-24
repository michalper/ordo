<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\FreeGiftEligibilityInterface;
use Ordo\Automation\Api\Data\FreeGiftSelectionInterface;

/**
 * FreeGiftManagementInterface for a guest, who has no token: the masked cart id is the secret, as in
 * Magento's own guest-carts routes.
 */
interface GuestFreeGiftManagementInterface
{
    /**
     * @param string $cartId Masked cart id.
     * @return \Ordo\Automation\Api\Data\FreeGiftEligibilityInterface
     * @throws NoSuchEntityException
     */
    public function getEligibility(string $cartId): FreeGiftEligibilityInterface;

    /**
     * @param string $cartId Masked cart id.
     * @param \Ordo\Automation\Api\Data\FreeGiftSelectionInterface $selection
     * @return \Ordo\Automation\Api\Data\FreeGiftEligibilityInterface
     * @throws NoSuchEntityException
     * @throws InputException
     * @throws LocalizedException
     */
    public function selectGifts(string $cartId, FreeGiftSelectionInterface $selection): FreeGiftEligibilityInterface;
}
