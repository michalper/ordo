<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Gdpr;

/**
 * Single source of truth for "every table this module holds that is keyed by customer_id" —
 * previously duplicated independently in CustomerDataEraser::TABLES and
 * CustomerDataExporter::export()'s inline fetch() calls, the exact "quietly goes stale" pattern
 * that already bit SetConsent's channel list once (see that class's own fix history in
 * docs/CHANGELOG.md). A table added to one list but not the other would silently mean either an
 * erasure that misses data (compliance risk) or an export that's incomplete - both now read from
 * here instead.
 *
 * Went stale SIX times now, in exactly the way this doc warns about. First: a follow-up audit
 * found the list was missing ordo_customer_rfm_score, ordo_trigger_outcome_log,
 * ordo_campaign_outcome_log, ordo_push_subscription, ordo_reorder_cycle, ordo_offer and
 * ordo_credit_limit_alert_log. Second (2026-09-17, found during live end-to-end verification of
 * unrelated features): eight more tables had accumulated a customer_id column since without ever
 * being added here - ordo_browse_abandoned_reminder_log, ordo_campaign_attribution,
 * ordo_campaign_scheduled_action, ordo_conversation_message, ordo_customer_clv_score,
 * ordo_price_watch_subscription, ordo_push_send_retry, and ordo_visitor_event. That last one is
 * the most important miss: this class used to document ordo_visitor_event as deliberately
 * excluded because it was "keyed by visitor_id, an anonymous browser-cookie identifier this
 * module never links back to a customer_id" - true when that reasoning was written, but
 * Observer\StitchVisitorIdentity has since added a nullable customer_id column to that exact
 * table (set once identity stitching links a visitor to a logged-in customer), silently making
 * that reasoning wrong: a customer's browsing history, once linked to their account, was neither
 * erased nor exported by a GDPR request. Third (2026-11-07, security review): ordo_review_request_log
 * and ordo_referral_code both carry a non-nullable customer_id and had neither ever been added
 * here. Fourth (2026-11-07, full-module review): ordo_customer_inactive_trigger_claim (added by
 * the customer_inactive campaign trigger feature) carries a non-nullable customer_id and had
 * never been added either. Fifth (2026-11-23, full-repo audit): ordo_wishlist_abandoned_reminder_log,
 * ordo_stalled_payment_reminder_log and ordo_loyalty_points_ledger each carry a non-nullable
 * customer_id and had never been added either. Sixth (2026-11-24, security review):
 * ordo_segment_bulk_action_claim carries a non-nullable customer_id and had never been added
 * either, despite its own sibling claim tables (ordo_customer_anniversary_trigger_claim,
 * ordo_segment_blast_trigger_claim, ordo_customer_inactive_trigger_claim) all being here already.
 *
 * Test\Unit\Model\Gdpr\CustomerDataTableProviderTest's own
 * testTablesToExportKeysCoversEveryCustomerIdBearingTable() now parses etc/db_schema.xml directly
 * and fails if a table with a customer_id column is missing from this list - added specifically
 * so a seventh recurrence fails CI instead of needing another audit to catch it.
 */
class CustomerDataTableProvider
{
    /**
     * Where a customer's refusals are stored. No row means "may be messaged", so erasing one would
     * sign the customer up again: Model\Gdpr\CustomerDataEraser leaves the refusals (docs/adr/0158).
     */
    public const array OPT_OUT_TABLES = ['ordo_customer_consent', 'ordo_customer_consent_topic'];

