<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Email;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Email\EmailEngagementRecorder;
use Ordo\Automation\Model\MessageLogEventWriter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class EmailEngagementRecorderTest extends TestCase
{
    private MessageLogEventWriter&MockObject $writer;

    /** @var array<int, array<int, mixed>> */
    private array $query = [];

    protected function setUp(): void
    {
        $this->writer = $this->createMock(MessageLogEventWriter::class);
    }

    private function recorder(string|false $foundId): EmailEngagementRecorder
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'where'] as $method) {
            $select->method($method)->willReturnCallback(function (mixed ...$args) use ($select, $method): Select {
                // The stub passes the optional arguments nobody gave as null.
                $this->query[] = [$method, ...array_filter($args, static fn (mixed $arg): bool => $arg !== null)];
                return $select;
            });
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, string $value): string => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchOne')->willReturn($foundId);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pre_' . $name);

        return new EmailEngagementRecorder($resource, $this->writer);
    }

    public function testSavesTheFirstOpen(): void
    {
        $this->writer->expects(self::once())->method('recordOpened')->with(self::identicalTo(12));

        $this->recorder('12')->recordOpened('id@shop.example');

        self::assertSame([
            ['from', ['l' => 'pre_ordo_message_log'], ['entity_id']],
            [
                'joinLeft',
                ['e' => 'pre_ordo_message_log_event'],
                "e.message_log_id = l.entity_id AND e.event_type = 'opened'",
                [],
            ],
            ['where', 'l.provider_message_id = ?', '<id@shop.example>'],
            ['where', 'e.entity_id IS NULL'],
        ], $this->query);
    }

    public function testSavesTheFirstClickOfEachLink(): void
    {
        $this->writer->expects(self::once())->method('recordClicked')
            ->with(self::identicalTo(12), 'https://shop.example/a');

        $this->recorder('12')->recordClicked('id@shop.example', 'https://shop.example/a');

        self::assertSame(
            "e.message_log_id = l.entity_id AND e.event_type = 'clicked' AND e.url = 'https://shop.example/a'",
            $this->query[1][2]
        );
    }

    public function testSavesNothingForAnUnknownMessageOrARepeatedEvent(): void
    {
        $this->writer->expects(self::never())->method('recordOpened');
        $this->writer->expects(self::never())->method('recordClicked');

        $this->recorder(false)->recordOpened('id@shop.example');
        $this->recorder(false)->recordClicked('id@shop.example', 'https://shop.example/a');
    }

    public function testAnEmptyIdIsNotLookedUp(): void
    {
        $this->writer->expects(self::never())->method('recordOpened');

        $this->recorder('12')->recordOpened('');

        self::assertSame([], $this->query);
    }
}
