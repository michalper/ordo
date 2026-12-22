<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\MassAction;

use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProviderInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Magento\Framework\View\Element\UiComponentInterface;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SelectedGridRowsDeleterTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $deletes = [];

    private Filter&MockObject $filter;
    private UiComponentInterface $component;

    public function testChunkSize(): void
    {
        self::assertSame(1000, SelectedGridRowsDeleter::CHUNK_SIZE);
    }

    public function testSelectAllAppliesTheGridFiltersAndDeletesTheIdsInChunks(): void
    {
        $ids = array_map('strval', range(1, 2500));
        $ids[] = '7'; // a duplicate from a join is deleted once
        $deleter = $this->makeDeleter(['excluded' => 'false'], $this->makeSearchResult($ids));
        $this->filter->expects(self::once())->method('applySelectionOnTargetProvider');
        $this->filter->expects(self::once())->method('prepareComponent')->with($this->component);

        self::assertSame(2500, $deleter->delete($this->makeResource()));

        self::assertCount(3, $this->deletes);
        self::assertSame('pfx_ordo_thing', $this->deletes[0][0]);
        self::assertSame(range(1, 1000), $this->deletes[0][1]['row_id IN (?)'] ?? null);
        self::assertSame(range(1001, 2000), $this->deletes[1][1]['row_id IN (?)'] ?? null);
        self::assertSame(range(2001, 2500), $this->deletes[2][1]['row_id IN (?)'] ?? null);
    }

    public function testSelectedRowsAreFilteredByTheDataProviderWithoutPreparingTheGridAgain(): void
    {
        $deleter = $this->makeDeleter(['selected' => ['4', '9']], $this->makeSearchResult(['4', '9']));
        $this->filter->expects(self::once())->method('applySelectionOnTargetProvider');
        $this->filter->expects(self::never())->method('prepareComponent');

        self::assertSame(2, $deleter->delete($this->makeResource()));
        self::assertSame([['pfx_ordo_thing', ['row_id IN (?)' => [4, 9]]]], $this->deletes);
    }

    public function testAllButExcludedRowsAreFilteredByTheDataProviderToo(): void
    {
        $deleter = $this->makeDeleter(['excluded' => ['3']], $this->makeSearchResult(['1', '2']));
        $this->filter->expects(self::never())->method('prepareComponent');

        self::assertSame(2, $deleter->delete($this->makeResource()));
    }

    public function testANonNumericIdNeverMatchesARealRow(): void
    {
        $deleter = $this->makeDeleter(['selected' => ['x']], $this->makeSearchResult(['x']));

        $deleter->delete($this->makeResource());

        self::assertSame([['pfx_ordo_thing', ['row_id IN (?)' => [0]]]], $this->deletes);
    }

    public function testSelectedIdsAreReadWithoutDeletingAnything(): void
    {
        $deleter = $this->makeDeleter(['excluded' => 'false'], $this->makeSearchResult(['4', '9', '4', '12']));
        $this->filter->expects(self::once())->method('prepareComponent')->with($this->component);

        self::assertSame([4, 9, 12], $deleter->getSelectedIds());
        self::assertSame([], $this->deletes);
    }

    public function testNothingToDeleteRunsNoDelete(): void
    {
        $deleter = $this->makeDeleter(['excluded' => 'false'], $this->makeSearchResult([]));

        self::assertSame(0, $deleter->delete($this->makeResource()));
        self::assertSame([], $this->deletes);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function noSelectionProvider(): array
    {
        return [
            'no parameters' => [[]],
            'empty selection lists' => [['selected' => [], 'excluded' => []]],
            'scalar selection' => [['selected' => '5', 'excluded' => 'true']],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('noSelectionProvider')]
    public function testRefusesToDeleteWhenNothingWasSelected(array $params): void
    {
        $deleter = $this->makeDeleter($params, $this->makeSearchResult(['1']));
        $this->filter->expects(self::never())->method('applySelectionOnTargetProvider');

        try {
            $deleter->delete($this->makeResource());
            self::fail('expected an exception');
        } catch (LocalizedException $e) {
            self::assertSame('An item needs to be selected. Select and try again.', $e->getMessage());
        }
        self::assertSame([], $this->deletes);
    }

    public function testRefusesAGridWhoseDataProviderIsNotADatabaseCollection(): void
    {
        $deleter = $this->makeDeleter(['excluded' => 'false'], $this->createStub(SearchResultInterface::class));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This grid does not support deleting rows in bulk.');
        $deleter->delete($this->makeResource());
    }

    public function testRefusesAResourceWithoutAConnection(): void
    {
        $deleter = $this->makeDeleter(['excluded' => 'false'], $this->makeSearchResult(['1']));
        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn(false);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This grid does not support deleting rows in bulk.');
        $deleter->delete($resource);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function makeDeleter(array $params, SearchResultInterface $searchResult): SelectedGridRowsDeleter
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key): mixed => $params[$key] ?? null
        );

        $dataProvider = $this->createStub(DataProviderInterface::class);
        $dataProvider->method('getSearchResult')->willReturn($searchResult);
        $context = $this->createStub(ContextInterface::class);
        $context->method('getDataProvider')->willReturn($dataProvider);
        $this->component = $this->createStub(UiComponentInterface::class);
        $this->component->method('getContext')->willReturn($context);

        $this->filter = $this->createMock(Filter::class);
        $this->filter->method('getComponent')->willReturn($this->component);

        return new SelectedGridRowsDeleter($this->filter, $request);
    }

    /**
     * @param array<int, string> $ids
     */
    private function makeSearchResult(array $ids): SearchResultInterface
    {
        $collection = $this->createStub(SearchResult::class);
        $collection->method('getAllIds')->willReturn($ids);

        return $collection;
    }

    private function makeResource(): AbstractDb
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where): int {
            $this->deletes[] = [$table, $where];
            $ids = $where['row_id IN (?)'] ?? [];

            return is_array($ids) ? count($ids) : 0;
        });

        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('pfx_ordo_thing');
        $resource->method('getIdFieldName')->willReturn('row_id');

        return $resource;
    }
}
