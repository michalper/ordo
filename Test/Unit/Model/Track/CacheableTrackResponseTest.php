<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Track;

use Magento\Framework\Controller\Result\Json;
use Ordo\Automation\Model\Track\CacheableTrackResponse;
use PHPUnit\Framework\TestCase;

class CacheableTrackResponseTest extends TestCase
{
    public function testMarkPublicSetsPublicMaxAgeAndSharedMaxAgeAndReturnsTheSameResult(): void
    {
        $result = $this->createMock(Json::class);
        $calls = [];
        $result->expects(self::exactly(2))->method('setHeader')->willReturnCallback(
            function (string $name, string $value, bool $replace) use (&$calls, $result): Json {
                $calls[] = [$name, $value, $replace];
                return $result;
            }
        );

        self::assertSame($result, (new CacheableTrackResponse())->markPublic($result));
        self::assertSame([
            ['Cache-Control', 'public, max-age=60, s-maxage=60', true],
            ['Pragma', 'cache', true],
        ], $calls);
        self::assertSame(60, CacheableTrackResponse::MAX_AGE_SECONDS);
    }
}
