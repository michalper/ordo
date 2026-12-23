<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\SenderHealth {
    /**
     * Stands in for PHP's own function, which would ask a real name server.
     *
     * @return array<int, array<string, mixed>>|false
     */
    function dns_get_record(string $hostname, int $type): array|false
    {
        return \Ordo\Automation\Test\Unit\Model\SenderHealth\TxtRecordReaderTest::answer($hostname, $type);
    }
}

namespace Ordo\Automation\Test\Unit\Model\SenderHealth {
    use Ordo\Automation\Model\SenderHealth\TxtRecordReader;
    use PHPUnit\Framework\TestCase;

    class TxtRecordReaderTest extends TestCase
    {
        /** @var array<int, array<string, mixed>>|false */
        private static array|false $answer = [];

        /** @var array<int, array{string, int}> */
        private static array $asked = [];

        /**
         * @return array<int, array<string, mixed>>|false
         */
        public static function answer(string $host, int $type): array|false
        {
            self::$asked[] = [$host, $type];
            if (self::$answer === false) {
                trigger_error('A temporary server error occurred.', E_USER_WARNING);
            }

            return self::$answer;
        }

        protected function setUp(): void
        {
            self::$asked = [];
        }

        public function testReturnsTheTextOfEveryRecord(): void
        {
            self::$answer = [['type' => 'TXT', 'txt' => 'v=spf1 -all'], ['type' => 'TXT'], ['txt' => 'other']];

            self::assertSame(['v=spf1 -all', 'other'], (new TxtRecordReader())->read('shop.example'));
            self::assertSame([['shop.example', DNS_TXT]], self::$asked);
        }

        public function testANameWithoutRecordsIsNotAFailure(): void
        {
            self::$answer = [];

            self::assertSame([], (new TxtRecordReader())->read('shop.example'));
        }

        public function testAFailedLookupGivesNullWithoutAWarningAndRestoresTheErrorHandler(): void
        {
            self::$answer = false;
            $warnings = [];
            set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = $message;
                return true;
            });
            try {
                self::assertNull((new TxtRecordReader())->read('shop.example'));
                trigger_error('after', E_USER_WARNING);
            } finally {
                restore_error_handler();
            }

            self::assertSame(['after'], $warnings);
        }
    }
}
