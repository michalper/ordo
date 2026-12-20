<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ContentBlock;

use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Ordo\Automation\Model\ContentBlock\PersonalizationCookie;
use PHPUnit\Framework\TestCase;

class PersonalizationCookieTest extends TestCase
{
    public function testSetWritesAScriptReadableSiteWideFlag(): void
    {
        $manager = $this->createMock(CookieManagerInterface::class);
        $manager->expects(self::once())->method('setPublicCookie')->with(
            'ordo_logged_in',
            '1',
            self::callback(static fn (PublicCookieMetadata $m): bool => $m->getPath() === '/'
                && $m->getHttpOnly() === false
                && $m->getSameSite() === 'Lax')
        );

        (new PersonalizationCookie($manager))->set();
    }

    public function testDeleteRemovesTheFlagOnTheSamePath(): void
    {
        $manager = $this->createMock(CookieManagerInterface::class);
        $manager->expects(self::once())->method('deleteCookie')->with(
            'ordo_logged_in',
            self::callback(static fn (CookieMetadata $m): bool => $m->getPath() === '/')
        );

        (new PersonalizationCookie($manager))->delete();
    }
}
