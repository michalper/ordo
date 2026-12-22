<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Loyalty;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\LoyaltyPointsManager;

/**
 * Rebuilds ordo_loyalty_points_monthly, the per-month earned/redeemed/expired/net point totals the
 * loyalty points report reads (docs/adr/0131), from ordo_loyalty_points_ledger. A full rebuild,
 * not an incremental one, so ledger rows removed by a customer erasure drop out of the totals too.
 */
class LoyaltyMonthlyTotals
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return int months stored
     */
    public function recount(): int
    {
        $connection = $this->resourceConnection->getConnection();
        $monthlyTable = $this->resourceConnection->getTableName('ordo_loyalty_points_monthly');

        $monthly = $connection->select()
            ->from($this->resourceConnection->getTableName('ordo_loyalty_points_ledger'), [
                'month' => new \Zend_Db_Expr("DATE_FORMAT(created_at, '%Y-%m-01')"),
                'earned' => new \Zend_Db_Expr(
                    "SUM(CASE WHEN type = '" . LoyaltyPointsManager::TYPE_EARN . "' THEN points_delta ELSE 0 END)"
                ),
                'redeemed' => new \Zend_Db_Expr(
                    "SUM(CASE WHEN type = '" . LoyaltyPointsManager::TYPE_REDEEM . "' THEN -points_delta ELSE 0 END)"
                ),
                'expired' => new \Zend_Db_Expr(
                    "SUM(CASE WHEN type = '" . LoyaltyPointsManager::TYPE_EXPIRE . "' THEN -points_delta ELSE 0 END)"
                ),
                'net' => new \Zend_Db_Expr('SUM(points_delta)'),
            ])
            ->group('month');

        $connection->beginTransaction();
        try {
            $connection->delete($monthlyTable);
            $connection->query(
                $connection->insertFromSelect(
                    $monthly,
                    $monthlyTable,
                    ['month', 'earned', 'redeemed', 'expired', 'net']
                )
            );
            $months = (int) $connection->fetchOne(
                $connection->select()->from($monthlyTable, [new \Zend_Db_Expr('COUNT(*)')])
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $months;
    }
}
