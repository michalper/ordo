<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\SenderHealth;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Ordo\Automation\Model\SenderHealth\SenderDomainChecker;
use Ordo\Automation\Model\SenderHealth\SenderHealthReport;

class SenderHealthViewModel implements ArgumentInterface
{
    /** Mailbox providers start to distrust a sender at about this share of returned emails. */
    private const float HIGH_RETURN_RATE = 2.0;
    /** With fewer emails, one or two wrong addresses decide the percentage. */
    private const int MIN_EMAILS_TO_JUDGE = 50;

    public function __construct(
        private readonly SenderHealthReport $senderHealthReport
    ) {
    }

    public function isChecked(): bool
    {
        return $this->senderHealthReport->get() !== null;
    }

    /**
     * @return array<string, array<int, array{label: string, badge: string, state: string, help: string}>>
     *     rows keyed by sender domain
     */
    public function getDomains(): array
    {
        return array_map(fn (array $domain): array => [
            $this->row('SPF', $domain['spf'], (string) __(
                'It lists who may send emails for your domain. Your mail provider gives you the text to add to the'
                . ' domain\'s DNS settings.'
            )),
            $this->row('DMARC', $domain['dmarc'], (string) __(
                'It tells mailbox providers what to do with fake emails sent in your name. Gmail and Yahoo require'
                . ' it from stores that send a lot. Your mail provider can help you add it.'
            )),
        ], $this->senderHealthReport->get()['domains'] ?? []);
    }

    /**
     * @return array{badge: string, state: string, text: string}
     */
    public function getReturnedEmails(): array
    {
        $emails = $this->senderHealthReport->get()['emails'] ?? ['reported' => 0, 'returned' => 0];
        if ($emails['reported'] === 0) {
            return [
                'badge' => (string) __('Not known'),
                'state' => 'off',
                'text' => (string) __(
                    'Your mail provider has not reported any deliveries to Ordo. Reports work with SendGrid, see'
                    . ' the Email settings.'
                ),
            ];
        }

        $rate = $emails['returned'] / $emails['reported'] * 100;
        $isHigh = $rate >= self::HIGH_RETURN_RATE && $emails['reported'] >= self::MIN_EMAILS_TO_JUDGE;

        return [
            'badge' => (string) ($isHigh ? __('Too many') : __('OK')),
            'state' => $isHigh ? 'warning' : 'on',
            'text' => (string) __(
                '%1 of %2 emails came back (%3%). Below 2% is fine.',
                $emails['returned'],
                $emails['reported'],
                number_format($rate, 1)
            ),
        ];
    }

    /**
     * @return array{label: string, badge: string, state: string, help: string}
     */
    private function row(string $label, string $result, string $help): array
    {
        [$badge, $state] = match ($result) {
            SenderDomainChecker::OK => [__('OK'), 'on'],
            SenderDomainChecker::MISSING => [__('Missing'), 'warning'],
            SenderDomainChecker::DUPLICATE => [__('More than one'), 'warning'],
            default => [__('Could not check'), 'off'],
        };

        return [
            'label' => $label,
            'badge' => (string) $badge,
            'state' => $state,
            'help' => match ($result) {
                SenderDomainChecker::OK => '',
                SenderDomainChecker::DUPLICATE => (string) __(
                    'With more than one record none of them works. Join them into one.'
                ),
                SenderDomainChecker::MISSING => $help,
                default => (string) __('The domain did not answer. Try again later.'),
            },
        ];
    }
}
