<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Cron\AbstractRetryFailedCron;
use Ordo\Automation\Cron\RetryFailedMessageSends;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\MessageSendRetry;
use Ordo\Automation\Model\ResourceModel\MessageSendRetry as MessageSendRetryResource;
use Ordo\Automation\Model\ResourceModel\MessageSendRetry\Collection as MessageSendRetryCollection;
use Ordo\Automation\Model\ResourceModel\MessageSendRetry\CollectionFactory as MessageSendRetryCollectionFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Paging, time budget and the per-channel consecutive-failure stop of the retry crons, through
 * RetryFailedMessageSends (the one whose rows go to several providers).
 */
class RetryFailedRunLimitTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /** @var list<array{int, int}> addDueFilter() afterId/pageSize per page read */
    private array $pageReads = [];

    /** @var list<int> entity ids whose send was attempted */
    private array $attempted = [];

    /** @var list<string> */
    private array $summaries = [];

    /**
     * @param list<list<array{int|null, string}>> $pages each page: [entity id, action type] rows
     * @param list<int> $timestamps what the clock returns on each read (the last value repeats)
     */
    private function runCron(array $pages, array $timestamps = [0], int $smsSucceedsAtId = 0): void
    {
        $collectionFactory = $this->createStub(MessageSendRetryCollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(function () use (&$pages): MessageSendRetryCollection {
            $rows = [];
            foreach (array_shift($pages) ?? [] as [$id, $type]) {
                $retry = $this->createStub(MessageSendRetry::class);
                $retry->method('getEntityId')->willReturn($id);
                $retry->method('getAttempts')->willReturn(0);
                $retry->method('getActionType')->willReturn($type);
                $retry->method('getContext')->willReturn(['retry_id' => $id]);
                $retry->method('getParams')->willReturn([]);
                $rows[] = $retry;
            }
            $collection = $this->createStub(MessageSendRetryCollection::class);
            $collection->method('addDueFilter')->willReturnCallback(
                function (string $now, int $maxAttempts, int $afterId, int $pageSize) use (&$collection) {
                    $this->pageReads[] = [$afterId, $pageSize];
                    return $collection;
                }
            );
            $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));

            return $collection;
        });

        $resource = $this->createStub(MessageSendRetryResource::class);
        $resource->method('claim')->willReturn(true);

        $email = $this->createStub(ActionInterface::class);
        $email->method('execute')->willReturnCallback(function (array $context): void {
            $this->attempted[] = $context['retry_id'];
        });
        $sms = $this->createStub(ActionInterface::class);
        $sms->method('execute')->willReturnCallback(function (array $context) use ($smsSucceedsAtId): void {
            $this->attempted[] = $context['retry_id'];
            if ($context['retry_id'] !== $smsSucceedsAtId) {
                throw new \RuntimeException('SMS provider down');
            }
        });
        $actionPool = $this->createStub(ActionPool::class);
        $actionPool->method('get')->willReturnCallback(
            static fn (string $type): ActionInterface => $type === 'send_sms' ? $sms : $email
        );

        $queue = $this->createStub(MessageSendRetryQueue::class);
        $queue->method('nextRetryAt')->willReturn('2026-01-01 00:05:00');

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message): void {
            $this->summaries[] = $message;
        });

        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(static function () use (&$timestamps): int {
            return count($timestamps) > 1 ? (int) array_shift($timestamps) : (int) $timestamps[0];
        });

        (new RetryFailedMessageSends(
            $collectionFactory,
            $resource,
            $actionPool,
            $queue,
            $this->makeCronRunLogger($logger),
            new RunTimeBudget($clock)
        ))->execute();
    }

    public function testReadsFurtherPagesAfterTheLastIdUntilAShortPage(): void
    {
        self::assertSame(200, AbstractRetryFailedCron::PAGE_SIZE);

        $firstPage = array_map(static fn (int $id): array => [$id, 'send_email'], range(1, 200));
        $this->runCron([$firstPage, [[205, 'send_email']]]);

        self::assertSame([[0, 200], [200, 200]], $this->pageReads);
        self::assertSame([...range(1, 200), 205], $this->attempted);
        self::assertSame(
            ['Ordo_Automation: retried 201 message send(s), 0 exhausted their retry budget.'],
            $this->summaries
        );
    }

    public function testARowWithoutANumericIdEndsThePaging(): void
    {
        $firstPage = array_map(static fn (int $id): array => [$id, 'send_email'], range(1, 199));
        $firstPage[] = [null, 'send_email'];
        $this->runCron([$firstPage, [[300, 'send_email']]]);

        self::assertSame([[0, 200], [PHP_INT_MAX, 200]], $this->pageReads);
    }

    public function testStopsRetryingAChannelAfterTenFailuresInARowButKeepsOtherChannels(): void
    {
        self::assertSame(10, AbstractRetryFailedCron::MAX_CONSECUTIVE_CHANNEL_FAILURES);

        $rows = [];
        for ($id = 1; $id <= 12; $id++) {
            $rows[] = [$id, 'send_sms'];
        }
        $rows[] = [13, 'send_email'];
        $this->runCron([$rows]);

        self::assertSame([...range(1, 10), 13], $this->attempted);
        self::assertSame([
            'Ordo_Automation: retried 1 message send(s), 0 exhausted their retry budget; skipped 2 after 10 '
            . 'failures in a row from the same channel, left for the next run.',
        ], $this->summaries);
    }

    public function testASuccessResetsTheChannelsFailureStreak(): void
    {
        $rows = [];
        for ($id = 1; $id <= 19; $id++) {
            $rows[] = [$id, 'send_sms'];
        }
        $this->runCron([$rows], [0], 10);

        self::assertSame(range(1, 19), $this->attempted);
        self::assertSame(
            ['Ordo_Automation: retried 1 message send(s), 0 exhausted their retry budget.'],
            $this->summaries
        );
    }

    public function testStopsOnceTheTimeBudgetIsUsedUp(): void
    {
        self::assertSame(240, AbstractRetryFailedCron::TIME_BUDGET_SECONDS);

        // deadline = 1000 + 240: row 1 is checked before it, row 2 exactly at it.
        $this->runCron([[[1, 'send_email'], [2, 'send_email'], [3, 'send_email']]], [1000, 1239, 1240]);

        self::assertSame([1], $this->attempted);
        self::assertSame([
            'Ordo_Automation: retried 1 message send(s), 0 exhausted their retry budget; stopped at the time '
            . 'budget, the rest follow on the next run.',
        ], $this->summaries);
    }
}
