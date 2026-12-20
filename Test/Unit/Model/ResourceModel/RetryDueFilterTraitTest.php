<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel;

use Ordo\Automation\Model\ResourceModel\RetryDueFilterTrait;
use PHPUnit\Framework\TestCase;

class RetryDueFilterTraitTest extends TestCase
{
    public function testSelectsOnePageOfDueRowsAfterTheGivenIdInIdOrder(): void
    {
        $collection = new class {
            use RetryDueFilterTrait;

            public const string SORT_ORDER_ASC = 'ASC';

            /** @var list<array{string, mixed, mixed}> */
            public array $calls = [];

            public function addFieldToFilter(string $field, mixed $condition): self
            {
                $this->calls[] = ['filter', $field, $condition];
                return $this;
            }

            public function setOrder(string $field, string $direction): self
            {
                $this->calls[] = ['order', $field, $direction];
                return $this;
            }

            public function setPageSize(int $size): self
            {
                $this->calls[] = ['pageSize', $size, null];
                return $this;
            }

            public function setCurPage(int $page): self
            {
                $this->calls[] = ['curPage', $page, null];
                return $this;
            }
        };

        self::assertSame($collection, $collection->addDueFilter('2026-01-01 00:00:00', 5, 42, 200));
        self::assertSame([
            ['filter', 'next_retry_at', ['lteq' => '2026-01-01 00:00:00']],
            ['filter', 'attempts', ['lt' => 5]],
            ['filter', 'entity_id', ['gt' => 42]],
            ['order', 'entity_id', 'ASC'],
            ['pageSize', 200, null],
            ['curPage', 1, null],
        ], $collection->calls);
    }
}
