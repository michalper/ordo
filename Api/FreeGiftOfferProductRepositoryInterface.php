<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\FreeGiftOfferProductInterface;
use Ordo\Automation\Api\Data\FreeGiftOfferProductSearchResultsInterface;

interface FreeGiftOfferProductRepositoryInterface
{
    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferProductInterface $product
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferProductInterface
     * @throws CouldNotSaveException
     */
    public function save(FreeGiftOfferProductInterface $product): FreeGiftOfferProductInterface;

    /**
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferProductInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $entityId): FreeGiftOfferProductInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\FreeGiftOfferProductSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): FreeGiftOfferProductSearchResultsInterface;

    /**
     * @param \Ordo\Automation\Api\Data\FreeGiftOfferProductInterface $product
     * @return bool
     */
    public function delete(FreeGiftOfferProductInterface $product): bool;

    /**
     * @param int $entityId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function deleteById(int $entityId): bool;
}
