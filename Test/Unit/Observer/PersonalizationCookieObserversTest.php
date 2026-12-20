<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Ordo\Automation\Model\ContentBlock\PersonalizationCookie;
use Ordo\Automation\Observer\DeletePersonalizationCookie;
use Ordo\Automation\Observer\SetPersonalizationCookie;
use PHPUnit\Framework\TestCase;

class PersonalizationCookieObserversTest extends TestCase
{
    public function testLoginSetsTheFlag(): void
    {
        $cookie = $this->createMock(PersonalizationCookie::class);
        $cookie->expects(self::once())->method('set');
        $cookie->expects(self::never())->method('delete');

        (new SetPersonalizationCookie($cookie))->execute($this->createStub(EventObserver::class));
    }

    public function testLogoutDeletesTheFlag(): void
    {
        $cookie = $this->createMock(PersonalizationCookie::class);
        $cookie->expects(self::once())->method('delete');
        $cookie->expects(self::never())->method('set');

        (new DeletePersonalizationCookie($cookie))->execute($this->createStub(EventObserver::class));
    }
}
