<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\Data\CustomerInterface;
use Ordo\Automation\Cron\AbstractBatchClaimedReminderCron;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\TestCase;

/**
 * The shared batching and time budget of the reorder / offer expiry reminder crons, through a
 * minimal subclass: due rows are loaded 500 at a time, the budget is checked before every row,
 * and a row that is skipped never stops the rest of its batch.
 */
class AbstractBatchClaimedReminderCronTest extends TestCase
{
    /** @var list<int> */
    private array $sentTo = [];

    /** @var list<string> */
    private array $summaries = [];

    public function testLoadsCustomersFiveHundredRowsAtATime(): void
    {
        $batches = [];
        $mapBuilder = $this->createMock(CustomerMapBuilder::class);
        $mapBuilder->expects(self::exactly(3))->method('build')->willReturnCallback(
            function (array $customerIds) use (&$batches): array {
                $batches[] = $customerIds;

                return $this->customers($customerIds);
            }
        );

        $this->cron(range(1, 1001), $mapBuilder, $this->budget())->execute();

        self::assertSame([range(1, 500), range(501, 1000), [1001]], $batches);
        self::assertCount(1001, $this->sentTo);
        self::assertSame(['sent 1001 test reminders'], $this->summaries);
    }

    public function testStopsWhenOutOfTimeAndDoesNotTouchLaterBatches(): void
    {
        $answers = array_fill(0, 500, false);
        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        // 500 rows within the budget, then one check that ends the whole run - not one more
        // check per remaining batch.
        $budget->expects(self::exactly(501))->method('isPast')->with(1000)->willReturnCallback(
            static function () use (&$answers): bool {
                return array_shift($answers) ?? true;
            }
        );
        $mapBuilder = $this->createMock(CustomerMapBuilder::class);
        $mapBuilder->expects(self::once())->method('build')->with(range(1, 500))
            ->willReturnCallback(fn (array $ids): array => $this->customers($ids));

        $this->cron(range(1, 1200), $mapBuilder, $budget)->execute();

        self::assertSame(range(1, 500), $this->sentTo);
        self::assertSame(['sent 500 test reminders, continuing next run'], $this->summaries);
    }

    public function testASkippedRowDoesNotStopTheRestOfTheBatch(): void
    {
        // Row/customer 1: already sent, 2: no customer record, 3: opted out, 4: no consent answer
        // (allowed), 5: lost the claim to an overlapping run, 6: send failed, 7: plain send.
        $mapBuilder = $this->createStub(CustomerMapBuilder::class);
        $mapBuilder->method('build')->willReturnCallback(
            fn (array $ids): array => $this->customers(array_values(array_diff($ids, [2])))
        );
        $consent = [1 => true, 3 => false, 5 => true, 6 => true, 7 => true];

        $this->cron(range(1, 7), $mapBuilder, $this->budget(), $consent, alreadySent: [1], lostClaim: [5], failing: [6])
            ->execute();

        self::assertSame([4, 7], $this->sentTo);
        self::assertSame(['sent 2 test reminders'], $this->summaries);
    }

    private function budget(): RunTimeBudget
    {
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('deadline')->willReturn(1000);
        $budget->method('isPast')->willReturn(false);

        return $budget;
    }

    /**
     * @param int[] $ids
     * @return array<int, CustomerInterface>
     */
    private function customers(array $ids): array
    {
        $map = [];
        foreach ($ids as $id) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getEmail')->willReturn('c' . $id . '@example.com');
            $customer->method('getFirstname')->willReturn('Jan');
            $map[$id] = $customer;
        }

