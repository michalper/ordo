<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

use Ordo\Automation\Model\SenderHealth\SenderHealthReport;

/**
 * The Sender Health page's "Check Now".
 */
class SenderHealthJob implements BackgroundJobInterface
{
    public const string CODE = 'sender_health';

    public function __construct(
        private readonly SenderHealthReport $senderHealthReport
    ) {
    }

    public function run(): string
    {
        return sprintf('Checked %d sender domain(s).', $this->senderHealthReport->refresh());
    }
}
