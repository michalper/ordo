<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Api\Data\OfferInterface;

class Offer extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('ordo_offer', 'entity_id');
    }

    /**
     * Atomically applies a self-extension - a plain load()-then-save() lets two concurrent
     * self-extend requests for the same offer both read the same pre-increment extension_count,
     * both pass the "under the max" check, and race each other to write: the loser's expiry
     * update is silently overwritten by whichever request commits last (a lost update), yet
     * both still land on the same final extension_count, quietly understating how many times the
     * offer was actually extended. This does the update as a single conditional
     * UPDATE ... WHERE extension_count = :expected, so only whichever request's UPDATE still
     * matches the row it read may proceed; the loser sees 0 affected rows and the caller decides
     * whether that means "someone else already extended it" or "genuinely at the max".
     */
    public function claimSelfExtension(
        OfferInterface $model,
        string $newExpiresAt,
        int $expectedExtensionCount
    ): bool {
        $connection = $this->getConnection();
        $newExtensionCount = $expectedExtensionCount + 1;

        $affectedRows = $connection->update(
            $this->getMainTable(),
            ['expires_at' => $newExpiresAt, 'extension_count' => $newExtensionCount],
            [
                'entity_id = ?' => (int) $model->getEntityId(),
                'extension_count = ?' => $expectedExtensionCount,
                'status = ?' => OfferInterface::STATUS_SENT,
            ]
        );

        if ($affectedRows > 0) {
            $model->setExpiresAt($newExpiresAt);
            $model->setExtensionCount($newExtensionCount);
        }

        return $affectedRows > 0;
    }

    /**
     * Marks every "sent" offer whose expires_at has passed as "expired" - Cron\ExpireOverdueOffers
     * used to load()/save() each one individually (one UPDATE per offer, every run); a single
     * batch UPDATE does the same thing in one round trip regardless of how many offers are due,
     * same shape as every other "mark these rows done" claim in this module.
     *
     * @param list<int>|null $storeIds only offers of customers of these store views, null for all
     * @return int how many offers were actually marked expired, for the cron's own run summary.
     */
    public function expireOverdue(string $today, ?array $storeIds = null): int
    {
        /** @var AdapterInterface $connection */
        $connection = $this->getConnection();
        $where = [
            'status = ?' => OfferInterface::STATUS_SENT,
            'expires_at < ?' => $today,
        ];
        if ($storeIds !== null) {
            $where['customer_id IN (?)'] = $connection->select()
                ->from($this->getTable('customer_entity'), ['entity_id'])
                ->where('store_id IN (?)', $storeIds);
        }

        return (int) $connection->update(
            $this->getMainTable(),
            ['status' => OfferInterface::STATUS_EXPIRED],
            $where
        );
    }
}
