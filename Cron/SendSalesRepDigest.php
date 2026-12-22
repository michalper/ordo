<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Customer\Model\Customer;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Setup\Patch\Data\AddSalesRepAttributes;

/**
 * One digest email per rep instead of one alert per signal — a rep with 40 accounts should not
 * get 40 separate emails the day a batch of them goes inactive. Groups every customer currently
 * tagged "inactive" (TagInactiveCustomers), "reorder cycle at risk" (
 * TagReorderCycleAtRiskCustomers), or "churn risk" (TagChurnRiskCustomers) by their assigned
 * rep's email and sends each rep a single weekly list per signal — a rep with only one of the
 * three signals still gets exactly one email, not empty sections for the other two, since
 * sendDigest() is only called when at least one list is non-empty.
 *
 * Reads only what the email needs - customer id, name and rep email - straight from the tables,
 * for tagged customers that have a rep, in one query. Loading full customer models for every
 * tagged customer (30k+ on a large store, with addresses and every attribute) took 26 s and 1 GB
 * for three columns.
 */
class SendSalesRepDigest
{
    private const string XML_PATH_EMAIL_TEMPLATE = 'ordo_sales_rep_digest';

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly ReminderEmailSender $emailSender,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        if (!$this->config->isSalesRepDigestEnabled()) {
            return;
        }

        $byTag = $this->groupTaggedCustomersByRep([
            TagInactiveCustomers::TAG_INACTIVE,
            TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK,
            TagChurnRiskCustomers::TAG_CHURN_RISK,
        ]);
        $inactiveByRep = $byTag[TagInactiveCustomers::TAG_INACTIVE];
        $atRiskByRep = $byTag[TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK];
        $churnRiskByRep = $byTag[TagChurnRiskCustomers::TAG_CHURN_RISK];

        $repEmails = array_unique(array_merge(
            array_keys($inactiveByRep),
            array_keys($atRiskByRep),
            array_keys($churnRiskByRep)
        ));

        $sent = 0;
        foreach ($repEmails as $repEmail) {
            $inactiveNames = $inactiveByRep[$repEmail] ?? [];
            $atRiskNames = $atRiskByRep[$repEmail] ?? [];
            $churnRiskNames = $churnRiskByRep[$repEmail] ?? [];

            try {
                $this->sendDigest($repEmail, $inactiveNames, $atRiskNames, $churnRiskNames);
                $sent++;
            } catch (\Throwable $e) {
                $this->cronRunLogger->logFailure(
                    sprintf('send sales rep digest to %s', $repEmail),
                    $e
                );
            }
        }

        $this->cronRunLogger->logSummary(sprintf('sent %d sales rep digests', $sent));
    }

    /**
     * Each entry is `['name' => 'Customer Name (customer_id)']`, not a plain string — Magento's
     * own `{{for}}` email template directive (`Magento\Framework\Filter\DirectiveProcessor\
     * ForDirective::getLoopReplacementText()`) silently `continue`s past any loop item that
     * isn't already an array or `DataObject`, so a plain `string[]` here renders as an empty
     * list every time (the count in the subject would still be right — only the `{{for name in
     * ...}}` body silently produces nothing). Confirmed by exercising the real cron end to end
     * (see docs/CHANGELOG.md) — no unit test mocking `EmailSender` catches this, since the bug is
     * in what the *real* template engine does with the shape of the data, not in this class's
     * own logic.
     *
     * Customers without a rep email are left out by the query itself, and so are tag rows of
     * deleted customers (inner join on customer_entity). Within a tag, customers keep the order
     * they were tagged in. Indexes used: customer_entity_varchar's attribute_id index for the rep
     * email rows, then the primary key of customer_entity and ordo_customer_tag's
     * (customer_id, tag) index.
     *
     * @param string[] $tags
     * @return array<string, array<string, array{name: string}[]>> tag => rep email => list of
     *   {name: "Customer Name (#customer_id)"}
     */
    private function groupTaggedCustomersByRep(array $tags): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['t' => $this->resourceConnection->getTableName('ordo_customer_tag')], ['customer_id', 'tag'])
            ->join(
                ['c' => $this->resourceConnection->getTableName('customer_entity')],
                'c.entity_id = t.customer_id',
                ['firstname', 'lastname']
            )
            ->join(
                ['rep' => $this->resourceConnection->getTableName('customer_entity_varchar')],
                'rep.entity_id = c.entity_id',
                ['rep_email' => 'rep.value']
            )
            ->join(
                ['rep_attribute' => $this->resourceConnection->getTableName('eav_attribute')],
                'rep_attribute.attribute_id = rep.attribute_id',
                []
            )
            ->join(
                ['entity_type' => $this->resourceConnection->getTableName('eav_entity_type')],
                'entity_type.entity_type_id = rep_attribute.entity_type_id',
                []
            )
            ->where('t.tag IN (?)', $tags)
            ->where('rep_attribute.attribute_code = ?', AddSalesRepAttributes::ATTRIBUTE_REP_EMAIL)
            ->where('entity_type.entity_type_code = ?', Customer::ENTITY)
            ->where("rep.value <> ''")
            ->order('t.entity_id');

        $grouped = array_fill_keys($tags, []);
        $statement = $connection->query($select);
        while ($row = $statement->fetch()) {
            /**
             * @var array{
             *     customer_id: string,
             *     tag: string,
             *     firstname: string|null,
             *     lastname: string|null,
             *     rep_email: string
             * } $row
             */
            $grouped[$row['tag']][$row['rep_email']][] = [
                'name' => trim($row['firstname'] . ' ' . $row['lastname']) . " (#{$row['customer_id']})",
            ];
        }

        return $grouped;
    }

    /**
     * @param array{name: string}[] $inactiveNames
     * @param array{name: string}[] $atRiskNames
     * @param array{name: string}[] $churnRiskNames
     */
    private function sendDigest(
        string $repEmail,
        array $inactiveNames,
        array $atRiskNames,
        array $churnRiskNames
    ): void {
        // has_inactive/has_at_risk/has_churn_risk (not customer_count/at_risk_count/
        // churn_risk_count) drive the template's own {{if}} blocks - Magento's IfDirective
        // evaluates a condition as "empty" via `== ''`, and in PHP 8 an int 0 is NOT loosely
        // equal to '' (0 == '' is false, unlike PHP 7), so {{if customer_count}} with
        // customer_count=0 would render its TRUTHY branch instead of being skipped. A real bool
        // resolves correctly either way (false == '' is true), so the counts stay in their own
        // separate variables purely for display via {{var}}.
        $this->emailSender->send(
            self::XML_PATH_EMAIL_TEMPLATE,
            [
                'customer_count' => count($inactiveNames),
                'customer_names' => $inactiveNames,
                'has_inactive' => $inactiveNames !== [],
                'at_risk_count' => count($atRiskNames),
                'at_risk_customer_names' => $atRiskNames,
                'has_at_risk' => $atRiskNames !== [],
                'churn_risk_count' => count($churnRiskNames),
                'churn_risk_customer_names' => $churnRiskNames,
                'has_churn_risk' => $churnRiskNames !== [],
                'total_count' => count($inactiveNames) + count($atRiskNames) + count($churnRiskNames),
            ],
            $repEmail
        );
    }
}
