<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Api;

class SegmentAndMessageLogApiTest extends AbstractApiTestCase
{
    public function testSegmentListByIdAndMembership(): void
    {
        [$status, $list] = $this->asAdmin('GET', '/rest/V1/ordo/segments?searchCriteria[pageSize]=1');
        self::assertSame(200, $status, json_encode($list));
        self::assertArrayHasKey('items', $list);

        [$status] = $this->asAdmin('GET', '/rest/V1/ordo/segments/999999999');
        self::assertSame(404, $status);

        if (empty($list['items'])) {
            self::markTestSkipped('No segments in the database to assert against.');
        }

        $first = $list['items'][0];
        [$status, $fetched] = $this->asAdmin('GET', "/rest/V1/ordo/segments/{$first['entity_id']}");
        self::assertSame(200, $status);
        self::assertSame($first['name'], $fetched['name']);

        [$status, $members] = $this->asAdmin(
            'GET',
            "/rest/V1/ordo/segments/{$first['entity_id']}/customers?pageSize=10&currentPage=1"
        );
        // Members come from the stored membership: a segment never counted yet answers 400 and
        // queues its first count (docs/adr/0117).
        if ($status === 400) {
            self::assertStringContainsString('have not been calculated yet', (string) ($members['message'] ?? ''));

            return;
        }
        self::assertSame(200, $status, json_encode($members));
        self::assertIsArray($members);
        self::assertLessThanOrEqual(10, count($members));
        if (!$first['enabled']) {
            self::assertSame([], $members);
        }
    }

    public function testCustomerSegmentsAndMessageLog(): void
    {
        [$status, $segmentIds] = $this->asAdmin('GET', '/rest/V1/ordo/customers/1/segments');
        self::assertSame(200, $status, json_encode($segmentIds));
        self::assertIsArray($segmentIds);

        [$status, $log] = $this->asAdmin(
            'GET',
            '/rest/V1/ordo/message-log?searchCriteria[filterGroups][0][filters][0][field]=channel'
            . '&searchCriteria[filterGroups][0][filters][0][value]=email&searchCriteria[pageSize]=5'
        );
        self::assertSame(200, $status, json_encode($log));
        self::assertArrayHasKey('total_count', $log);
        foreach ($log['items'] as $row) {
            self::assertSame('email', $row['channel']);
        }
    }

    public function testAnonymousCallersAreRejected(): void
    {
        [$status] = $this->anonymous('GET', '/rest/V1/ordo/segments');
        self::assertSame(401, $status);

        [$status] = $this->anonymous('GET', '/rest/V1/ordo/message-log');
        self::assertSame(401, $status);
    }
}
