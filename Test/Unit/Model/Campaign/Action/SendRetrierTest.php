<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use PHPUnit\Framework\TestCase;

class SendRetrierTest extends TestCase
{
    public function testAttemptReturnsTheSendResultWhenTheFirstCallSucceeds(): void
    {
        $retrier = new SendRetrier(1);
        $calls = 0;

        $result = $retrier->attempt(function () use (&$calls) {
            $calls++;
            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(1, $calls);
    }

    public function testAttemptRetriesATransientFailureAndSucceedsOnASubsequentAttempt(): void
    {
        $retrier = new SendRetrier(1);
        $calls = 0;

        $result = $retrier->attempt(function () use (&$calls) {
            $calls++;
            if ($calls < 3) {
                throw new \RuntimeException('transient');
            }
            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(3, $calls);
    }

    public function testAttemptThrowsTheLastExceptionOnceMaxAttemptsAreExhausted(): void
    {
        $retrier = new SendRetrier(1);
        $calls = 0;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('attempt 3');

        try {
            $retrier->attempt(function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('attempt ' . $calls);
            });
        } finally {
            self::assertSame(3, $calls);
        }
    }

    /**
     * Regression test for exactly the reasoning in SendRetrier's own docblock: an exception that
     * means "this destination is permanently invalid" (opt-out, dead subscription, malformed
     * number) must fail fast on the first attempt, not burn through every retry on an outcome
     * that can never change.
     */
    public function testAttemptFailsFastWhenShouldRetryReturnsFalse(): void
    {
        $retrier = new SendRetrier(1);
        $calls = 0;

        $this->expectException(\DomainException::class);

        try {
            $retrier->attempt(
                function () use (&$calls) {
                    $calls++;
                    throw new \DomainException('permanently invalid');
                },
                fn (\Throwable $e): bool => !$e instanceof \DomainException
            );
        } finally {
            self::assertSame(1, $calls);
        }
    }

    public function testAttemptStillRetriesAnExceptionShouldRetryAllows(): void
    {
        $retrier = new SendRetrier(1);
        $calls = 0;

        $result = $retrier->attempt(
            function () use (&$calls) {
                $calls++;
                if ($calls < 2) {
                    throw new \RuntimeException('transient');
                }
                return 'ok';
            },
            fn (\Throwable $e): bool => !$e instanceof \DomainException
        );

        self::assertSame('ok', $result);
        self::assertSame(2, $calls);
    }

    /**
     * Provider down: the first 10 sends get all three attempts, every later one a single attempt,
     * until a send works again. Another channel is not affected.
     */
    public function testAChannelThatKeepsFailingGetsOneAttemptUntilASendWorks(): void
    {
        $retrier = new SendRetrier(1);
        $limit = SendRetrier::MAX_CONSECUTIVE_FAILURES;

        self::assertSame(array_fill(0, $limit, 3), $this->failingAttempts($retrier, 'email', $limit));
        self::assertSame([1, 1], $this->failingAttempts($retrier, 'email', 2));
        self::assertSame([3], $this->failingAttempts($retrier, 'sms', 1));

        self::assertSame('ok', $retrier->attempt(static fn (): string => 'ok', channel: 'email'));
        self::assertSame([3], $this->failingAttempts($retrier, 'email', 1));
    }

    /**
     * An opted-out number is an answer from a working provider, not an outage.
     */
    public function testPermanentFailuresDoNotCountAsAnOutage(): void
    {
        $retrier = new SendRetrier(1);
        for ($i = 0; $i < SendRetrier::MAX_CONSECUTIVE_FAILURES; $i++) {
            try {
                $retrier->attempt(static fn () => throw new \DomainException('gone'), static fn (): bool => false, 'sms');
            } catch (\DomainException) {
                continue;
            }
        }

        self::assertSame([3], $this->failingAttempts($retrier, 'sms', 1));
    }

    public function testSendsWithoutAChannelAreNeverLimited(): void
    {
        $sends = SendRetrier::MAX_CONSECUTIVE_FAILURES + 1;

        self::assertSame(array_fill(0, $sends, 3), $this->failingAttempts(new SendRetrier(1), '', $sends));
    }

    /**
     * @return int[] attempts made by each of $sends failing sends
     */
    private function failingAttempts(SendRetrier $retrier, string $channel, int $sends): array
    {
        $attempts = [];
        for ($i = 0; $i < $sends; $i++) {
            $calls = 0;
            try {
                $retrier->attempt(function () use (&$calls): never {
                    $calls++;
                    throw new \RuntimeException('down');
                }, channel: $channel);
            } catch (\RuntimeException) {
                $attempts[] = $calls;
            }
        }

        return $attempts;
    }
}
