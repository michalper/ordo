<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\SenderHealth;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\SenderHealth\SenderDomainChecker;
use Ordo\Automation\Model\SenderHealth\SenderHealthReport;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SenderHealthReportTest extends TestCase
{
    private FlagManager&MockObject $flagManager;

    /** @var array<int, array<int, mixed>> */
    private array $conditions = [];

    /** @var string[] */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->flagManager = $this->createMock(FlagManager::class);
    }

    /**
     * @param array<int, string|null> $emails sender address by store id; store 9 is inactive
     * @param array<string, string> $statusCounts
     */
    private function report(array $emails, array $statusCounts): SenderHealthReport
    {
        $stores = [];
        foreach (array_keys($emails) as $storeId) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getIsActive')->willReturn($storeId !== 9);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap(array_map(
            static fn (int $storeId, ?string $email): array
                => ['trans_email/ident_general/email', 'store', $storeId, $email],
            array_keys($emails),
            $emails
        ));

        $checker = $this->createStub(SenderDomainChecker::class);
        $checker->method('checkSpf')->willReturnCallback(function (string $domain): string {
            $this->checked[] = $domain;
            return 'ok';
        });
        $checker->method('checkDmarc')->willReturn('missing');

        $select = $this->createMock(Select::class);
        $select->expects(self::atMost(1))->method('from')
            ->with('pre_ordo_message_log', ['status', 'COUNT(*)'])->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $condition, mixed $value) use ($select): Select {
            $this->conditions[] = [$condition, $value];
            return $select;
        });
        $select->expects(self::atMost(1))->method('group')->with('status')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn($statusCounts);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pre_' . $name);

        return new SenderHealthReport($storeManager, $scopeConfig, $checker, $resource, $this->flagManager);
    }

    public function testChecksEachSenderDomainOnceAndStoresTheResult(): void
    {
        $this->flagManager->expects(self::once())->method('saveFlag')->with(
            'ordo_automation_sender_health',
            self::identicalTo([
                'domains' => [
                    'shop.example' => ['spf' => 'ok', 'dmarc' => 'missing'],
                    'other.example' => ['spf' => 'ok', 'dmarc' => 'missing'],
                ],
                'emails' => ['reported' => 107, 'returned' => 5],
            ])
        );

        $report = $this->report([
            1 => 'owner@Shop.example ',
            2 => 'hello@shop.example',
            3 => 'a@other.example',
            4 => null,
            5 => 'not-an-address',
            9 => 'x@inactive.example',
        ], ['delivered' => '100', 'undelivered' => '5', 'opted_out' => '2']);

        self::assertSame(2, $report->refresh());
        self::assertSame(['shop.example', 'other.example'], $this->checked);
    }

    public function testSkipsAnInactiveStoreAndGoesOn(): void
    {
        self::assertSame(1, $this->report([9 => 'x@inactive.example', 1 => 'a@shop.example'], [])->refresh());
        self::assertSame(['shop.example'], $this->checked);
    }

    public function testCountsOnlyEmailsReportedByTheProviderInTheLast30Days(): void
    {
        $this->flagManager->expects(self::once())->method('saveFlag')->with(
            'ordo_automation_sender_health',
            self::identicalTo(['domains' => [], 'emails' => ['reported' => 0, 'returned' => 0]])
        );
        $from = time() - 30 * 86400;

        self::assertSame(0, $this->report([], [])->refresh());

        self::assertSame('sent_at >= ?', $this->conditions[0][0]);
        self::assertIsString($this->conditions[0][1]);
        self::assertEqualsWithDelta($from, (int) strtotime($this->conditions[0][1] . ' UTC'), 5);
        self::assertSame(
            [['channel = ?', 'email'], ['status IN (?)', ['delivered', 'undelivered', 'opted_out']]],
            array_slice($this->conditions, 1)
        );
    }

    public function testReadsTheStoredReport(): void
    {
        $stored = ['domains' => [], 'emails' => ['reported' => 1, 'returned' => 0]];
        $this->flagManager->expects(self::once())->method('getFlagData')
            ->with('ordo_automation_sender_health')->willReturn($stored);

        self::assertSame($stored, $this->report([], [])->get());
    }
}
