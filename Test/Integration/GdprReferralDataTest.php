<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Gdpr\CustomerDataEraser;
use Ordo\Automation\Model\Gdpr\CustomerDataExporter;
use PHPUnit\Framework\TestCase;

/**
 * A referral belongs to two customers. Real tables, rolled back at the end.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/GdprReferralDataTest.php
 */
class GdprReferralDataTest extends TestCase
{
    private const int INVITER = 4000000001;
    private const int INVITED = 4000000002;
    private const int SOMEONE_ELSE = 4000000003;

    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->resource->getConnection()->beginTransaction();
        $this->resource->getConnection()->insertMultiple($this->resource->getTableName('ordo_referral'), [
            $this->referral(self::INVITER, self::INVITED, '192.0.2.10'),
            $this->referral(self::INVITED, self::SOMEONE_ELSE, '192.0.2.20'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->resource->getConnection()->rollBack();
    }

    public function testTheExportShowsBothSidesButNotTheOtherPersonsIp(): void
    {
        $referrals = self::$objectManager->get(CustomerDataExporter::class)->export(self::INVITED)['referrals'];

        self::assertSame(['signed_up_with_a_code', 'shared_the_code'], array_column($referrals, 'role'));
        self::assertSame(['192.0.2.10'], array_column($referrals, 'signup_ip'));
    }

    public function testErasingRemovesTheCustomerFromBothSides(): void
    {
        $deleted = self::$objectManager->get(CustomerDataEraser::class)->erase(self::INVITED);

        self::assertSame(2, $deleted['ordo_referral']);
    }

    public function testErasingTheInviterLeavesTheOtherReferralAlone(): void
    {
        self::assertSame(
            1,
            self::$objectManager->get(CustomerDataEraser::class)->erase(self::INVITER)['ordo_referral']
        );
    }

    /**
     * @return array<string, int|string>
     */
    private function referral(int $inviter, int $invited, string $ip): array
    {
        return ['referrer_customer_id' => $inviter, 'referred_customer_id' => $invited, 'signup_ip' => $ip];
    }
}
