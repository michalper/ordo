<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\Campaign;

use Magento\Framework\DB\Select;
use Magento\Framework\Model\AbstractModel;
use Ordo\Automation\Model\ResourceModel\Campaign\Action;
use Ordo\Automation\Test\Unit\Model\ResourceModel\AbstractDbTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class ActionTest extends AbstractDbTestCase
{
    public function testConstructSetsMainTableAndIdField(): void
    {
        $resource = new Action($this->makeDbContext());

        self::assertSame('ordo_campaign_action', $resource->getMainTable());
        self::assertSame('entity_id', $resource->getIdFieldName());
    }

    /**
     * @return array<string, array{?string, string, string|null|false}> saved params, posted
     *     params, expected test_started_at (false = now)
     */
    public static function splitSaves(): array
    {
        $variants = '"variants":[{"key":"a","weight":50},{"key":"b","weight":50}]';
        $posted = '"variants":[{"key":"a","weight":"50"},{"key":"b","weight":"50"}]';
        $changed = '"variants":[{"key":"a","weight":50},{"key":"b","weight":50,"actions":[{"type":"send_sms"}]}]';
        $date = '"test_started_at":"2026-01-02 03:04:05"';

        return [
            'unchanged, posted without the date' => ["{{$variants},{$date}}", "{{$posted}}", '2026-01-02 03:04:05'],
            'unchanged, saved before the date existed' => ["{{$variants}}", "{{$posted}}", null],
            'changed' => ["{{$variants},{$date}}", "{{$changed},{$date}}", false],
            'the row is gone' => [null, "{{$variants}}", false],
        ];
    }

    #[DataProvider('splitSaves')]
    #[AllowMockObjectsWithoutExpectations]
    public function testASplitsTestStartsWhenItsVariantsChange(?string $saved, string $posted, string|null|false $expected): void
    {
        [$context, $connection] = $this->makeDbContextWithConnection();
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with('ordo_campaign_action', ['params'])->willReturnSelf();
        $select->expects(self::once())->method('where')->with('entity_id = ?', 5)->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchOne')->with($select)->willReturn($saved ?? false);

        $params = $this->paramsAfterBeforeSave(new Action($context), 'split', $posted, 5);

        self::assertSame(json_decode($posted, true)['variants'], $params['variants']);
        if ($expected === false) {
            self::assertEqualsWithDelta(time(), strtotime($params['test_started_at']), 5);
        } else {
            self::assertSame($expected, $params['test_started_at'] ?? null);
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testANewSplitStartsItsTestNow(): void
    {
        [$context, $connection] = $this->makeDbContextWithConnection();
        $connection->expects(self::never())->method('fetchOne');

        $params = $this->paramsAfterBeforeSave(
            new Action($context),
            'split',
            '{"variants":[{"key":"a"}],"test_started_at":"2020-01-01 00:00:00"}',
            null
        );

        self::assertEqualsWithDelta(time(), strtotime($params['test_started_at']), 5);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOtherActionsAreSavedAsTheyAre(): void
    {
        [$context, $connection] = $this->makeDbContextWithConnection();
        $connection->expects(self::never())->method('fetchOne');

        self::assertSame(
            ['tag' => 'vip'],
            $this->paramsAfterBeforeSave(new Action($context), 'add_tag', '{"tag":"vip"}', 5)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paramsAfterBeforeSave(Action $resource, string $type, string $params, ?int $id): array
    {
        $data = ['type' => $type, 'params' => $params];
        $model = $this->createStub(AbstractModel::class);
        $model->method('getId')->willReturn($id);
        $model->method('getData')->willReturnCallback(static function (string $key) use (&$data): mixed {
            return $data[$key] ?? null;
        });
        $model->method('setData')->willReturnCallback(
            static function (string $key, mixed $value) use (&$data, $model): AbstractModel {
                $data[$key] = $value;

                return $model;
            }
        );

        (new \ReflectionMethod($resource, '_beforeSave'))->invoke($resource, $model);

        return json_decode($data['params'], true);
    }
}
