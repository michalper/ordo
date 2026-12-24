<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\OfferInterface;
use Ordo\Automation\Api\Data\OfferSearchResultsInterface;

interface OfferRepositoryInterface
{
    /**
     * @param \Ordo\Automation\Api\Data\OfferInterface $offer
     * @return \Ordo\Automation\Api\Data\OfferInterface
     * @throws CouldNotSaveException
     */
    public function save(OfferInterface $offer): OfferInterface;

    /**
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\OfferInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $entityId): OfferInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\OfferSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): OfferSearchResultsInterface;

    /**
     * @param \Ordo\Automation\Api\Data\OfferInterface $offer
     * @return bool
     */
    public function delete(OfferInterface $offer): bool;

    /**
     * @param int $entityId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function deleteById(int $entityId): bool;
}
