<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\SenderHealth;

use Ordo\Automation\Model\SenderHealth\SenderDomainChecker;
use Ordo\Automation\Model\SenderHealth\TxtRecordReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SenderDomainCheckerTest extends TestCase
{
    /** @var string[] */
    private array $asked = [];

    /**
     * @param array<string, string[]|null> $records
     */
    private function checker(array $records): SenderDomainChecker
    {
        $reader = $this->createStub(TxtRecordReader::class);
        $reader->method('read')->willReturnCallback(function (string $host) use ($records): ?array {
            $this->asked[] = $host;
            return array_key_exists($host, $records) ? $records[$host] : [];
        });

        return new SenderDomainChecker($reader);
    }

    /**
     * @return array<string, array{string[]|null, string}>
     */
    public static function spfRecords(): array
    {
        return [
            'present' => [['google-site-verification=x', 'v=spf1 include:mail.example ~all'], 'ok'],
            'upper case, nothing after it' => [['V=SPF1'], 'ok'],
            'none' => [['google-site-verification=x'], 'missing'],
            'other version' => [['v=spf10 -all'], 'missing'],
            'mentioned inside another record' => [['note v=spf1 -all'], 'missing'],
            'two' => [['v=spf1 -all', 'v=spf1 ~all'], 'duplicate'],
            'failed lookup' => [null, 'unknown'],
        ];
    }

    /**
     * @param string[]|null $records
     */
    #[DataProvider('spfRecords')]
    public function testChecksSpf(?array $records, string $expected): void
    {
        self::assertSame($expected, $this->checker(['shop.example' => $records])->checkSpf('shop.example'));
        self::assertSame(['shop.example'], $this->asked);
    }

    public function testFindsDmarcOfTheDomainItself(): void
    {
        $checker = $this->checker(['_dmarc.shop.example' => ['v=DMARC1; p=none']]);

        self::assertSame('ok', $checker->checkDmarc('shop.example'));
        self::assertSame(['_dmarc.shop.example'], $this->asked);
    }

    public function testASubdomainUsesTheRecordOfTheDomainAboveIt(): void
    {
        $checker = $this->checker(['_dmarc.shop.example' => ['v=dmarc1;p=reject']]);

        self::assertSame('ok', $checker->checkDmarc('news.mail.shop.example'));
        self::assertSame(
            ['_dmarc.news.mail.shop.example', '_dmarc.mail.shop.example', '_dmarc.shop.example'],
            $this->asked
        );
    }

    public function testMissingDmarcIsNotLookedUpOnTheTopLevelDomain(): void
    {
        self::assertSame('missing', $this->checker([])->checkDmarc('mail.shop.example'));
        self::assertSame(['_dmarc.mail.shop.example', '_dmarc.shop.example'], $this->asked);
    }

    public function testAFailedDmarcLookupStopsTheSearch(): void
    {
        $checker = $this->checker(['_dmarc.mail.shop.example' => null]);

        self::assertSame('unknown', $checker->checkDmarc('mail.shop.example'));
        self::assertSame(['_dmarc.mail.shop.example'], $this->asked);
    }

    public function testOtherDmarcTextIsNotARecord(): void
    {
        self::assertSame('missing', $this->checker([
            '_dmarc.shop.example' => ['v=DMARC10; p=none', 'x v=DMARC1; p=none'],
        ])->checkDmarc('shop.example'));
    }
}
