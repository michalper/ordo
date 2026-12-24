<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\CampaignInterface;
use Ordo\Automation\Api\Data\CampaignSearchResultsInterface;

interface CampaignRepositoryInterface
{
    /**
     * @param \Ordo\Automation\Api\Data\CampaignInterface $campaign
     * @return \Ordo\Automation\Api\Data\CampaignInterface
     * @throws CouldNotSaveException
     */
    public function save(CampaignInterface $campaign): CampaignInterface;

    /**
     * @param int $entityId
     * @return \Ordo\Automation\Api\Data\CampaignInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $entityId): CampaignInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\CampaignSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): CampaignSearchResultsInterface;

    /**
     * @param \Ordo\Automation\Api\Data\CampaignInterface $campaign
     * @return bool
     */
    public function delete(CampaignInterface $campaign): bool;

    /**
     * @param int $entityId
     * @return bool
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function deleteById(int $entityId): bool;
}
