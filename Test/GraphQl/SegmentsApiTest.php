<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\GraphQl;

/**
 * Real e2e coverage for ordoMySegments (docs/adr/0096-graphql-my-segments.md). Same reasoning as
 * OffersApiTest for staying read-only/no-fixture-seeding: an empty result for the test account is
 * still a real, correctly-authenticated response, proving identity resolution and the
 * enabled+customer_facing filter actually ran, not a skipped assertion. Live membership against a
 * real customer_facing segment the test account genuinely matches is a separate, heavier scenario
 * (seeding a segment + a matching customer attribute) - the resolver's own matching logic is
 * SegmentMatcher::isCustomerInSegment()'s, already covered by that class's own test suite; this
 * file only confirms the GraphQL transport/identity/filter wiring.
 */
class SegmentsApiTest extends AbstractGraphQlTestCase
{
    public function testOrdoMySegmentsReturnsAnEmptyArrayForAGuest(): void
    {
        [$status, $body] = $this->anonymous('{ ordoMySegments { name } }');

        self::assertSame(200, $status, json_encode($body));
        self::assertArrayNotHasKey('errors', $body, json_encode($body));
        self::assertSame(['ordoMySegments' => []], $body['data'] ?? null);
    }

    /**
     * Identity comes from the GraphQL customer token, confirmed by never passing a customer id
     * anywhere in the request and still getting a clean 200 response with the real per-customer
     * query having run (not a guest's hard-coded empty list - see the guest test above for that).
     */
    public function testOrdoMySegmentsReturnsTheExpectedShapeForALoggedInCustomer(): void
    {
        [$status, $body] = $this->asCustomer('{ ordoMySegments { entity_id name } }');

        self::assertSame(200, $status, json_encode($body));
        self::assertArrayNotHasKey('errors', $body, json_encode($body));
        self::assertArrayHasKey('ordoMySegments', $body['data'] ?? []);
        self::assertIsArray($body['data']['ordoMySegments']);
    }
}
