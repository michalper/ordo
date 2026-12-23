<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\SenderHealth;

/**
 * A slow or dead name server can hold a lookup for many seconds, so this is only called from the
 * queue (Model\BackgroundJob\SenderHealthJob), never inside a request.
 */
class TxtRecordReader
{
    /**
     * @return string[]|null null when the lookup failed, so nothing is known; an empty array when
     *     the name really has no TXT record
     */
    public function read(string $host): ?array
    {
        // Swallows the warning of a failed lookup, which is an expected outcome here.
        set_error_handler(static fn (): bool => true);
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
            $records = dns_get_record($host, DNS_TXT);
        } finally {
            restore_error_handler();
        }

        return $records === false ? null : array_values(array_filter(array_column($records, 'txt'), 'is_string'));
    }
}
