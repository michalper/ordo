<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration\Fixture;

use Magento\Store\Api\Data\StoreInterface;
use Ordo\Automation\Model\Cron\ReminderEmailSender;

/**
 * Records every send() by recipient instead of building and sending the email - for tests that
 * check what a cron would send to whom, when other data in the database may make it send to
 * other recipients as well (RecordingTransportBuilder only keeps the last call's variables).
 */
class RecordingReminderEmailSender extends ReminderEmailSender
{
    /** @var array<string, array{template: string, vars: array<string, mixed>}> */
    public array $sent = [];

    /**
     * @param array<string, mixed> $templateVars
     */
    public function send(
        string $templateIdentifier,
        array $templateVars,
        string $toAddress,
        string $toName = '',
        ?StoreInterface $store = null,
        ?string $messageId = null
    ): void {
        $this->sent[$toAddress] = ['template' => $templateIdentifier, 'vars' => $templateVars];
    }
}
