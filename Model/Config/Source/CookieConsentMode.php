<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Whose answer on-site tracking waits for - see Model\Track\TrackingConsent.
 */
class CookieConsentMode implements OptionSourceInterface
{
    public const string NONE = '0';
    public const string MAGENTO = 'magento';
    public const string OTHER = 'other';

    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::NONE, 'label' => __('No')],
            ['value' => self::MAGENTO, 'label' => __('Yes, in Magento\'s cookie notice')],
            ['value' => self::OTHER, 'label' => __('Yes, in another cookie tool')],
        ];
    }
}
