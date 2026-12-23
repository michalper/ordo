<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\SenderHealth;

/**
 * Whether a domain has the two public records mailbox providers look for before they trust its
 * mail: SPF (who may send for the domain) and DMARC (what to do with mail that fails the checks).
 */
class SenderDomainChecker
{
    public const string OK = 'ok';
    public const string MISSING = 'missing';
    /** Two SPF records make both invalid. */
    public const string DUPLICATE = 'duplicate';
    public const string UNKNOWN = 'unknown';

    public function __construct(
        private readonly TxtRecordReader $txtRecordReader
    ) {
    }

    public function checkSpf(string $domain): string
    {
        return $this->check($domain, '/^v=spf1(\s|$)/i');
    }

    /**
     * A subdomain without its own record uses the one of the domain above it.
     */
    public function checkDmarc(string $domain): string
    {
        $labels = explode('.', $domain);
        do {
            $result = $this->check('_dmarc.' . implode('.', $labels), '/^v=DMARC1\s*(;|$)/i');
            array_shift($labels);
        } while ($result === self::MISSING && count($labels) > 1);

        return $result;
    }

    private function check(string $host, string $pattern): string
    {
        $records = $this->txtRecordReader->read($host);
        if ($records === null) {
            return self::UNKNOWN;
        }

        return match (count(preg_grep($pattern, $records) ?: [])) {
            0 => self::MISSING,
            1 => self::OK,
            default => self::DUPLICATE,
        };
    }
}
