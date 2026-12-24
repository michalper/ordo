<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\FreeGiftOfferInterface;
use Ordo\Automation\Api\Data\FreeGiftOfferSearchResultsInterface;

interface FreeGiftOfferRepositoryInterface
{
    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferInterface $offer
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferInterface
     * @throws CouldNotSaveException
     */
    public function save(FreeGiftOfferInterface $offer): FreeGiftOfferInterface;

    /**
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $entityId): FreeGiftOfferInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): FreeGiftOfferSearchResultsInterface;

    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferInterface $offer
     * @return bool
     */
    public function delete(FreeGiftOfferInterface $offer): bool;

    /**
     * @param int $entityId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function deleteById(int $entityId): bool;
}
