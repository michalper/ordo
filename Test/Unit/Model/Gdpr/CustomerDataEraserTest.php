<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Gdpr;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Ordo\Automation\Model\Gdpr\CustomerDataEraser;
use Ordo\Automation\Model\Gdpr\CustomerDataTableProvider;
use PHPUnit\Framework\TestCase;

class CustomerDataEraserTest extends TestCase
{
    public function testEraseDeletesFromEveryTableFilteredByCustomerId(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');
        $referralDeletes = [];
        $connection->expects(self::exactly(39))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$referralDeletes): int {
                if ($table === 'ordo_referral') {
                    $referralDeletes[] = $where;

                    return count($referralDeletes);
                }
                self::assertSame(
                    in_array($table, ['ordo_customer_consent', 'ordo_customer_consent_topic'], true)
                        ? ['customer_id = ?' => 42, 'consented = ?' => 1]
                        : ['customer_id = ?' => 42],
                    $where
                );

                return 1;
            }
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $result = (new CustomerDataEraser($resourceConnection, new CustomerDataTableProvider()))->erase(42);

        self::assertArrayHasKey('ordo_customer_consent', $result);
        self::assertArrayHasKey('ordo_customer_consent_topic', $result);
        self::assertArrayHasKey('ordo_customer_tag', $result);
        self::assertArrayHasKey('ordo_customer_score', $result);
        self::assertArrayHasKey('ordo_customer_demographic_score', $result);
        self::assertArrayHasKey('ordo_notification', $result);
        self::assertArrayHasKey('ordo_survey_prompt', $result);
        self::assertArrayHasKey('ordo_pending_popup', $result);
        self::assertArrayHasKey('ordo_message_log', $result);
        self::assertArrayHasKey('ordo_customer_rfm_score', $result);
        self::assertArrayHasKey('ordo_trigger_outcome_log', $result);
        self::assertArrayHasKey('ordo_campaign_outcome_log', $result);
        self::assertArrayHasKey('ordo_push_subscription', $result);
        self::assertArrayHasKey('ordo_reorder_cycle', $result);
        self::assertArrayHasKey('ordo_offer', $result);
        self::assertArrayHasKey('ordo_credit_limit_alert_log', $result);
        self::assertArrayHasKey('ordo_review_request_log', $result);
        self::assertArrayHasKey('ordo_referral_code', $result);
        self::assertArrayHasKey('ordo_wishlist_abandoned_reminder_log', $result);
        self::assertArrayHasKey('ordo_stalled_payment_reminder_log', $result);
        self::assertArrayHasKey('ordo_loyalty_points_ledger', $result);
        self::assertArrayHasKey('ordo_loyalty_points_expiring_reminder_log', $result);
        self::assertSame(1, $result['ordo_customer_tag']);
        self::assertSame([['referred_customer_id = ?' => 42], ['referrer_customer_id = ?' => 42]], $referralDeletes);
        self::assertSame(3, $result['ordo_referral'], 'rows of both sides are counted together');
    }

    public function testEraseRollsBackAndRethrowsWhenADeleteFails(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');
        $connection->method('delete')->willThrowException(new \RuntimeException('deadlock'));

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eraser = new CustomerDataEraser($resourceConnection, new CustomerDataTableProvider());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('deadlock');

        $eraser->erase(42);
    }
}
