<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Email;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Ordo\Automation\Controller\Email\Click;
use Ordo\Automation\Model\Email\EmailEngagementRecorder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ClickTest extends TestCase
{
    /**
     * @param array<string, mixed> $params
     */
    private function click(array $params, EmailEngagementRecorder $recorder, Redirect&MockObject $redirect): Redirect
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $name): mixed => $params[$name] ?? null);
        $builder = $this->createStub(TrackedLinkBuilder::class);
        $builder->method('isValid')->willReturnCallback(
            static fn (string $message, string $url, string $signature): bool
                => [$message, $url, $signature] === ['id@shop.example', 'https://shop.example/a', 'good']
        );
        $redirect->expects(self::once())->method('setHeader')
            ->with('Cache-Control', 'no-cache, no-store, must-revalidate', true)->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        return (new Click($request, $redirectFactory, $builder, $recorder))->execute();
    }

    public function testSavesTheClickAndSendsTheCustomerOn(): void
    {
        $recorder = $this->createMock(EmailEngagementRecorder::class);
        $recorder->expects(self::once())->method('recordClicked')->with('id@shop.example', 'https://shop.example/a');
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setUrl')->with('https://shop.example/a')->willReturnSelf();
        $redirect->expects(self::never())->method('setPath');

        self::assertSame($redirect, $this->click(
            ['m' => 'id@shop.example', 'u' => 'https://shop.example/a', 's' => 'good'],
            $recorder,
            $redirect
        ));
    }

    public function testAForgedOrBrokenAddressLeadsToTheHomePage(): void
    {
        foreach ([
            ['m' => 'id@shop.example', 'u' => 'https://evil.example/', 's' => 'good'],
            ['m' => ['x'], 'u' => ['y'], 's' => ['z']],
            [],
        ] as $params) {
            $recorder = $this->createMock(EmailEngagementRecorder::class);
            $recorder->expects(self::never())->method('recordClicked');
            $redirect = $this->createMock(Redirect::class);
            $redirect->expects(self::never())->method('setUrl');
            $redirect->expects(self::once())->method('setPath')->with('')->willReturnSelf();

            self::assertSame($redirect, $this->click($params, $recorder, $redirect));
        }
    }
}
