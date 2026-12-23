<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

use Magento\Framework\App\ResourceConnection;
use Magento\Newsletter\Model\Subscriber;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentTopic;

/**
 * The GDPR / Consent page's "Allow promotional emails for current subscribers": records the
 * promotional email consent for customers who joined the newsletter before Ordo followed it
 * (Observer\SyncNewsletterConsent covers everyone after that). Customers who have already made
 * their own choice, or opted out of email, are left alone. One pass over newsletter_subscriber by
 * primary key, BATCH_SIZE rows written at a time.
 */
class NewsletterConsentJob implements BackgroundJobInterface
{
    public const string CODE = 'newsletter_consent';
    public const string SOURCE = 'newsletter_existing';

    private const int BATCH_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function run(): string
    {
        $added = 0;
        $lastSubscriberId = 0;
        do {
            $customerIdBySubscriberId = $this->nextBatch($lastSubscriberId);
            $lastSubscriberId = (int) array_key_last($customerIdBySubscriberId);
            $added += $this->allow(array_values(array_unique($customerIdBySubscriberId)));
        } while (count($customerIdBySubscriberId) === self::BATCH_SIZE);

        return sprintf('Allowed promotional emails for %d more customer(s).', $added);
    }

    /**
     * @return array<int, string> subscriber id => customer id
     */
    private function nextBatch(int $afterSubscriberId): array
    {
        $connection = $this->resourceConnection->getConnection();

        /** @var array<int, string> $pairs */
        $pairs = $connection->fetchPairs(
            $connection->select()
                ->from(
                    ['s' => $this->resourceConnection->getTableName('newsletter_subscriber')],
                    ['subscriber_id', 'customer_id']
                )
                ->joinLeft(
                    ['t' => $this->resourceConnection->getTableName('ordo_customer_consent_topic')],
                    't.customer_id = s.customer_id'
                        . $connection->quoteInto(' AND t.channel = ?', ConsentChannel::Email->value)
                        . $connection->quoteInto(' AND t.topic = ?', ConsentTopic::Promotional->value),
                    []
                )
                ->joinLeft(
                    ['c' => $this->resourceConnection->getTableName('ordo_customer_consent')],
                    'c.customer_id = s.customer_id AND c.consented = 0'
                        . $connection->quoteInto(' AND c.channel = ?', ConsentChannel::Email->value),
                    []
                )
                ->where('s.subscriber_id > ?', $afterSubscriberId)
                ->where('s.subscriber_status = ?', Subscriber::STATUS_SUBSCRIBED)
                ->where('s.customer_id > 0')
                ->where('t.entity_id IS NULL')
                ->where('c.entity_id IS NULL')
                ->order('s.subscriber_id')
                ->limit(self::BATCH_SIZE)
        );

        return $pairs;
    }

    /**
     * @param string[] $customerIds
     */
    private function allow(array $customerIds): int
    {
        if ($customerIds === []) {
            return 0;
        }

        $rows = array_map(static fn (string $customerId): array => [
            'customer_id' => (int) $customerId,
            'channel' => ConsentChannel::Email->value,
            'topic' => ConsentTopic::Promotional->value,
            'consented' => 1,
            'source' => self::SOURCE,
        ], $customerIds);

        $connection = $this->resourceConnection->getConnection();
        // "Updating" only the key: a choice made since the batch was read stays as it is.
        $added = $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName('ordo_customer_consent_topic'),
            $rows,
            ['customer_id']
        );
        $connection->insertMultiple($this->resourceConnection->getTableName('ordo_customer_consent_log'), $rows);

        return $added;
    }
}