        return $map;
    }

    /**
     * Row id and customer id are the same number here, to keep the expectations readable.
     *
     * @param int[] $rowIds
     * @param array<int, bool>|null $consent
     * @param int[] $alreadySent
     * @param int[] $lostClaim
     * @param int[] $failing
     */
    private function cron(
        array $rowIds,
        CustomerMapBuilder $mapBuilder,
        RunTimeBudget $budget,
        ?array $consent = null,
        array $alreadySent = [],
        array $lostClaim = [],
        array $failing = []
    ): AbstractBatchClaimedReminderCron {
        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasTopicConsentForCustomers')->willReturnCallback(
            static fn (array $ids): array => $consent ?? array_fill_keys($ids, true)
        );

        $logStore = $this->createStub(ReminderLogStore::class);
        $logStore->method('fetchExistingIds')->willReturnCallback(
            static fn (string $table, string $column, array $ids): array => array_fill_keys(
                array_values(array_intersect($ids, $alreadySent)),
                true
            )
        );
        $logStore->method('claimAndRun')->willReturnCallback(
            static function (string $table, array $match, array $insert, callable $action) use ($lostClaim): bool {
                if (in_array($insert['row_id'], $lostClaim, true)) {
                    return false;
                }
                $action();

                return true;
            }
        );

        $emailSender = $this->createStub(ReminderEmailSender::class);
        $emailSender->method('send')->willReturnCallback(
            static function (string $template, array $vars, string $to) use ($failing): void {
                if (in_array((int) substr($to, 1), $failing, true)) {
                    throw new \RuntimeException('smtp down');
                }
            }
        );

        $outcomeLogger = $this->createStub(TriggerOutcomeLogger::class);
        $outcomeLogger->method('logSent')->willReturnCallback(
            function (string $trigger, int $customerId): void {
                $this->sentTo[] = $customerId;
            }
        );

        $cronRunLogger = $this->createStub(CronRunLogger::class);
        $cronRunLogger->method('logSummary')->willReturnCallback(
            function (string $summary): void {
                $this->summaries[] = $summary;
            }
        );

        $config = $this->createStub(Config::class);
        $dueRows = array_map(
            static fn (int $id): array => ['id' => $id, 'customerId' => $id, 'row' => new \stdClass()],
            $rowIds
        );

        return new class (
            $config,
            $mapBuilder,
            $emailSender,
            $logStore,
            $this->createStub(SalesRepEmailContext::class),
            $consentManager,
            $outcomeLogger,
            $cronRunLogger,
            $this->createStub(CustomerStoreResolver::class),
            $budget,
            $dueRows
        ) extends AbstractBatchClaimedReminderCron {
            /**
             * @param list<array{id: int, customerId: int, row: object}> $dueRows
             */
            public function __construct(
                Config $config,
                CustomerMapBuilder $customerMapBuilder,
                ReminderEmailSender $emailSender,
                ReminderLogStore $reminderLogStore,
                SalesRepEmailContext $salesRepEmailContext,
                ConsentManager $consentManager,
                TriggerOutcomeLogger $triggerOutcomeLogger,
                CronRunLogger $cronRunLogger,
                CustomerStoreResolver $customerStoreResolver,
                RunTimeBudget $runTimeBudget,
                private readonly array $dueRows
            ) {
                parent::__construct(
                    $config,
                    $customerMapBuilder,
                    $emailSender,
                    $reminderLogStore,
                    $salesRepEmailContext,
                    $consentManager,
                    $triggerOutcomeLogger,
                    $cronRunLogger,
                    $customerStoreResolver,
                    $runTimeBudget
                );
            }

            protected function isEnabled(): bool
            {
                return true;
            }

            protected function reminderLogTable(): string
            {
                return 'test_log';
            }

            protected function emailTemplatePath(): string
            {
                return 'test_template';
            }

            protected function consentTopic(): ConsentTopic
            {
                return ConsentTopic::AccountUpdates;
            }

            protected function triggerOutcomeCode(): string
            {
                return 'test';
            }

            protected function reminderLabel(): string
            {
                return 'test reminder';
            }

            protected function rowNoun(): string
            {
                return 'row';
            }

            protected function logIdColumn(): string
            {
                return 'row_id';
            }

            protected function logStaticConditions(): array
            {
                return [];
            }

            protected function fetchDueRows(): array
            {
                return $this->dueRows;
            }

            protected function reminderLogMatchConditions(int $rowId): array
            {
                return ['row_id = ?' => $rowId];
            }

            protected function buildReminderLogRow(int $rowId): array
            {
                return ['row_id' => $rowId];
            }

            protected function buildTemplateVars(object $row, CustomerInterface $customer): array
            {
                return [];
            }
        };
    }
}