    /**
     * Table name => export payload key. Order is preserved in both the eraser's per-table result
     * map and the exporter's payload, matching what each already produced before this extraction.
     *
     * @var array<string, string>
     */
    private const array TABLES_TO_EXPORT_KEYS = [
        'ordo_customer_consent' => 'consent',
        'ordo_customer_consent_topic' => 'consent_topic',
        'ordo_customer_consent_log' => 'consent_history',
        'ordo_customer_tag' => 'tags',
        'ordo_customer_score' => 'score',
        'ordo_customer_demographic_score' => 'demographic_score',
        'ordo_notification' => 'notifications',
        'ordo_survey_prompt' => 'survey_responses',
        'ordo_pending_popup' => 'pending_popups',
        'ordo_message_log' => 'message_log',
        'ordo_customer_rfm_score' => 'rfm_score',
        'ordo_trigger_outcome_log' => 'trigger_outcome_log',
        'ordo_campaign_outcome_log' => 'campaign_outcome_log',
        'ordo_push_subscription' => 'push_subscriptions',
        'ordo_reorder_cycle' => 'reorder_cycles',
        'ordo_offer' => 'offers',
        'ordo_credit_limit_alert_log' => 'credit_limit_alert_log',
        'ordo_browse_abandoned_reminder_log' => 'browse_abandoned_reminder_log',
        'ordo_campaign_attribution' => 'campaign_attribution',
        'ordo_campaign_scheduled_action' => 'campaign_scheduled_action',
        'ordo_conversation_message' => 'conversation_messages',
        'ordo_customer_clv_score' => 'clv_score',
        'ordo_price_watch_subscription' => 'price_watch_subscriptions',
        'ordo_push_send_retry' => 'push_send_retry',
        'ordo_visitor_event' => 'visitor_events',
        'ordo_review_request_log' => 'review_request_log',
        'ordo_referral_code' => 'referral_code',
        'ordo_customer_inactive_trigger_claim' => 'customer_inactive_trigger_claim',
        'ordo_customer_anniversary_trigger_claim' => 'customer_anniversary_trigger_claim',
        'ordo_segment_blast_trigger_claim' => 'segment_blast_trigger_claim',
        'ordo_segment_bulk_action_claim' => 'segment_bulk_action_claim',
        'ordo_segment_member' => 'segment_membership',
        'ordo_wishlist_abandoned_reminder_log' => 'wishlist_abandoned_reminder_log',
        'ordo_stalled_payment_reminder_log' => 'stalled_payment_reminder_log',
        'ordo_loyalty_points_ledger' => 'loyalty_points_ledger',
        'ordo_loyalty_points_expiring_reminder_log' => 'loyalty_points_expiring_reminder_log',
        'ordo_coupon_expiry' => 'coupon_expiry',
    ];

    /**
     * Campaign results. They hold ids and amounts only, so once the customer is deleted in Magento
     * they point at nobody, and they stay so that past results don't change (docs/adr/0166).
     */
    public const array RESULT_TABLES = [
        'ordo_trigger_outcome_log',
        'ordo_campaign_outcome_log',
        'ordo_campaign_attribution',
    ];

    /** Tables whose primary key is not entity_id. */
    private const array ID_COLUMNS = [
        'ordo_customer_score' => 'customer_id',
        'ordo_customer_demographic_score' => 'customer_id',
        'ordo_customer_rfm_score' => 'customer_id',
        'ordo_customer_clv_score' => 'customer_id',
        'ordo_segment_member' => 'customer_id',
        'ordo_coupon_expiry' => 'coupon_id',
    ];

    /**
     * Referrals join two customers, so they have no customer_id column of their own: who shared the
     * code and who signed up with it. A row is erased when either of them is.
     */
    public const string REFERRAL_TABLE = 'ordo_referral';

    /**
     * What each side gets in an export. The one who shared the code doesn't get the IP address (or
     * the id) of the person who used it.
     *
     * @var array<string, list<string>> customer column => exported columns
     */
    public const array REFERRAL_EXPORT_COLUMNS = [
        'referred_customer_id' => ['status', 'signup_ip', 'created_at', 'converted_at'],
        'referrer_customer_id' => ['status', 'created_at', 'converted_at'],
    ];

    /**
     * @return string[]
     */
    public function getTables(): array
    {
        return array_keys(self::TABLES_TO_EXPORT_KEYS);
    }

    /**
     * What goes when the customer is deleted in Magento. Unlike an erasure, this includes what they
     * refused: there is nobody left to message.
     *
     * @return array<string, string> table name => column to pick the rows by
     */
    public function getTablesToCleanAfterDeletion(): array
    {
        $tables = [];
        foreach (array_diff($this->getTables(), self::RESULT_TABLES) as $table) {
            $tables[$table] = self::ID_COLUMNS[$table] ?? 'entity_id';
        }

        return $tables;
    }

    /**
     * @return array<string, string> table name => export payload key
     */
    public function getExportKeysByTable(): array
    {
        return self::TABLES_TO_EXPORT_KEYS;
    }
}
