<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\GraphQl;

/**
 * ordoReferralCode and ordoGoogleWalletPass over real HTTP. Whether the referral program or the
 * wallet pass is switched on depends on the instance, so either outcome is accepted - but it has
 * to be a well-formed one, and the referral code has to stay the same across requests. The admin
 * token case is covered by the resolvers' unit tests.
 */
class ReferralAndWalletPassApiTest extends AbstractGraphQlTestCase
{
    private const string QUERY = '{ ordoReferralCode { ok reason code shareUrl } ordoGoogleWalletPass { ok reason saveUrl } }';

    public function testACustomerGetsAStableCodeOrAReason(): void
    {
        [$status, $first] = $this->asCustomer(self::QUERY);
        self::assertSame(200, $status, json_encode($first));
        self::assertArrayNotHasKey('errors', $first, json_encode($first));

        $referral = $first['data']['ordoReferralCode'];
        if ($referral['ok']) {
            self::assertMatchesRegularExpression('/^[A-Z0-9]+$/', $referral['code']);
            self::assertStringContainsString('ref=' . $referral['code'], $referral['shareUrl']);

            [, $second] = $this->asCustomer(self::QUERY);
            self::assertSame($referral['code'], $second['data']['ordoReferralCode']['code']);
        } else {
            self::assertSame('referral_disabled', $referral['reason']);
        }

        $wallet = $first['data']['ordoGoogleWalletPass'];
        if ($wallet['ok']) {
            self::assertStringStartsWith('https://pay.google.com/gp/v/save/', $wallet['saveUrl']);
        } else {
            self::assertNotEmpty($wallet['reason']);
            self::assertNull($wallet['saveUrl']);
        }
    }

    public function testAGuestIsNotAuthorized(): void
    {
        [, $body] = $this->anonymous(self::QUERY);

        self::assertNull($body['data']['ordoReferralCode']);
        self::assertSame('graphql-authorization', $body['errors'][0]['extensions']['category']);
    }
}
