<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\CustomerEmailLookup;
use PHPUnit\Framework\TestCase;

class CustomerEmailLookupTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $queries = [];

    /**
     * @param array<int, array<int, string|null>> $resultsPerQuery
     */
    private function makeLookup(array $resultsPerQuery): CustomerEmailLookup
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function (): Select {
            $index = count($this->queries);
            $this->queries[$index] = [];
            $select = $this->createStub(Select::class);
            $select->method('from')->willReturnCallback(
                function (string $table, array $columns) use ($select, $index): Select {
                    $this->queries[$index]['from'] = [$table, $columns];
                    return $select;
                }
            );
            $select->method('where')->willReturnCallback(
                function (string $condition, array $value) use ($select, $index): Select {
                    $this->queries[$index]['where'] = [$condition, $value];
                    return $select;
                }
            );
            $select->method('order')->willReturnCallback(
                function (string $order) use ($select, $index): Select {
                    $this->queries[$index]['order'] = $order;
                    return $select;
                }
            );

            return $select;
        });
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls(...$resultsPerQuery);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn (string $table): string => 'prefix_' . $table
        );

        return new CustomerEmailLookup($resourceConnection);
    }

    public function testReadsOnlyIdAndEmailFromCustomerEntityForDistinctSortedIds(): void
    {
        $lookup = $this->makeLookup([[3 => 'a@example.com', 9 => 'B@Example.com']]);

        $emails = $lookup->getEmails([9, 3, 5, 3]);

        self::assertSame([3 => 'a@example.com', 9 => 'B@Example.com'], $emails);
        self::assertCount(1, $this->queries);
        self::assertSame(['prefix_customer_entity', ['entity_id', 'email']], $this->queries[0]['from']);
        self::assertSame(['entity_id IN (?)', [3, 5, 9]], $this->queries[0]['where']);
        self::assertSame('entity_id ASC', $this->queries[0]['order']);
    }

    public function testSplitsIdsIntoChunksOfAThousand(): void
    {
        $lookup = $this->makeLookup([[1 => 'first@example.com'], [1001 => 'last@example.com']]);

        $emails = $lookup->getEmails(range(1001, 1, -1));

        self::assertSame(1000, CustomerEmailLookup::CHUNK_SIZE);
        self::assertCount(2, $this->queries);
        self::assertSame(range(1, 1000), $this->queries[0]['where'][1]);
        self::assertSame([1001], $this->queries[1]['where'][1]);
        self::assertSame([1 => 'first@example.com', 1001 => 'last@example.com'], $emails);
    }

    public function testNullEmailComesBackAsEmptyString(): void
    {
        $lookup = $this->makeLookup([[4 => null]]);

        self::assertSame([4 => ''], $lookup->getEmails([4]));
    }

    public function testNoIdsRunsNoQuery(): void
    {
        $lookup = $this->makeLookup([]);

        self::assertSame([], $lookup->getEmails([]));
        self::assertSame([], $this->queries);
    }
}
