<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Ordo\Automation\Helper\Config;

/**
 * Finds which of a posted campaign's send_sms/send_whatsapp/send_push action rows reference a
 * channel that isn't actually configured yet. "Enabled" alone isn't enough — an admin can flip a
 * channel's toggle on with no credentials saved (see Helper\Config::isSmsFullyConfigured() and its
 * siblings for the "enabled AND credential present" check this relies on) — so without this, a
 * campaign using one of these actions saves cleanly and then silently no-ops forever at dispatch
 * time: Model\Campaign\Action\AbstractPhoneMessageAction::execute() (send_sms/send_whatsapp) and
 * SendPush::execute() both just log a debug line and return, nothing admin-visible. Checked once
 * here, at save time, so the admin finds out immediately instead of discovering it only once a
 * campaign never sends (Controller\Adminhtml\Campaign\Save is the one caller).
 */
class UnconfiguredChannelActionsChecker
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * $actionRows is genuinely untyped at this boundary - it's cast from raw POST data in
     * Controller\Adminhtml\Campaign\Save (PHPStan can't carry a stricter shape through that cast
     * any more than Model\Campaign\CampaignSaveProcessor's own identical
     * `(array) ($data['actions']['actions'] ?? [])` can), so this defensively re-validates each
     * row's own shape itself rather than trusting a type declaration a hand-crafted/malformed
     * POST could violate anyway.
     *
     * @param array<int|string, mixed> $actionRows posted action rows, same shape
     *     Model\Campaign\CampaignSaveProcessor reads ('type' is the action type string, e.g.
     *     'send_sms')
     * @return string[] channel labels (e.g. ['SMS', 'WhatsApp']) this campaign uses but that
     *     aren't fully configured yet; empty when every channel action it uses is ready to send
     */
    public function findUnconfiguredChannelLabels(array $actionRows): array
    {
        $usedTypes = [];
        foreach ($actionRows as $row) {
            if (is_array($row) && !empty($row['type']) && is_string($row['type'])) {
                $usedTypes[$row['type']] = true;
            }
        }

        $unconfigured = [];
        if (isset($usedTypes['send_sms']) && !$this->config->isSmsFullyConfigured()) {
            $unconfigured[] = (string) __('SMS');
        }
        if (isset($usedTypes['send_whatsapp']) && !$this->config->isWhatsAppFullyConfigured()) {
            $unconfigured[] = (string) __('WhatsApp');
        }
        if (isset($usedTypes['send_push']) && !$this->config->isPushFullyConfigured()) {
            $unconfigured[] = (string) __('push notifications');
        }

        return $unconfigured;
    }
}
