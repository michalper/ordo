<?php

declare(strict_types=1);

namespace Ordo\Automation\Test\Mftf\Helper;

use Magento\FunctionalTestingFramework\Helper\Helper;

/**
 * Seeds an ordo_loyalty_points_ledger row for a storefront "My Points" test. Points are earned
 * from real orders or bonuses in production; neither has an MFTF-reachable shortcut that doesn't
 * also need a full checkout, so the test inserts the ledger row directly, the same reasoning
 * OfferTestHelper gives for its own table.
 */
class LoyaltyPointsTestHelper extends Helper
{
    use DbConnectionTrait;

    public function insertEarnedPoints(int $customerId, int $points, string $createdAt): void
    {
        $statement = $this->resolveDbConnection()->prepare(
            'INSERT INTO ordo_loyalty_points_ledger (customer_id, type, points_delta, created_at) '
            . 'VALUES (:customer_id, \'earn\', :points, :created_at)'
        );
        $statement->execute(['customer_id' => $customerId, 'points' => $points, 'created_at' => $createdAt]);
    }
}
