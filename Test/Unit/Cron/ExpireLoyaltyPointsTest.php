<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\ExpireLoyaltyPoints;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\LoyaltyPointsManager;
use PHPUnit\Framework\TestCase;

class ExpireLoyaltyPointsTest extends TestCase
{
    use MakesStoreSettingGroupsTrait;

    public function testExecuteDoesNothingWhenExpiryIsDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(0);

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::never())->method('expireOldEarnedPoints');

        (new ExpireLoyaltyPoints($loyaltyPointsManager, $config, $this->makeStoreSettingGroups()))->execute();
    }

    public function testExecuteExpiresPointsOlderThanTheConfiguredDays(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(365);

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::once())->method('expireOldEarnedPoints')->with(365, null);

        (new ExpireLoyaltyPoints($loyaltyPointsManager, $config, $this->makeStoreSettingGroups()))->execute();
    }

    public function testEachStoreViewFollowsItsOwnExpiry(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getLoyaltyPointsExpiryDays')->willReturnMap([[1, 365], [2, 0], [3, 90], [4, 365]]);

        $calls = [];
        $loyaltyPointsManager = $this->createStub(LoyaltyPointsManager::class);
        $loyaltyPointsManager->method('expireOldEarnedPoints')->willReturnCallback(
            function (int $expiryDays, ?array $storeIds) use (&$calls): void {
                $calls[] = [$expiryDays, $storeIds];
            }
        );

        (new ExpireLoyaltyPoints($loyaltyPointsManager, $config, $this->makeStoreSettingGroups(1, 2, 3, 4)))->execute();

        self::assertSame([[365, [1, 4]], [90, [3]]], $calls);
    }
}
