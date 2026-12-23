<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\Segment as SegmentModel;

class Segment extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('ordo_segment', 'entity_id');
    }

    /**
     * Whether the customer belongs to one of these websites.
     *
     * @param int[] $websiteIds
     */
    public function isCustomerOnWebsites(int $customerId, array $websiteIds): bool
    {
        $connection = $this->_resources->getConnection();

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->getTable('customer_entity'), 'entity_id')
                ->where('entity_id = ?', $customerId)
                ->where('website_id IN (?)', $websiteIds)
        );
    }

    /**
     * Reads the segment's websites together with the segment, so checking a customer against many
     * segments in one request doesn't run one more query for each of them.
     */
    protected function _getLoadSelect($field, $value, $object)
    {
        $websites = $this->_resources->getConnection()->select()
            ->from(['sw' => $this->getTable('ordo_segment_website')], [new \Zend_Db_Expr('GROUP_CONCAT(sw.website_id)')])
            ->where('sw.segment_id = ' . $this->getMainTable() . '.entity_id');

        return parent::_getLoadSelect($field, $value, $object)
            ->columns([SegmentModel::LOADED_WEBSITE_IDS => new \Zend_Db_Expr('(' . $websites . ')')]);
    }
}
