<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Cron;

use Ordo\Automation\Test\Unit\Cron\MakesStoreSettingGroupsTrait;
use PHPUnit\Framework\TestCase;

class StoreSettingGroupsTest extends TestCase
{
    use MakesStoreSettingGroupsTrait;

    public function testStoreViewsWithTheSameSettingsAreOneGroupWithoutAStoreFilter(): void
    {
        self::assertSame(
            [['storeIds' => null, 'settings' => ['delay' => 5]]],
            $this->makeStoreSettingGroups(1, 2, 3)->group(static fn (int $storeId): array => ['delay' => 5])
        );
    }

    public function testStoreViewsAreGroupedBySettingsAndSwitchedOffOnesLeftOut(): void
    {
        $settings = [1 => ['delay' => 5, 'max' => 1], 2 => null, 3 => ['delay' => 9, 'max' => 1], 4 => ['delay' => 5, 'max' => 1]];

        self::assertSame(
            [
                ['storeIds' => [1, 4], 'settings' => ['delay' => 5, 'max' => 1]],
                ['storeIds' => [3], 'settings' => ['delay' => 9, 'max' => 1]],
            ],
            $this->makeStoreSettingGroups(1, 2, 3, 4)->group(static fn (int $storeId): ?array => $settings[$storeId])
        );
    }

    public function testNoGroupWhenTheFeatureIsOffEverywhere(): void
    {
        self::assertSame([], $this->makeStoreSettingGroups(1, 2)->group(static fn (int $storeId): ?array => null));
    }
}
