<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\SendAbandonedCartFallbackReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\AbandonedCart\FallbackSmsText;
use Ordo\Automation\Model\Campaign\Action\SendSms;
use Ordo\Automation\Model\Campaign\Action\SendWhatsApp;
use Ordo\Automation\Model\Config\Source\AbandonedCartFallbackChannel;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendAbandonedCartFallbackRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    private function makeConfig(
        bool $enabled,
        int $delayHours = 24,
        string $channel = AbandonedCartFallbackChannel::SMS,
        int $whatsAppTemplateId = 0
    ): Config {
        $config = $this->createStub(Config::class);
        $config->method('isAbandonedCartFallbackEnabled')->willReturn($enabled);
        $config->method('getAbandonedCartFallbackDelayHours')->willReturn($delayHours);
        $config->method('getAbandonedCartFallbackChannel')->willReturn($channel);
        $config->method('getAbandonedCartFallbackWhatsAppTemplateId')->willReturn($whatsAppTemplateId);

        return $config;
    }

    public function testExecuteDoesNothingWhenDisabled(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: false),
            $this->makeResourceConnection($connection),
            $this->createStub(SendSms::class),
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOnlyReadsRemindersDueWithinTheLateWindow(): void
    {
        $conditions = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use (&$conditions, $select): Select {
                $conditions[$condition] = $value;

                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        (new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true, delayHours: 24),
            $this->makeResourceConnection($connection),
            $this->createStub(SendSms::class),
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        ))->execute();

        self::assertEqualsWithDelta(strtotime('-24 hours'), strtotime((string) $conditions['l.sent_at <= ?']), 5);
        self::assertEqualsWithDelta(strtotime('-72 hours'), strtotime((string) $conditions['l.sent_at >= ?']), 5);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsSmsFallbackForAnUnopenedReminderAndClaimsIt(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'log_entity_id' => 42,
                'customer_id' => 5,
                'quote_id' => 31,
                'store_id' => 2,
                'subtotal' => 150.0,
                'quote_currency_code' => 'PLN',
            ],
        ]);
        $connection->expects(self::once())->method('update')->with(
            'ordo_abandoned_cart_reminder_log',
            self::callback(static fn (array $data): bool => array_key_exists('fallback_sent_at', $data)),
            self::stringContains('fallback_sent_at IS NULL')
        )->willReturn(1);

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::once())->method('execute')->with(
            ['customer_id' => 5],
            ['message' => '31 2 150 PLN']
        );

        $sendWhatsApp = $this->createMock(SendWhatsApp::class);
        $sendWhatsApp->expects(self::never())->method('execute');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('attempted 1 cross-channel abandoned-cart fallback(s) via sms')
        );

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true, channel: AbandonedCartFallbackChannel::SMS),
            $this->makeResourceConnection($connection),
            $sendSms,
            $sendWhatsApp,
            $this->makeCronRunLogger($logger),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsWhatsAppFallbackWhenChannelIsWhatsAppAndTemplateConfigured(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'log_entity_id' => 42,
                'customer_id' => 5,
                'quote_id' => 31,
                'store_id' => 2,
                'subtotal' => 150.0,
                'quote_currency_code' => 'PLN',
            ],
        ]);
        $connection->method('update')->willReturn(1);

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::never())->method('execute');

        $sendWhatsApp = $this->createMock(SendWhatsApp::class);
        $sendWhatsApp->expects(self::once())->method('execute')->with(
            ['customer_id' => 5],
            ['template_id' => '9']
        );

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(
                enabled: true,
                channel: AbandonedCartFallbackChannel::WHATSAPP,
                whatsAppTemplateId: 9
            ),
            $this->makeResourceConnection($connection),
            $sendSms,
            $sendWhatsApp,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhatsAppFallbackWhenNoTemplateIsConfigured(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'log_entity_id' => 42,
                'customer_id' => 5,
                'quote_id' => 31,
                'store_id' => 2,
                'subtotal' => 150.0,
                'quote_currency_code' => 'PLN',
            ],
        ]);
        $connection->method('update')->willReturn(1);

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::never())->method('execute');

        $sendWhatsApp = $this->createMock(SendWhatsApp::class);
        $sendWhatsApp->expects(self::never())->method('execute');

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(
                enabled: true,
                channel: AbandonedCartFallbackChannel::WHATSAPP,
                whatsAppTemplateId: 0
            ),
            $this->makeResourceConnection($connection),
            $sendSms,
            $sendWhatsApp,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    /**
     * Regression: the claim UPDATE is conditional (... AND fallback_sent_at IS NULL) - a
     * concurrent overlapping run that already claimed this reminder reports 0 affected rows
     * here, and this run must not send a second fallback for it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotSendWhenAnotherProcessAlreadyClaimedTheFallback(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'log_entity_id' => 42,
                'customer_id' => 5,
                'quote_id' => 31,
                'store_id' => 2,
                'subtotal' => 150.0,
                'quote_currency_code' => 'PLN',
            ],
        ]);
        $connection->method('update')->willReturn(0);

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::never())->method('execute');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('attempted 0 cross-channel abandoned-cart fallback(s)')
        );

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $sendSms,
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($logger),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    /**
     * Regression: previously nothing caught an exception from sendFallback() at all - a
     * transient error (consent lookup, quiet-hours/frequency-cap gate, phone number resolution)
     * would leave the row permanently claimed ("fallback sent") despite nothing having been sent,
     * with no future retry and no record in the cron run log.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteUnclaimsAndLogsFailureWhenSendingThrows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'log_entity_id' => 42,
                'customer_id' => 5,
                'quote_id' => 31,
                'store_id' => 2,
                'subtotal' => 150.0,
                'quote_currency_code' => 'PLN',
            ],
        ]);

        $updateCalls = [];
        $connection->method('update')->willReturnCallback(
            function (string $table, array $data, $where) use (&$updateCalls): int {
                $updateCalls[] = $data;
                return 1;
            }
        );

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->method('execute')->willThrowException(new \RuntimeException('provider down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('provider down'));
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('attempted 0 cross-channel abandoned-cart fallback(s)')
        );

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $sendSms,
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($logger),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();

        self::assertCount(2, $updateCalls, 'expected one update for the claim and one for the unclaim');
        self::assertNotNull($updateCalls[0]['fallback_sent_at']);
        self::assertNull($updateCalls[1]['fallback_sent_at']);
    }

    public function testDueRowsAreLimitedToCartsThatAreStillActive(): void
    {
        $whereConditions = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition) use (&$whereConditions, $select): Select {
                $whereConditions[] = $condition;
                return $select;
            }
        );

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $this->createStub(SendSms::class),
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();

        self::assertContains('q.is_active = 1', $whereConditions);
    }

    public function testExecuteLogsZeroAttemptsWhenNothingIsDue(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);
        $connection->expects(self::never())->method('update');

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::never())->method('execute');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('attempted 0 cross-channel abandoned-cart fallback(s)')
        );

        $cron = new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $sendSms,
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($logger),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->smsText()
        );

        $cron->execute();
    }

    /**
     * Time runs out after the first fallback: the second reminder is neither claimed nor sent,
     * so it is due again on the next run.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsWhenTheRunIsOutOfTime(): void
    {
        $row = ['quote_id' => 31, 'store_id' => 2, 'subtotal' => 150.0, 'quote_currency_code' => 'PLN'];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['log_entity_id' => 42, 'customer_id' => 5] + $row,
            ['log_entity_id' => 43, 'customer_id' => 6] + $row,
            ['log_entity_id' => 44, 'customer_id' => 7] + $row,
        ]);
        $connection->expects(self::once())->method('update')->willReturn(1);

        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::once())->method('execute')->with(['customer_id' => 5]);

        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        $budget->expects(self::exactly(2))->method('isPast')->with(1000)->willReturnOnConsecutiveCalls(false, true);

        (new SendAbandonedCartFallbackReminders(
            $this->makeConfig(enabled: true, channel: AbandonedCartFallbackChannel::SMS),
            $this->makeResourceConnection($connection),
            $sendSms,
            $this->createStub(SendWhatsApp::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $budget,
            $this->makeStoreSettingGroups(),
            $this->smsText()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEachStoreViewFollowsItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isAbandonedCartFallbackEnabled')->willReturnCallback(static fn (?int $id): bool => $id !== 1);
        $config->method('getAbandonedCartFallbackDelayHours')->willReturn(24);
        $config->method('getAbandonedCartFallbackChannel')->willReturnCallback(
            static fn (?int $id): string => $id === 3
                ? AbandonedCartFallbackChannel::WHATSAPP
                : AbandonedCartFallbackChannel::SMS
        );
        $config->method('getAbandonedCartFallbackWhatsAppTemplateId')->willReturnCallback(
            static fn (?int $id): int => $id === 3 ? 7 : 0
        );

        $stores = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use (&$stores, $select): Select {
                if ($condition === 'q.store_id IN (?)') {
                    $stores[] = $value;
                }

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('update')->willReturn(1);
        $row = ['quote_id' => 31, 'store_id' => 2, 'subtotal' => 150.0, 'quote_currency_code' => 'PLN'];
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['log_entity_id' => 1, 'customer_id' => 5] + $row],
            [['log_entity_id' => 2, 'customer_id' => 6] + $row]
        );
        $sendSms = $this->createMock(SendSms::class);
        $sendSms->expects(self::once())->method('execute')->with(['customer_id' => 5]);
        $sendWhatsApp = $this->createMock(SendWhatsApp::class);
        $sendWhatsApp->expects(self::once())->method('execute')->with(['customer_id' => 6], ['template_id' => '7']);

        (new SendAbandonedCartFallbackReminders(
            $config,
            $this->makeResourceConnection($connection),
            $sendSms,
            $sendWhatsApp,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(1, 2, 3),
            $this->smsText()
        ))->execute();

        self::assertSame([[2], [3]], $stores);
    }

    private function smsText(): FallbackSmsText
    {
        $smsText = $this->createStub(FallbackSmsText::class);
        $smsText->method('build')->willReturnCallback(
            static fn (int $quoteId, int $storeId, float $subtotal, string $currency): string
                => "$quoteId $storeId $subtotal $currency"
        );

        return $smsText;
    }
}
