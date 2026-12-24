<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\FreeGiftOfferTierInterface;
use Ordo\Automation\Api\Data\FreeGiftOfferTierSearchResultsInterface;

interface FreeGiftOfferTierRepositoryInterface
{
    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferTierInterface $tier
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferTierInterface
     * @throws CouldNotSaveException
     */
    public function save(FreeGiftOfferTierInterface $tier): FreeGiftOfferTierInterface;

    /**
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferTierInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $entityId): FreeGiftOfferTierInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferTierSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): FreeGiftOfferTierSearchResultsInterface;

    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferTierInterface $tier
     * @return bool
     */
    public function delete(FreeGiftOfferTierInterface $tier): bool;

    /**
     * @param int $entityId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function deleteById(int $entityId): bool;
}
