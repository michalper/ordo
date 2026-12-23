<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\SenderHealth;

use Ordo\Automation\Block\Adminhtml\SenderHealth\SenderHealthViewModel;
use Ordo\Automation\Model\SenderHealth\SenderHealthReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SenderHealthViewModelTest extends TestCase
{
    /**
     * @param array<string, array{spf: string, dmarc: string}> $domains
     */
    private function viewModel(array $domains, int $reported = 0, int $returned = 0): SenderHealthViewModel
    {
        $report = $this->createStub(SenderHealthReport::class);
        $report->method('get')->willReturn(
            ['domains' => $domains, 'emails' => ['reported' => $reported, 'returned' => $returned]]
        );

        return new SenderHealthViewModel($report);
    }

    public function testBeforeTheFirstCheckThereIsNothingToShow(): void
    {
        $report = $this->createStub(SenderHealthReport::class);
        $report->method('get')->willReturn(null);
        $viewModel = new SenderHealthViewModel($report);

        self::assertFalse($viewModel->isChecked());
        self::assertSame([], $viewModel->getDomains());
        self::assertSame('Not known', $viewModel->getReturnedEmails()['badge']);
    }

    public function testExplainsWhatToDoOnlyWhereSomethingIsWrong(): void
    {
        $viewModel = $this->viewModel([
            'good.example' => ['spf' => 'ok', 'dmarc' => 'ok'],
            'bad.example' => ['spf' => 'duplicate', 'dmarc' => 'missing'],
            'down.example' => ['spf' => 'missing', 'dmarc' => 'unknown'],
        ]);

        self::assertTrue($viewModel->isChecked());
        $domains = $viewModel->getDomains();
        self::assertSame([
            ['label' => 'SPF', 'badge' => 'OK', 'state' => 'on', 'help' => ''],
            ['label' => 'DMARC', 'badge' => 'OK', 'state' => 'on', 'help' => ''],
        ], $domains['good.example']);
        self::assertSame([
            'label' => 'SPF',
            'badge' => 'More than one',
            'state' => 'warning',
            'help' => 'With more than one record none of them works. Join them into one.',
        ], $domains['bad.example'][0]);
        self::assertSame(['Missing', 'warning'], [$domains['bad.example'][1]['badge'], $domains['bad.example'][1]['state']]);
        self::assertStringStartsWith('It tells mailbox providers', $domains['bad.example'][1]['help']);
        self::assertStringStartsWith('It lists who may send', $domains['down.example'][0]['help']);
        self::assertSame([
            'label' => 'DMARC',
            'badge' => 'Could not check',
            'state' => 'off',
            'help' => 'The domain did not answer. Try again later.',
        ], $domains['down.example'][1]);
    }

    /**
     * @return array<string, array{int, int, string, string, string}>
     */
    public static function returnedEmails(): array
    {
        return [
            'no reports' => [0, 0, 'Not known', 'off', 'Your mail provider has not reported any deliveries to Ordo.'
                . ' Reports work with SendGrid, see the Email settings.'],
            'few' => [1000, 19, 'OK', 'on', '19 of 1000 emails came back (1.9%). Below 2% is fine.'],
            'at the limit' => [50, 1, 'Too many', 'warning', '1 of 50 emails came back (2.0%). Below 2% is fine.'],
            'too few emails to judge' => [49, 5, 'OK', 'on', '5 of 49 emails came back (10.2%). Below 2% is fine.'],
        ];
    }

    #[DataProvider('returnedEmails')]
    public function testJudgesReturnedEmails(int $reported, int $returned, string $badge, string $state, string $text): void
    {
        self::assertSame(
            ['badge' => $badge, 'state' => $state, 'text' => $text],
            $this->viewModel([], $reported, $returned)->getReturnedEmails()
        );
    }
}
