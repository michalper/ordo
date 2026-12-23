<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\SenderHealth;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\MessageLog;

/**
 * What the Sender Health page shows. Built by the queued SenderHealthJob and kept in Magento's
 * flag table, so opening the page costs one read (docs/adr/0161).
 *
 * @phpstan-type Report array{
 *     domains: array<string, array{spf: string, dmarc: string}>,
 *     emails: array{reported: int, returned: int}
 * }
 */
class SenderHealthReport
{
    public const int EMAIL_DAYS = 30;

    private const string FLAG_CODE = 'ordo_automation_sender_health';
    /** The sender of every Ordo email, see Model\Campaign\Action\SendEmail. */
    private const string XML_PATH_SENDER_EMAIL = 'trans_email/ident_general/email';
    /** Statuses the mail provider reported. "sent" only means that Ordo handed the email over. */
    private const array REPORTED_STATUSES = [
        MessageLog::STATUS_DELIVERED,
        MessageLog::STATUS_UNDELIVERED,
        MessageLog::STATUS_OPTED_OUT,
    ];

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly SenderDomainChecker $domainChecker,
        private readonly ResourceConnection $resourceConnection,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * @return int how many sender domains were checked
     */
    public function refresh(): int
    {
        $domains = [];
        foreach ($this->senderDomains() as $domain) {
            $domains[$domain] = [
                'spf' => $this->domainChecker->checkSpf($domain),
                'dmarc' => $this->domainChecker->checkDmarc($domain),
            ];
        }

        $this->flagManager->saveFlag(self::FLAG_CODE, ['domains' => $domains, 'emails' => $this->countEmails()]);

        return count($domains);
    }

    /**
     * @return Report|null null before the first check
     */
    public function get(): ?array
    {
        /** @var Report|null $report only refresh() writes this flag */
        $report = $this->flagManager->getFlagData(self::FLAG_CODE);

        return $report;
    }

    /**
     * @return string[] of every active store view, each once
     */
    private function senderDomains(): array
    {
        $domains = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (!$store->getIsActive()) {
                continue;
            }

            $email = $this->scopeConfig->getValue(
                self::XML_PATH_SENDER_EMAIL,
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            );
            $domain = is_string($email) ? strtolower(trim((string) strrchr($email, '@'), "@ \t")) : '';
            if ($domain !== '') {
                $domains[$domain] = $domain;
            }
        }

        return array_values($domains);
    }

    /**
     * @return array{reported: int, returned: int}
     */
    private function countEmails(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('ordo_message_log'), ['status', 'COUNT(*)'])
                ->where('sent_at >= ?', gmdate('Y-m-d H:i:s', time() - self::EMAIL_DAYS * 86400))
                ->where('channel = ?', ConsentChannel::Email->value)
                ->where('status IN (?)', self::REPORTED_STATUSES)
                ->group('status')
        );
        $counts = array_map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0, $rows);

        return [
            'reported' => array_sum($counts),
            'returned' => $counts[MessageLog::STATUS_UNDELIVERED] ?? 0,
        ];
    }
}
