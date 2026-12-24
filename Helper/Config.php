<?php
declare(strict_types=1);

namespace Ordo\Automation\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Ordo\Automation\Model\Config\Source\AbandonedCartFallbackChannel;
use Ordo\Automation\Model\Config\Source\AbTestDecisionMetric;
use Ordo\Automation\Model\Config\Source\CookieConsentMode;

class Config
{
    private const string XML_PATH_REORDER_ENABLED = 'ordo_automation/reorder/enabled';
    private const string XML_PATH_REORDER_MIN_ORDERS = 'ordo_automation/reorder/min_orders';
    private const string XML_PATH_REORDER_LEAD_DAYS = 'ordo_automation/reorder/lead_days';
    private const string XML_PATH_REORDER_MAX_AGE_DAYS = 'ordo_automation/reorder/max_age_days';
    private const string XML_PATH_REORDER_AT_RISK_DRIFT_RATIO = 'ordo_automation/reorder/at_risk_drift_ratio';

    private const string XML_PATH_HEALTH_ADMIN_WARNING = 'ordo_automation/health/admin_warning';
    private const string XML_PATH_SCHEDULED_ACTION_RETENTION_DAYS
        = 'ordo_automation/health/scheduled_action_retention_days';
    private const string XML_PATH_REMINDER_LOG_RETENTION_DAYS
        = 'ordo_automation/health/reminder_log_retention_days';
    private const string XML_PATH_OWNER_SUMMARY_ENABLED = 'ordo_automation/owner_summary/enabled';
    private const string XML_PATH_OWNER_SUMMARY_RECIPIENT = 'ordo_automation/owner_summary/recipient';
    private const string XML_PATH_GENERAL_CONTACT_EMAIL = 'trans_email/ident_general/email';
    private const string XML_PATH_CART_ENABLED = 'ordo_automation/abandoned_cart/enabled';
    private const string XML_PATH_CART_DELAY_MINUTES = 'ordo_automation/abandoned_cart/delay_minutes';
    private const string XML_PATH_CART_MIN_SUBTOTAL = 'ordo_automation/abandoned_cart/min_subtotal';
    private const string XML_PATH_CART_MAX_REMINDERS = 'ordo_automation/abandoned_cart/max_reminders';
    private const string XML_PATH_CART_MAX_AGE_DAYS = 'ordo_automation/abandoned_cart/max_age_days';
    private const string XML_PATH_CART_FALLBACK_ENABLED = 'ordo_automation/abandoned_cart/fallback_enabled';
    private const string XML_PATH_CART_FALLBACK_DELAY_HOURS = 'ordo_automation/abandoned_cart/fallback_delay_hours';
    private const string XML_PATH_CART_FALLBACK_CHANNEL = 'ordo_automation/abandoned_cart/fallback_channel';
    private const string XML_PATH_CART_FALLBACK_WHATSAPP_TEMPLATE_ID
        = 'ordo_automation/abandoned_cart/fallback_whatsapp_template_id';

    private const string XML_PATH_BROWSE_ABANDONMENT_ENABLED = 'ordo_automation/browse_abandonment/enabled';
    private const string XML_PATH_BROWSE_ABANDONMENT_DELAY_MINUTES
        = 'ordo_automation/browse_abandonment/delay_minutes';
    private const string XML_PATH_BROWSE_ABANDONMENT_MAX_REMINDERS
        = 'ordo_automation/browse_abandonment/max_reminders';

    private const string XML_PATH_CHECKOUT_ABANDONMENT_ENABLED = 'ordo_automation/checkout_abandonment/enabled';
    private const string XML_PATH_CHECKOUT_ABANDONMENT_DELAY_MINUTES
        = 'ordo_automation/checkout_abandonment/delay_minutes';
    private const string XML_PATH_CHECKOUT_ABANDONMENT_MIN_SUBTOTAL
        = 'ordo_automation/checkout_abandonment/min_subtotal';
    private const string XML_PATH_CHECKOUT_ABANDONMENT_MAX_REMINDERS
        = 'ordo_automation/checkout_abandonment/max_reminders';
    private const string XML_PATH_CHECKOUT_ABANDONMENT_MAX_AGE_DAYS
        = 'ordo_automation/checkout_abandonment/max_age_days';

    private const string XML_PATH_WISHLIST_ABANDONMENT_ENABLED = 'ordo_automation/wishlist_abandonment/enabled';
    private const string XML_PATH_WISHLIST_ABANDONMENT_DELAY_DAYS
        = 'ordo_automation/wishlist_abandonment/delay_days';
    private const string XML_PATH_WISHLIST_ABANDONMENT_MAX_REMINDERS
        = 'ordo_automation/wishlist_abandonment/max_reminders';
    private const string XML_PATH_WISHLIST_ABANDONMENT_MAX_AGE_DAYS
        = 'ordo_automation/wishlist_abandonment/max_age_days';

    private const string XML_PATH_REVIEW_REQUEST_ENABLED = 'ordo_automation/review_request/enabled';
    private const string XML_PATH_REVIEW_REQUEST_DELAY_DAYS = 'ordo_automation/review_request/delay_days';
    private const string XML_PATH_REVIEW_REQUEST_MAX_AGE_DAYS = 'ordo_automation/review_request/max_age_days';
    private const string XML_PATH_REFERRAL_ENABLED = 'ordo_automation/referral/enabled';
    private const string XML_PATH_LOYALTY_POINTS_ENABLED = 'ordo_automation/loyalty_points/enabled';
    private const string XML_PATH_LOYALTY_POINTS_PER_DOLLAR = 'ordo_automation/loyalty_points/points_per_dollar';
    private const string XML_PATH_LOYALTY_POINTS_REDEMPTION_COST
        = 'ordo_automation/loyalty_points/redemption_cost';
    private const string XML_PATH_LOYALTY_POINTS_REDEMPTION_RULE_ID
        = 'ordo_automation/loyalty_points/redemption_rule_id';
    private const string XML_PATH_LOYALTY_POINTS_EXPIRY_DAYS = 'ordo_automation/loyalty_points/expiry_days';
    private const string XML_PATH_COUPON_EXPIRY_REMINDER_DAYS_BEFORE
        = 'ordo_automation/coupon_expiry/reminder_days_before';

    private const string XML_PATH_LOYALTY_POINTS_EXPIRY_WARNING_DAYS
        = 'ordo_automation/loyalty_points/expiry_warning_days';
    private const string XML_PATH_LOYALTY_MILESTONES_ENABLED = 'ordo_automation/loyalty_milestones/enabled';

    private const string XML_PATH_WALLET_PASS_ENABLED = 'ordo_automation/loyalty_wallet_pass/enabled';
    private const string XML_PATH_WALLET_PASS_GOOGLE_ISSUER_ID
        = 'ordo_automation/loyalty_wallet_pass/google_issuer_id';
    private const string XML_PATH_WALLET_PASS_GOOGLE_CLASS_ID
        = 'ordo_automation/loyalty_wallet_pass/google_class_id';
    private const string XML_PATH_WALLET_PASS_GOOGLE_SERVICE_ACCOUNT_EMAIL
        = 'ordo_automation/loyalty_wallet_pass/google_service_account_email';
    private const string XML_PATH_WALLET_PASS_GOOGLE_PRIVATE_KEY
        = 'ordo_automation/loyalty_wallet_pass/google_private_key';

    private const string XML_PATH_OFFER_ENABLED = 'ordo_automation/offer/enabled';
    private const string XML_PATH_OFFER_LEAD_DAYS = 'ordo_automation/offer/lead_days';
    private const string XML_PATH_STALLED_PAYMENT_ENABLED = 'ordo_automation/stalled_payment/enabled';
    private const string XML_PATH_STALLED_PAYMENT_LEAD_HOURS = 'ordo_automation/stalled_payment/lead_hours';
    private const string XML_PATH_STALLED_PAYMENT_MAX_AGE_DAYS = 'ordo_automation/stalled_payment/max_age_days';
    private const string XML_PATH_OFFER_MAX_SELF_EXTENSIONS = 'ordo_automation/offer/max_self_extensions';
    private const string XML_PATH_OFFER_SELF_EXTENSION_DAYS = 'ordo_automation/offer/self_extension_days';

    private const string XML_PATH_CREDIT_ENABLED = 'ordo_b2b/credit_limit/enabled';
    private const string XML_PATH_CREDIT_WARNING_THRESHOLD = 'ordo_b2b/credit_limit/warning_threshold_percent';
    private const string XML_PATH_CREDIT_COOLDOWN_DAYS = 'ordo_b2b/credit_limit/cooldown_days';
    private const string XML_PATH_CREDIT_BLOCK_CHECKOUT_ENABLED = 'ordo_b2b/credit_limit/block_checkout_enabled';
    private const string XML_PATH_CREDIT_PAYMENT_METHODS = 'ordo_b2b/credit_limit/payment_methods';

    private const string XML_PATH_LIFECYCLE_ENABLED = 'ordo_automation/lifecycle/enabled';
    private const string XML_PATH_LIFECYCLE_WIN_BACK_INACTIVE_DAYS = 'ordo_automation/lifecycle/win_back_inactive_days';

    private const string XML_PATH_CUSTOMER_INACTIVE_TRIGGER_ENABLED =
        'ordo_automation/customer_inactive_trigger/enabled';
    private const string XML_PATH_CUSTOMER_INACTIVE_TRIGGER_REFIRE_COOLDOWN_DAYS =
        'ordo_automation/customer_inactive_trigger/refire_cooldown_days';

    private const string XML_PATH_CUSTOMER_ANNIVERSARY_TRIGGER_ENABLED =
        'ordo_automation/customer_anniversary_trigger/enabled';
    private const string XML_PATH_GUEST_CAMPAIGNS_ENABLED = 'ordo_automation/guest_campaigns/enabled';

    private const string XML_PATH_SEGMENT_BLAST_TRIGGER_ENABLED =
        'ordo_automation/segment_blast_trigger/enabled';

    private const string XML_PATH_CLV_PROJECTION_YEARS = 'ordo_scoring/clv/projection_years';
    private const string XML_PATH_CLV_MIN_TENURE_MONTHS = 'ordo_scoring/clv/min_tenure_months';
    private const string XML_PATH_CHURN_RISK_DIGEST_ENABLED = 'ordo_scoring/churn_risk/digest_enabled';
    private const string XML_PATH_CHURN_RISK_AT_RISK_RATIO = 'ordo_scoring/churn_risk/at_risk_ratio';

    private const string XML_PATH_APPROVAL_ENABLED = 'ordo_b2b/order_approval/enabled';
    private const string XML_PATH_APPROVAL_ESCALATION_DAYS = 'ordo_b2b/order_approval/escalation_days';
    private const string XML_PATH_APPROVAL_ESCALATION_MAX_REMINDERS_PER_TIER
        = 'ordo_b2b/order_approval/escalation_max_reminders_per_tier';
    private const string XML_PATH_APPROVAL_ESCALATION_CHAIN_EMAILS
        = 'ordo_b2b/order_approval/escalation_chain_emails';

    private const string XML_PATH_SALES_REP_DIGEST_ENABLED = 'ordo_b2b/sales_rep/digest_enabled';

    private const string XML_PATH_TRACKING_ENABLED = 'ordo_tracking/tracking/enabled';
    private const string XML_PATH_TRACKING_COOKIE_CONSENT = 'ordo_tracking/tracking/cookie_consent';
    private const string XML_PATH_TRACKING_COOKIE_CONSENT_NAME = 'ordo_tracking/tracking/cookie_consent_name';
    private const string XML_PATH_TRACKING_COOKIE_CONSENT_TEXT = 'ordo_tracking/tracking/cookie_consent_text';
    private const string XML_PATH_TRACKING_RETENTION_DAYS = 'ordo_tracking/tracking/retention_days';
    private const string XML_PATH_VISITOR_TAG_RETENTION_DAYS = 'ordo_tracking/tracking/visitor_tag_retention_days';
    private const string XML_PATH_CAMPAIGN_OUTCOME_RETENTION_DAYS
        = 'ordo_automation/health/campaign_outcome_retention_days';
    private const string XML_PATH_TRACKING_VIEW_THRESHOLD = 'ordo_tracking/tracking/view_threshold';
    private const string XML_PATH_TRACKING_CLICK_THRESHOLD = 'ordo_tracking/tracking/click_threshold';
    private const string XML_PATH_TRACKING_GTM_BRIDGE_ENABLED = 'ordo_tracking/tracking/gtm_bridge_enabled';
    private const string XML_PATH_TRACKING_EXIT_INTENT_ENABLED = 'ordo_tracking/tracking/exit_intent_enabled';
    private const string XML_PATH_TRACKING_SOCIAL_PROOF_ENABLED = 'ordo_tracking/tracking/social_proof_enabled';
    private const string XML_PATH_TRACKING_SOCIAL_PROOF_MINIMUM_VIEWS
        = 'ordo_tracking/tracking/social_proof_minimum_views';
    private const string XML_PATH_TRACKING_SOCIAL_PROOF_MESSAGE_TEMPLATE
        = 'ordo_tracking/tracking/social_proof_message_template';
    private const string XML_PATH_TRACKING_LOW_STOCK_ENABLED = 'ordo_tracking/tracking/low_stock_enabled';
    private const string XML_PATH_TRACKING_LOW_STOCK_THRESHOLD = 'ordo_tracking/tracking/low_stock_threshold';
    private const string XML_PATH_TRACKING_LOW_STOCK_MESSAGE_TEMPLATE
        = 'ordo_tracking/tracking/low_stock_message_template';
    private const string XML_PATH_TRACKING_EMAIL_CAPTURE_ENABLED = 'ordo_tracking/tracking/email_capture_enabled';
    private const string XML_PATH_TRACKING_EMAIL_CAPTURE_DELAY_SECONDS
        = 'ordo_tracking/tracking/email_capture_delay_seconds';
    private const string XML_PATH_TRACKING_EMAIL_CAPTURE_HEADLINE
        = 'ordo_tracking/tracking/email_capture_headline';
    private const string XML_PATH_TRACKING_EMAIL_CAPTURE_BODY = 'ordo_tracking/tracking/email_capture_body';
    private const string XML_PATH_TRACKING_EMAIL_CAPTURE_CTA_LABEL
        = 'ordo_tracking/tracking/email_capture_cta_label';
    private const string XML_PATH_TRACKING_CROSS_SELL_ENABLED = 'ordo_tracking/tracking/cross_sell_enabled';
    private const string XML_PATH_TRACKING_CROSS_SELL_ITEM_COUNT
        = 'ordo_tracking/tracking/cross_sell_item_count';
    private const string XML_PATH_TRACKING_CHANNEL_CONSENT_CAPTURE_ENABLED
        = 'ordo_tracking/tracking/channel_consent_capture_enabled';

    private const string XML_PATH_POPUP_ENABLED = 'ordo_tracking/tracking/popup_enabled';
    private const string XML_PATH_POPUP_POLL_INTERVAL_SECONDS = 'ordo_tracking/tracking/popup_poll_interval_seconds';
    private const string XML_PATH_POPUP_FREQUENCY_CAP_HOURS = 'ordo_tracking/tracking/popup_frequency_cap_hours';
    private const string XML_PATH_POPUP_MAX_AGE_DAYS = 'ordo_tracking/tracking/popup_max_age_days';
    private const string XML_PATH_NOTIFICATION_ENABLED = 'ordo_tracking/tracking/notification_enabled';
    private const string XML_PATH_NOTIFICATION_POLL_INTERVAL_SECONDS
        = 'ordo_tracking/tracking/notification_poll_interval_seconds';
    private const string XML_PATH_NPS_SURVEY_ENABLED = 'ordo_tracking/tracking/nps_survey_enabled';
    private const string XML_PATH_NPS_SURVEY_POLL_INTERVAL_SECONDS
        = 'ordo_tracking/tracking/nps_survey_poll_interval_seconds';

    private const string XML_PATH_ANOMALY_ALERTS_ENABLED = 'ordo_automation/anomaly_alerts/enabled';
    private const string XML_PATH_ANOMALY_LOOKBACK_DAYS = 'ordo_automation/anomaly_alerts/lookback_days';
    private const string XML_PATH_ANOMALY_MIN_SAMPLE_SIZE = 'ordo_automation/anomaly_alerts/min_sample_size';
    private const string XML_PATH_ANOMALY_REVENUE_DROP_THRESHOLD_PERCENT
        = 'ordo_automation/anomaly_alerts/revenue_drop_threshold_percent';
    private const string XML_PATH_ANOMALY_CONVERSION_OUTLIER_THRESHOLD_PERCENT
        = 'ordo_automation/anomaly_alerts/conversion_outlier_threshold_percent';
    private const string XML_PATH_ANOMALY_ALERT_COOLDOWN_DAYS = 'ordo_automation/anomaly_alerts/cooldown_days';

    private const string XML_PATH_FREE_GIFT_ENABLED = 'ordo_automation/free_gift/enabled';

    private const string XML_PATH_LEAD_SCORING_ENABLED = 'ordo_scoring/lead_scoring/enabled';
    private const string XML_PATH_LEAD_SCORING_THRESHOLD = 'ordo_scoring/lead_scoring/score_threshold';
    private const string XML_PATH_LOYALTY_SILVER_THRESHOLD = 'ordo_scoring/lead_scoring/loyalty_silver_threshold';
    private const string XML_PATH_LOYALTY_GOLD_THRESHOLD = 'ordo_scoring/lead_scoring/loyalty_gold_threshold';

    private const string XML_PATH_LEAD_ROUTING_ENABLED = 'ordo_b2b/lead_routing/enabled';

    private const string XML_PATH_SMS_ENABLED = 'ordo_channels/sms/enabled';
    private const string XML_PATH_SMS_TWILIO_ACCOUNT_SID = 'ordo_channels/sms/twilio_account_sid';
    private const string XML_PATH_SMS_TWILIO_AUTH_TOKEN = 'ordo_channels/sms/twilio_auth_token';
    private const string XML_PATH_SMS_TWILIO_API_KEY_SID = 'ordo_channels/sms/twilio_api_key_sid';
    private const string XML_PATH_SMS_TWILIO_API_KEY_SECRET = 'ordo_channels/sms/twilio_api_key_secret';
    private const string XML_PATH_SMS_TWILIO_FROM_NUMBER = 'ordo_channels/sms/twilio_from_number';
    private const string XML_PATH_SMS_TWILIO_MAX_PER_SECOND = 'ordo_channels/sms/twilio_max_requests_per_second';
    private const string XML_PATH_RCS_ENABLED = 'ordo_channels/rcs/enabled';
    private const string XML_PATH_RCS_TWILIO_MESSAGING_SERVICE_SID
        = 'ordo_channels/rcs/twilio_messaging_service_sid';
    private const string XML_PATH_RCS_TWILIO_MAX_PER_SECOND = 'ordo_channels/rcs/twilio_max_requests_per_second';

    private const string XML_PATH_DATA_MANAGER_CLIENT_ID
        = 'ordo_integrations/ad_audience_sync/data_manager_client_id';
    private const string XML_PATH_DATA_MANAGER_CLIENT_SECRET
        = 'ordo_integrations/ad_audience_sync/data_manager_client_secret';
    private const string XML_PATH_DATA_MANAGER_REFRESH_TOKEN
        = 'ordo_integrations/ad_audience_sync/data_manager_refresh_token';
    private const string XML_PATH_GOOGLE_ADS_ACCOUNT_ID
        = 'ordo_integrations/ad_audience_sync/google_ads_account_id';
    private const string XML_PATH_META_ACCESS_TOKEN = 'ordo_integrations/ad_audience_sync/meta_access_token';
    private const string XML_PATH_META_AD_ACCOUNT_ID = 'ordo_integrations/ad_audience_sync/meta_ad_account_id';
    private const string XML_PATH_TIKTOK_ACCESS_TOKEN = 'ordo_integrations/ad_audience_sync/tiktok_access_token';
    private const string XML_PATH_TIKTOK_ADVERTISER_ID
        = 'ordo_integrations/ad_audience_sync/tiktok_advertiser_id';

    private const string XML_PATH_GA4_ENABLED = 'ordo_integrations/conversion_tracking/ga4_enabled';
    private const string XML_PATH_GA4_MEASUREMENT_ID
        = 'ordo_integrations/conversion_tracking/ga4_measurement_id';
    private const string XML_PATH_GA4_API_SECRET = 'ordo_integrations/conversion_tracking/ga4_api_secret';
    private const string XML_PATH_META_CAPI_ENABLED = 'ordo_integrations/conversion_tracking/meta_capi_enabled';
    private const string XML_PATH_META_CAPI_PIXEL_ID
        = 'ordo_integrations/conversion_tracking/meta_capi_pixel_id';
    private const string XML_PATH_META_CAPI_ACCESS_TOKEN
        = 'ordo_integrations/conversion_tracking/meta_capi_access_token';

    private const string XML_PATH_SHOPPING_FEED_ENABLED = 'ordo_integrations/shopping_feed/enabled';
    private const string XML_PATH_SHOPPING_FEED_TITLE = 'ordo_integrations/shopping_feed/title';
    private const string XML_PATH_SHOPPING_FEED_DESCRIPTION = 'ordo_integrations/shopping_feed/description';

    private const string XML_PATH_META_CATALOG_FEED_ENABLED = 'ordo_integrations/meta_catalog_feed/enabled';
    private const string XML_PATH_META_CATALOG_FEED_DEFAULT_BRAND
        = 'ordo_integrations/meta_catalog_feed/default_brand';

    private const string XML_PATH_AI_AGENT_ENABLED = 'ordo_integrations/ai_agent/enabled';
    private const string XML_PATH_AI_AGENT_NAME = 'ordo_integrations/ai_agent/name';
    private const string XML_PATH_AI_AGENT_DESCRIPTION = 'ordo_integrations/ai_agent/description';
    private const string XML_PATH_AI_AGENT_CONTACT_EMAIL = 'ordo_integrations/ai_agent/contact_email';
    private const string XML_PATH_AI_AGENT_RATE_LIMIT_PER_MINUTE
        = 'ordo_integrations/ai_agent/rate_limit_per_minute';
    private const string XML_PATH_AI_AGENT_ESTIMATED_DELIVERY_DAYS
        = 'ordo_integrations/ai_agent/estimated_delivery_days';

    private const string XML_PATH_EMAIL_ENABLED = 'ordo_channels/email/enabled';
    private const string XML_PATH_NEWSLETTER_CONSENT = 'ordo_channels/email/newsletter_consent';
    private const string XML_PATH_SEND_TEST_MODE_ENABLED = 'ordo_channels/test_mode/enabled';
    private const string XML_PATH_SEND_TEST_MODE_EMAIL_RECIPIENT = 'ordo_channels/test_mode/email_recipient';

    private const string XML_PATH_EMAIL_TEMPLATE_VERSIONING_ENABLED
        = 'ordo_channels/email_template_versioning/enabled';

    private const string XML_PATH_EMAIL_OWN_TRACKING = 'ordo_channels/email/own_tracking';
    private const string XML_PATH_EMAIL_SENDGRID_WEBHOOK_VERIFICATION_KEY
        = 'ordo_channels/email/sendgrid_webhook_verification_key';

    private const string XML_PATH_WHATSAPP_ENABLED = 'ordo_channels/whatsapp/enabled';
    private const string XML_PATH_WHATSAPP_ACCESS_TOKEN = 'ordo_channels/whatsapp/access_token';
    private const string XML_PATH_WHATSAPP_PHONE_NUMBER_ID = 'ordo_channels/whatsapp/phone_number_id';
    private const string XML_PATH_WHATSAPP_BUSINESS_ACCOUNT_ID = 'ordo_channels/whatsapp/business_account_id';
    private const string XML_PATH_WHATSAPP_APP_SECRET = 'ordo_channels/whatsapp/app_secret';
    private const string XML_PATH_WHATSAPP_WEBHOOK_VERIFY_TOKEN = 'ordo_channels/whatsapp/webhook_verify_token';
    private const string XML_PATH_WHATSAPP_MAX_PER_SECOND = 'ordo_channels/whatsapp/max_requests_per_second';

    private const string XML_PATH_AI_ENABLED = 'ordo_tracking/ai/enabled';
    private const string XML_PATH_AI_OLLAMA_BASE_URL = 'ordo_tracking/ai/ollama_base_url';
    private const string XML_PATH_AI_OLLAMA_MODEL = 'ordo_tracking/ai/ollama_model';
    private const string XML_PATH_AI_MAX_PER_SECOND = 'ordo_tracking/ai/max_requests_per_second';

    private const string XML_PATH_WEBHOOK_ENABLED = 'ordo_channels/webhook/enabled';
    private const string XML_PATH_WEBHOOK_OUTBOUND_URL = 'ordo_channels/webhook/outbound_url';
    private const string XML_PATH_WEBHOOK_OUTBOUND_SECRET = 'ordo_channels/webhook/outbound_secret';
    private const string XML_PATH_WEBHOOK_INBOUND_SECRET = 'ordo_channels/webhook/inbound_secret';
    private const string XML_PATH_WEBHOOK_MAX_PER_SECOND = 'ordo_channels/webhook/max_requests_per_second';

    private const string XML_PATH_PUSH_ENABLED = 'ordo_channels/push/enabled';
    private const string XML_PATH_PUSH_VAPID_PUBLIC_KEY = 'ordo_channels/push/vapid_public_key';
    private const string XML_PATH_PUSH_VAPID_PRIVATE_KEY = 'ordo_channels/push/vapid_private_key';
    private const string XML_PATH_PUSH_VAPID_SUBJECT = 'ordo_channels/push/vapid_subject';
    private const string XML_PATH_PUSH_MAX_PER_SECOND = 'ordo_channels/push/max_requests_per_second';

    private const string XML_PATH_PRICE_WATCH_ENABLED = 'ordo_automation/price_watch/enabled';
    private const string XML_PATH_PRICE_WATCH_SCAN_BATCH_SIZE = 'ordo_automation/price_watch/scan_batch_size';

    private const string XML_PATH_ATTRIBUTION_WINDOW_DAYS = 'ordo_scoring/attribution/window_days';

    private const string XML_PATH_AB_TEST_AUTO_WINNER_ENABLED = 'ordo_scoring/ab_test/auto_winner_enabled';
    private const string XML_PATH_AB_TEST_MIN_SAMPLE_SIZE = 'ordo_scoring/ab_test/min_sample_size';
    private const string XML_PATH_AB_TEST_DECISION_METRIC = 'ordo_scoring/ab_test/decision_metric';

    private const string XML_PATH_FREQUENCY_CAP_ENABLED = 'ordo_channels/frequency_cap/enabled';
    private const string XML_PATH_FREQUENCY_CAP_MAX_MESSAGES = 'ordo_channels/frequency_cap/max_messages';
    private const string XML_PATH_FREQUENCY_CAP_WINDOW_HOURS = 'ordo_channels/frequency_cap/window_hours';
    private const string XML_PATH_QUIET_HOURS_ENABLED = 'ordo_channels/quiet_hours/enabled';
    private const string XML_PATH_QUIET_HOURS_START_HOUR = 'ordo_channels/quiet_hours/start_hour';
    private const string XML_PATH_QUIET_HOURS_END_HOUR = 'ordo_channels/quiet_hours/end_hour';

    private const string XML_PATH_MESSAGE_LOG_RETENTION_DAYS = 'ordo_channels/message_log/retention_days';
    private const string XML_PATH_EXHAUSTED_RETRY_RETENTION_DAYS
        = 'ordo_automation/health/exhausted_retry_retention_days';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Every `type="obscure"` field in system.xml is encrypted at rest (via
     * Magento\Config\Model\Config\Backend\Encrypted::beforeSave()) — but that backend model only
     * decrypts when its own Value object is loaded (i.e. the admin config edit form), NOT when
     * read at runtime through ScopeConfigInterface::getValue(), which returns the raw encrypted
     * string. Every obscure-field getter in this class routes through here instead of a bare
     * getValue() call, or it silently hands callers ciphertext instead of the real secret — found
     * the hard way: this shipped for months with every webhook signature check and every
     * third-party API call (Twilio, Google Ads, Meta, SendGrid) actually authenticating with
     * ciphertext, never the real credential.
     */
    private function decryptedConfig(string $path, ?int $storeId): string
    {
        $value = (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);

        return $value === '' ? '' : $this->encryptor->decrypt($value);
    }

    private function trimmedConfig(string $path, ?int $storeId): string
    {
        $value = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Every int-valued setting in this class goes through here instead of `?: $default` —
     * `?:` treats a deliberately-set `0` the same as "not configured" and silently falls back
     * to the default, which is wrong for any setting where 0 is a meaningful value (e.g.
     * "retention_days = 0" meaning "keep nothing"). Found the hard way: see
     * VERIFICATION.md #19.
     */
    private function intConfig(string $path, int $default, ?int $storeId): int
    {
        $value = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);

        return $value !== null && $value !== '' ? (int) $value : $default;
    }

    public function isReorderReminderEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_REORDER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getReorderMinOrders(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_REORDER_MIN_ORDERS, 3, $storeId);
    }

    public function getReorderLeadDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_REORDER_LEAD_DAYS, 2, $storeId);
    }

    /**
     * A customer whose next order was expected longer ago than this gets no reminder, so turning
     * the feature on doesn't write about products nobody has bought for a year. 0 = no limit.
     */
    public function getReorderMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_REORDER_MAX_AGE_DAYS, 30, $storeId));
    }

    /**
     * The drift ratio (elapsed days since last order / the customer's own historical average
     * interval) at or above which Cron\TagReorderCycleAtRiskCustomers tags a customer "at risk"
     * for the sales-rep digest. Default 0.75 - a customer already three-quarters of the way
     * through their own normal cadence, before Cron\SendReorderReminders would even consider
     * them "due" (that fires around 1.0, adjusted by lead_days). This is a separate, standing
     * threshold from the segment condition's own per-segment "ratio_at_least" param - an admin
     * building a segment picks their own threshold there; this one only governs what the
     * always-on digest tagging considers noteworthy.
     */
    public function getReorderAtRiskDriftRatio(?int $storeId = null): float
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_REORDER_AT_RISK_DRIFT_RATIO,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== null && $value !== '' ? (float) $value : 0.75;
    }

    /**
     * Installation-wide (default scope): the cron jobs and queue consumers it watches serve
     * every store view at once.
     */
    public function isHealthAdminWarningEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_HEALTH_ADMIN_WARNING);
    }

    /**
     * Days a delayed campaign step is kept after it ran (Cron\PruneScheduledCampaignActions).
     * Installation-wide, at least 1 - a run step is never read again, only a pending one is.
     */
    public function getScheduledActionRetentionDays(): int
    {
        return max(1, $this->intConfig(self::XML_PATH_SCHEDULED_ACTION_RETENTION_DAYS, 90, null));
    }

    /**
     * Days the per-feature "already reminded" logs are kept (Cron\PruneReminderLogs, which keeps
     * them longer where a feature still reads them). Installation-wide, at least 1.
     */
    public function getReminderLogRetentionDays(): int
    {
        return max(1, $this->intConfig(self::XML_PATH_REMINDER_LOG_RETENTION_DAYS, 90, null));
    }

    /**
     * Days a send that never led to an order is kept in ordo_campaign_outcome_log and
     * ordo_trigger_outcome_log (Cron\AbstractPruneOutcomeLog). At least 90: well past the 30-day
     * window in which an order can still be credited to a send, and past the date windows the
     * anomaly alerts and the weekly summary read.
     */
    public function getCampaignOutcomeRetentionDays(): int
    {
        return max(90, $this->intConfig(self::XML_PATH_CAMPAIGN_OUTCOME_RETENTION_DAYS, 365, null));
    }

    public function isOwnerSummaryEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_OWNER_SUMMARY_ENABLED);
    }

    /**
     * Who gets the weekly owner summary: the configured address, or the store's General Contact
     * email when none is set. Empty only when neither is set.
     */
    public function getOwnerSummaryRecipient(): string
    {
        foreach ([self::XML_PATH_OWNER_SUMMARY_RECIPIENT, self::XML_PATH_GENERAL_CONTACT_EMAIL] as $path) {
            $value = $this->scopeConfig->getValue($path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    public function isAbandonedCartEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CART_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAbandonedCartDelayMinutes(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CART_DELAY_MINUTES, 120, $storeId);
    }

    public function getAbandonedCartMinSubtotal(?int $storeId = null): float
    {
        return (float) $this->scopeConfig->getValue(
            self::XML_PATH_CART_MIN_SUBTOTAL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAbandonedCartMaxReminders(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CART_MAX_REMINDERS, 1, $storeId);
    }

    /**
     * Carts abandoned longer ago than this get no reminder, so turning the feature on doesn't
     * email customers about carts they left months ago. 0 = no limit.
     */
    public function getAbandonedCartMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_CART_MAX_AGE_DAYS, 30, $storeId));
    }

    /**
     * Off by default, same "don't silently add a new message channel to a live store" posture as
     * every other opt-in feature in this class.
     */
    public function isAbandonedCartFallbackEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CART_FALLBACK_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How long Cron\SendAbandonedCartFallbackReminders waits after the fixed reminder email was
     * sent, with it still unopened (ordo_message_log_event), before falling back to SMS/WhatsApp.
     */
    public function getAbandonedCartFallbackDelayHours(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CART_FALLBACK_DELAY_HOURS, 24, $storeId);
    }

    /**
     * Model\Config\Source\AbandonedCartFallbackChannel::SMS or ::WHATSAPP - a merchant picks one,
     * not both (see that source model's own docblock for why).
     */
    public function getAbandonedCartFallbackChannel(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_CART_FALLBACK_CHANNEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ) ?: AbandonedCartFallbackChannel::SMS;
    }

    /**
     * Which approved WhatsAppTemplate the fallback sends when the channel above is "whatsapp" -
     * send_whatsapp always sends a template message, never free text (see that action's own
     * docblock), so this can't just be a plain message string the way the SMS fallback is.
     */
    public function getAbandonedCartFallbackWhatsAppTemplateId(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CART_FALLBACK_WHATSAPP_TEMPLATE_ID, 0, $storeId);
    }

    public function isPriceWatchEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PRICE_WATCH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getPriceWatchScanBatchSize(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_PRICE_WATCH_SCAN_BATCH_SIZE, 200, $storeId);
    }

    public function isBrowseAbandonmentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_BROWSE_ABANDONMENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getBrowseAbandonmentDelayMinutes(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_BROWSE_ABANDONMENT_DELAY_MINUTES, 60, $storeId);
    }

    public function getBrowseAbandonmentMaxReminders(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_BROWSE_ABANDONMENT_MAX_REMINDERS, 1, $storeId);
    }

    public function isCheckoutAbandonmentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CHECKOUT_ABANDONMENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getCheckoutAbandonmentDelayMinutes(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CHECKOUT_ABANDONMENT_DELAY_MINUTES, 60, $storeId);
    }

    public function getCheckoutAbandonmentMinSubtotal(?int $storeId = null): float
    {
        return (float) $this->scopeConfig->getValue(
            self::XML_PATH_CHECKOUT_ABANDONMENT_MIN_SUBTOTAL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getCheckoutAbandonmentMaxReminders(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CHECKOUT_ABANDONMENT_MAX_REMINDERS, 1, $storeId);
    }

    /**
     * Carts left longer ago than this (on top of the delay) dispatch no trigger, so turning the
     * feature on doesn't contact customers about carts they left months ago. 0 = no limit.
     */
    public function getCheckoutAbandonmentMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_CHECKOUT_ABANDONMENT_MAX_AGE_DAYS, 30, $storeId));
    }

    public function isWishlistAbandonmentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WISHLIST_ABANDONMENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getWishlistAbandonmentDelayDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_WISHLIST_ABANDONMENT_DELAY_DAYS, 7, $storeId);
    }

    public function getWishlistAbandonmentMaxReminders(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_WISHLIST_ABANDONMENT_MAX_REMINDERS, 1, $storeId);
    }

    /**
     * Wishlist items added longer ago than this (on top of the delay) dispatch no trigger, so
     * turning the feature on doesn't contact customers about items they saved months ago.
     * 0 = no limit.
     */
    public function getWishlistAbandonmentMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_WISHLIST_ABANDONMENT_MAX_AGE_DAYS, 30, $storeId));
    }

    public function isReviewRequestEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_REVIEW_REQUEST_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getReviewRequestDelayDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_REVIEW_REQUEST_DELAY_DAYS, 14, $storeId);
    }

    /**
     * How long after an order became due it still gets a review request - so enabling the feature
     * on a store with years of order history doesn't contact every customer who ever ordered.
     * 0 = no limit.
     */
    public function getReviewRequestMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_REVIEW_REQUEST_MAX_AGE_DAYS, 30, $storeId));
    }

    public function isReferralEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_REFERRAL_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function isLoyaltyPointsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_LOYALTY_POINTS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How many points a customer earns per whole $1 of an order's grand total - see
     * Model\LoyaltyPointsManager::earnForOrder().
     */
    public function getLoyaltyPointsPerDollar(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_POINTS_PER_DOLLAR, 1, $storeId);
    }

    /**
     * How many points Model\LoyaltyPointsManager::redeem() costs for one coupon.
     */
    public function getLoyaltyPointsRedemptionCost(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_POINTS_REDEMPTION_COST, 500, $storeId);
    }

    /**
     * Which cart price rule Model\LoyaltyPointsManager::redeem() generates a coupon against -
     * 0 means redemption isn't configured yet (fails closed, see that method).
     */
    public function getLoyaltyPointsRedemptionRuleId(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_POINTS_REDEMPTION_RULE_ID, 0, $storeId);
    }

    /**
     * 0 means points never expire (the default) - Cron\ExpireLoyaltyPoints no-ops entirely.
     */
    public function getLoyaltyPointsExpiryDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_POINTS_EXPIRY_DAYS, 0, $storeId);
    }

    /**
     * 0 means no warning (the default) - Cron\SendLoyaltyPointsExpiringReminders no-ops
     * entirely, same convention getLoyaltyPointsExpiryDays() itself already uses. Only
     * meaningful when expiry itself is configured (getLoyaltyPointsExpiryDays() > 0) - the cron
     * checks both.
     */
    public function getLoyaltyPointsExpiryWarningDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_POINTS_EXPIRY_WARNING_DAYS, 0, $storeId);
    }

    /**
     * How many days before a time-limited Ordo coupon expires Cron\SendCouponExpiringReminders
     * dispatches the coupon_expiring trigger - 0 turns the reminder off. Default scope only: a
     * coupon isn't tied to a store view.
     */
    public function getCouponExpiryReminderDaysBefore(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_COUPON_EXPIRY_REMINDER_DAYS_BEFORE);

        return is_numeric($value) ? max(0, (int) $value) : 3;
    }

    /**
     * Gates Cron\TagLoyaltyMilestones - tags a customer the moment they cross a fixed order-count
     * or loyalty-tier milestone, independent of whether loyalty points/tiers themselves are in use.
     */
    public function isLoyaltyMilestonesEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_LOYALTY_MILESTONES_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Gates the "Add to Google Wallet" link on the storefront "My Offers" page and the
     * Api\LoyaltyWalletPassManagementInterface REST endpoint - see docs/adr/0062. Independent of
     * the Google Wallet credentials below being configured; Model\Wallet\GoogleWalletPassLinkBuilder
     * checks both.
     */
    public function isWalletPassEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WALLET_PASS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The numeric Issuer ID from the Google Pay &amp; Wallet Console, after completing Google's
     * Loyalty program business verification - the prefix of both the LoyaltyClass and
     * LoyaltyObject ids Model\Wallet\GoogleWalletLoyaltyObjectBuilder builds.
     */
    public function getWalletPassGoogleIssuerId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WALLET_PASS_GOOGLE_ISSUER_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The loyalty class id (without the issuer id prefix) created for this program in the
     * Google Pay &amp; Wallet Console - this module never creates the class itself via the
     * Wallet Objects REST API (see docs/adr/0062).
     */
    public function getWalletPassGoogleClassId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WALLET_PASS_GOOGLE_CLASS_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The "client_email" field from the service account's downloaded JSON key - becomes every
     * "Save to Google Wallet" JWT's `iss` claim.
     */
    public function getWalletPassGoogleServiceAccountEmail(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WALLET_PASS_GOOGLE_SERVICE_ACCOUNT_EMAIL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The "private_key" field (PEM) from the same JSON key - signs every "Add to Google Wallet"
     * JWT (Model\Wallet\GoogleWalletJwtBuilder). Never sent to the browser. Obscure/encrypted,
     * same as getVapidPrivateKey().
     */
    public function getWalletPassGooglePrivateKey(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WALLET_PASS_GOOGLE_PRIVATE_KEY, $storeId);
    }

    public function isOfferReminderEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_OFFER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getOfferLeadDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_OFFER_LEAD_DAYS, 2, $storeId);
    }

    /**
     * Gates Cron\SendStalledPaymentReminders.
     */
    public function isStalledPaymentReminderEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_STALLED_PAYMENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How many hours an order must have sat in Magento's own pending-payment state before
     * Cron\SendStalledPaymentReminders reminds the customer about it. The default has to stay well
     * below 8 hours: that is when Magento itself cancels such orders by default.
     */
    public function getStalledPaymentLeadHours(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_STALLED_PAYMENT_LEAD_HOURS, 4, $storeId);
    }

    /**
     * How long after an order became due it still gets a stalled payment reminder - so enabling
     * the feature on a store with years of old pending-payment orders doesn't email all of them.
     * 0 = no limit.
     */
    public function getStalledPaymentMaxAgeDays(?int $storeId = null): int
    {
        return max(0, $this->intConfig(self::XML_PATH_STALLED_PAYMENT_MAX_AGE_DAYS, 30, $storeId));
    }

    public function getOfferMaxSelfExtensions(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_OFFER_MAX_SELF_EXTENSIONS, 1, $storeId);
    }

    public function getOfferSelfExtensionDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_OFFER_SELF_EXTENSION_DAYS, 7, $storeId);
    }

    public function isCreditLimitAlertEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CREDIT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getCreditLimitWarningThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CREDIT_WARNING_THRESHOLD, 80, $storeId);
    }

    public function getCreditLimitAlertCooldownDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CREDIT_COOLDOWN_DAYS, 7, $storeId);
    }

    public function isCreditLimitCheckoutBlockEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CREDIT_BLOCK_CHECKOUT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * One list for all stores, because a customer has one limit and one used amount across them -
     * see docs/adr/0165.
     *
     * @return string[] payment method codes the credit limit applies to, empty for every method
     */
    public function getCreditLimitPaymentMethods(): array
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_CREDIT_PAYMENT_METHODS);

        return is_string($value) && $value !== '' ? explode(',', $value) : [];
    }

    public function isLifecycleEmailsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_LIFECYCLE_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getWinBackInactiveDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LIFECYCLE_WIN_BACK_INACTIVE_DAYS, 90, $storeId);
    }

    public function isCustomerInactiveTriggerEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CUSTOMER_INACTIVE_TRIGGER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getCustomerInactiveRefireCooldownDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CUSTOMER_INACTIVE_TRIGGER_REFIRE_COOLDOWN_DAYS, 30, $storeId);
    }

    public function isCustomerAnniversaryTriggerEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CUSTOMER_ANNIVERSARY_TRIGGER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isGuestCampaignsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_GUEST_CAMPAIGNS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isSegmentBlastTriggerEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_SEGMENT_BLAST_TRIGGER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isOrderApprovalEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_APPROVAL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getOrderApprovalEscalationDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_APPROVAL_ESCALATION_DAYS, 2, $storeId);
    }

    public function getOrderApprovalEscalationMaxRemindersPerTier(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_APPROVAL_ESCALATION_MAX_REMINDERS_PER_TIER, 3, $storeId);
    }

    /**
     * @return string[] Tier 1, 2, 3, ... recipient emails in order — index 0 is tier 1 (the first
     *   escalation past the original customer-assigned admin, itself tier 0). Empty when
     *   unconfigured, matching the previous behavior of re-reminding the same recipient forever.
     */
    public function getOrderApprovalEscalationChainEmails(?int $storeId = null): array
    {
        $raw = (string) $this->scopeConfig->getValue(
            self::XML_PATH_APPROVAL_ESCALATION_CHAIN_EMAILS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        $emails = array_filter(array_map('trim', preg_split('/[\r\n]+/', $raw) ?: []));

        return array_values($emails);
    }

    public function isSalesRepDigestEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_SALES_REP_DIGEST_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isTrackingEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @return string one of Model\Config\Source\CookieConsentMode
     */
    public function getCookieConsentMode(?int $storeId = null): string
    {
        return $this->trimmedConfig(self::XML_PATH_TRACKING_COOKIE_CONSENT, $storeId) ?: CookieConsentMode::NONE;
    }

    public function getCookieConsentName(?int $storeId = null): string
    {
        return $this->trimmedConfig(self::XML_PATH_TRACKING_COOKIE_CONSENT_NAME, $storeId);
    }

    public function getCookieConsentText(?int $storeId = null): string
    {
        return $this->trimmedConfig(self::XML_PATH_TRACKING_COOKIE_CONSENT_TEXT, $storeId);
    }

    public function getTrackingRetentionDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_RETENTION_DAYS, 7, $storeId);
    }

    /**
     * Days an anonymous visitor's tag is kept (Cron\PruneVisitorTags). Installation-wide - one
     * visitor can browse several store views - and at least 1.
     */
    public function getVisitorTagRetentionDays(): int
    {
        return max(1, $this->intConfig(self::XML_PATH_VISITOR_TAG_RETENTION_DAYS, 90, null));
    }

    public function getTrackingViewThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_VIEW_THRESHOLD, 3, $storeId);
    }

    /**
     * A click is a higher-intent signal than a view — the default of 1 means a single click
     * on a tracked element is enough to tag the visitor/customer, unlike getTrackingViewThreshold()'s
     * default of 3 for page/product/category views.
     */
    public function getTrackingClickThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_CLICK_THRESHOLD, 1, $storeId);
    }

    public function isGtmBridgeEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_GTM_BRIDGE_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isExitIntentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_EXIT_INTENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isSocialProofEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_SOCIAL_PROOF_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Below this many real views today, Controller\Track\SocialProof returns no message at all -
     * "1 person viewed this today" reads as weak evidence, not social proof, so there is a floor
     * below which saying nothing beats saying something unconvincing.
     */
    public function getSocialProofMinimumViews(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_SOCIAL_PROOF_MINIMUM_VIEWS, 3, $storeId);
    }

    /**
     * "{count}" is replaced with today's real view count by Controller\Track\SocialProof before
     * this ever reaches the browser - formatted server-side, in PHP, rather than templated in
     * tracker.js, so the message stays ordinary per-store-view-scoped config text like any other
     * admin-authored copy in this module, not a hardcoded English string in a static JS file.
     */
    public function getSocialProofMessageTemplate(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_SOCIAL_PROOF_MESSAGE_TEMPLATE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) && $value !== '' ? $value : '{count} people viewed this today';
    }

    public function isLowStockWidgetEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_LOW_STOCK_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Controller\Track\LowStock shows nothing at or above this qty, and nothing at/below zero
     * either (that's out of stock, a different message entirely - see TRIGGER_BACK_IN_STOCK).
     */
    public function getLowStockThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_LOW_STOCK_THRESHOLD, 5, $storeId);
    }

    /**
     * "{qty}" is replaced with the product's real current stock quantity by
     * Controller\Track\LowStock before this ever reaches the browser - same server-side
     * formatting reasoning as getSocialProofMessageTemplate() above.
     */
    public function getLowStockMessageTemplate(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_LOW_STOCK_MESSAGE_TEMPLATE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) && $value !== '' ? $value : 'Only {qty} left in stock';
    }

    public function isEmailCaptureEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_EMAIL_CAPTURE_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How long tracker.js waits, per page load, before showing the email-capture popup to a
     * visitor who hasn't already dismissed/submitted it (see view/frontend/web/js/tracker.js's
     * own "ordo_email_capture_dismissed" cookie).
     */
    public function getEmailCaptureDelaySeconds(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_EMAIL_CAPTURE_DELAY_SECONDS, 8, $storeId);
    }

    public function getEmailCaptureHeadline(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_EMAIL_CAPTURE_HEADLINE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) && $value !== '' ? $value : 'Get 10% off your first order';
    }

    public function getEmailCaptureBody(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_EMAIL_CAPTURE_BODY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) && $value !== ''
            ? $value
            : 'Sign up for our newsletter and get 10% off your first order.';
    }

    public function getEmailCaptureCtaLabel(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TRACKING_EMAIL_CAPTURE_CTA_LABEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) && $value !== '' ? $value : 'Subscribe';
    }

    public function isCrossSellWidgetEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_CROSS_SELL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How many products Controller\Track\CrossSell asks Model\Recommendation\ProductRecommender
     * for - same default (4) ProductRecommender::getRecommendedSkus() itself already uses when
     * no limit is passed, so a store that never touches this setting sees the same count whether
     * or not it reads this config at all.
     */
    public function getCrossSellItemCount(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_TRACKING_CROSS_SELL_ITEM_COUNT, 4, $storeId);
    }

    public function isChannelConsentCaptureEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_TRACKING_CHANNEL_CONSENT_CAPTURE_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isPopupEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_POPUP_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getPopupPollIntervalSeconds(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_POPUP_POLL_INTERVAL_SECONDS, 15, $storeId);
    }

    /**
     * Minimum gap, in hours, between two popups delivered to the same visitor/customer.
     * 0 disables capping (every campaign popup action always queues a new popup).
     */
    public function getPopupFrequencyCapHours(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_POPUP_FREQUENCY_CAP_HOURS, 24, $storeId);
    }

    /**
     * How long a queued popup waits to be shown. 0 = no limit. One value for every store: a queued
     * popup doesn't say which store it is for.
     */
    public function getPopupMaxAgeDays(): int
    {
        return $this->intConfig(self::XML_PATH_POPUP_MAX_AGE_DAYS, 30, null);
    }

    public function isNotificationEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_NOTIFICATION_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getNotificationPollIntervalSeconds(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_NOTIFICATION_POLL_INTERVAL_SECONDS, 20, $storeId);
    }

    public function isNpsSurveyEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_NPS_SURVEY_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getNpsSurveyPollIntervalSeconds(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_NPS_SURVEY_POLL_INTERVAL_SECONDS, 25, $storeId);
    }

    public function isAnomalyAlertsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ANOMALY_ALERTS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAnomalyLookbackDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ANOMALY_LOOKBACK_DAYS, 7, $storeId);
    }

    public function getAnomalyMinSampleSize(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ANOMALY_MIN_SAMPLE_SIZE, 20, $storeId);
    }

    public function getAnomalyRevenueDropThresholdPercent(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ANOMALY_REVENUE_DROP_THRESHOLD_PERCENT, 30, $storeId);
    }

    public function getAnomalyConversionOutlierThresholdPercent(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ANOMALY_CONVERSION_OUTLIER_THRESHOLD_PERCENT, 50, $storeId);
    }

    public function getAnomalyAlertCooldownDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ANOMALY_ALERT_COOLDOWN_DAYS, 7, $storeId);
    }

    public function isFreeGiftEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_FREE_GIFT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isLeadScoringEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_LEAD_SCORING_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getScoreThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LEAD_SCORING_THRESHOLD, 100, $storeId);
    }

    public function isLeadRoutingEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_LEAD_ROUTING_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Bronze is implicit (any score below this) - only Silver/Gold have their own threshold,
     * same "just the ones that need a value" shape as the rest of this class.
     */
    public function getLoyaltySilverThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_SILVER_THRESHOLD, 100, $storeId);
    }

    public function getLoyaltyGoldThreshold(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_LOYALTY_GOLD_THRESHOLD, 500, $storeId);
    }

    public function isSmsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_SMS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * isSmsEnabled() alone doesn't mean a send_sms action can actually send — the toggle can be
     * on with no Twilio credentials saved yet. Same "enabled AND credential present" pattern as
     * Block\Adminhtml\Setup\SetupWizardViewModel::isChannelConfigured() (kept separate there
     * rather than extracted to here, to avoid rippling into that unrelated view model's own test
     * doubles for this change) — used by
     * Model\Campaign\UnconfiguredChannelActionsChecker to warn at campaign-save time.
     */
    public function isSmsFullyConfigured(?int $storeId = null): bool
    {
        return $this->isSmsEnabled($storeId) && $this->getTwilioAccountSid($storeId) !== '';
    }

    public function getTwilioAccountSid(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SMS_TWILIO_ACCOUNT_SID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Only used to verify the X-Twilio-Signature on the inbound status-callback webhook
     * (Controller\Sms\StatusCallback) — Twilio always signs webhooks with the Account Auth
     * Token, never with an API Key secret, so this can't be retired even though outbound sends
     * no longer use it. See getTwilioApiKeySid()/getTwilioApiKeySecret() for those.
     */
    public function getTwilioAuthToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_SMS_TWILIO_AUTH_TOKEN, $storeId);
    }

    /**
     * A Restricted API Key SID scoped to Programmable Messaging, per Twilio's own recommendation
     * to authenticate routine API calls without granting full-account access. Used (together with
     * getTwilioApiKeySecret() and the Account SID) to authenticate outbound SMS sends in
     * TwilioSmsSender — not to be confused with getTwilioAccountSid().
     */
    public function getTwilioApiKeySid(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SMS_TWILIO_API_KEY_SID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getTwilioApiKeySecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_SMS_TWILIO_API_KEY_SECRET, $storeId);
    }

    public function getTwilioFromNumber(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SMS_TWILIO_FROM_NUMBER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Client-side pace-setter for outbound Twilio calls (Model\RateLimit\OutboundRateLimiter) -
     * 0 disables throttling entirely (an explicit admin choice, not "unconfigured" - see
     * intConfig()'s own docblock for why that distinction matters).
     */
    public function getTwilioMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_SMS_TWILIO_MAX_PER_SECOND, 1, $storeId);
    }

    /**
     * Gates Model\Campaign\Action\SendRcs. Reuses the same Twilio Account SID/API Key credentials
     * already configured for SMS (ordo_channels/sms) — RCS Business Messaging goes through the
     * same Twilio Programmable Messaging surface, authenticated the same way, just with a
     * Messaging Service SID as the "from" instead of a phone number.
     */
    public function isRcsEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_RCS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The RCS-enabled Messaging Service SID (Twilio Console → Messaging → Services) used as
     * TwilioRcsSender's "from" — not a phone number, unlike getTwilioFromNumber().
     */
    public function getTwilioRcsMessagingServiceSid(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_RCS_TWILIO_MESSAGING_SERVICE_SID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Its own throttle, independent of getTwilioMaxRequestsPerSecond() - RCS and SMS are
     * different Twilio API call patterns, paced separately even though they share one account's
     * credentials.
     */
    public function getTwilioRcsMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_RCS_TWILIO_MAX_PER_SECOND, 1, $storeId);
    }

    public function getDataManagerClientId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_DATA_MANAGER_CLIENT_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getDataManagerClientSecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_DATA_MANAGER_CLIENT_SECRET, $storeId);
    }

    public function getDataManagerRefreshToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_DATA_MANAGER_REFRESH_TOKEN, $storeId);
    }

    public function getGoogleAdsAccountId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_GOOGLE_ADS_ACCOUNT_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getMetaAccessToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_META_ACCESS_TOKEN, $storeId);
    }

    public function getMetaAdAccountId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_META_AD_ACCOUNT_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getTiktokAccessToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_TIKTOK_ACCESS_TOKEN, $storeId);
    }

    public function getTiktokAdvertiserId(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_TIKTOK_ADVERTISER_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return is_string($value) ? $value : '';
    }

    public function isGa4Enabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_GA4_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function getGa4MeasurementId(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_GA4_MEASUREMENT_ID, ScopeInterface::SCOPE_STORE, $storeId);

        return is_string($value) ? $value : '';
    }

    public function getGa4ApiSecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_GA4_API_SECRET, $storeId);
    }

    public function isMetaCapiEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_META_CAPI_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getMetaCapiPixelId(?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_META_CAPI_PIXEL_ID, ScopeInterface::SCOPE_STORE, $storeId);

        return is_string($value) ? $value : '';
    }

    public function getMetaCapiAccessToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_META_CAPI_ACCESS_TOKEN, $storeId);
    }

    public function isShoppingFeedEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_SHOPPING_FEED_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getShoppingFeedTitle(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SHOPPING_FEED_TITLE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getShoppingFeedDescription(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_SHOPPING_FEED_DESCRIPTION,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isMetaCatalogFeedEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_META_CATALOG_FEED_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Master switch for the whole AI-agent commerce readiness surface: the "ai_agent" product
     * feed format (FeedGeneratorPool) and the "/.well-known/ai-plugin.json" manifest both check
     * this - one toggle, since a manifest advertising a feed that isn't published is useless.
     */
    public function isAiAgentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_AI_AGENT_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAiAgentName(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_AI_AGENT_NAME,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAiAgentDescription(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_AI_AGENT_DESCRIPTION,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getAiAgentContactEmail(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_AI_AGENT_CONTACT_EMAIL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Per-API-key requests/minute budget for the AI-agent commerce endpoints
     * (Model\AiAgent\InboundRateLimiter) - 0 or unset disables throttling entirely (opt-in, same
     * "<=0 means not configured" convention as OutboundRateLimiter::throttle()'s $maxPerSecond).
     */
    public function getAiAgentRateLimitPerMinute(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_AI_AGENT_RATE_LIMIT_PER_MINUTE, 60, $storeId);
    }

    /**
     * A flat, store-wide placeholder (Model\AiAgent\AiAgentQuoteManagement) - this module has no
     * real per-carrier/per-route logistics data to compute a genuine ETA from.
     */
    public function getAiAgentEstimatedDeliveryDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_AI_AGENT_ESTIMATED_DELIVERY_DAYS, 5, $storeId);
    }

    /**
     * Installation-wide on purpose: a staging copy of a live store is one whole installation, and
     * a per-store switch left off for one store view would still contact real customers there.
     */
    public function isSendTestModeEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SEND_TEST_MODE_ENABLED);
    }

    public function getSendTestModeEmailRecipient(): string
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_SEND_TEST_MODE_EMAIL_RECIPIENT);

        return is_string($value) ? trim($value) : '';
    }

    public function isNewsletterConsentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_NEWSLETTER_CONSENT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isEmailEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_EMAIL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isEmailTemplateVersioningEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_EMAIL_TEMPLATE_VERSIONING_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Fallback "brand" column value (Meta Catalog requires one per item) for a product with no
     * manufacturer attribute value of its own.
     */
    public function getMetaCatalogFeedDefaultBrand(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_META_CATALOG_FEED_DEFAULT_BRAND,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * SendGrid's own base64-encoded ECDSA (prime256v1) public verification key from the account's
     * Event Webhook settings page — Model\Email\SendGridSignatureValidator wraps this in PEM
     * armor before handing it to openssl_verify().
     */
    /**
     * Never together with SendGrid's own event reports: every open and click would come twice.
     */
    public function isOwnEmailTrackingEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_EMAIL_OWN_TRACKING, ScopeInterface::SCOPE_STORE, $storeId)
            && $this->getSendGridWebhookVerificationKey($storeId) === '';
    }

    public function getSendGridWebhookVerificationKey(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_EMAIL_SENDGRID_WEBHOOK_VERIFICATION_KEY, $storeId);
    }

    public function isWhatsAppEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WHATSAPP_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * See isSmsFullyConfigured()'s own docblock — same "enabled AND credential present" reasoning,
     * for WhatsApp's access token instead of a Twilio SID.
     */
    public function isWhatsAppFullyConfigured(?int $storeId = null): bool
    {
        return $this->isWhatsAppEnabled($storeId) && $this->getWhatsAppAccessToken($storeId) !== '';
    }

    public function getWhatsAppAccessToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WHATSAPP_ACCESS_TOKEN, $storeId);
    }

    public function getWhatsAppPhoneNumberId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WHATSAPP_PHONE_NUMBER_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getWhatsAppBusinessAccountId(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WHATSAPP_BUSINESS_ACCOUNT_ID,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Meta's own per-app secret, used only to verify Controller\WhatsApp\Webhook's incoming
     * X-Hub-Signature-256 header.
     */
    public function getWhatsAppAppSecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WHATSAPP_APP_SECRET, $storeId);
    }

    /**
     * The arbitrary string this store's admin chose when registering the webhook URL in Meta's
     * App Dashboard — Controller\WhatsApp\Webhook's GET handshake echoes back hub_challenge only
     * if the request's hub_verify_token matches this exactly.
     */
    public function getWhatsAppWebhookVerifyToken(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WHATSAPP_WEBHOOK_VERIFY_TOKEN, $storeId);
    }

    /**
     * Client-side pace-setter for outbound Graph API calls (Model\RateLimit\OutboundRateLimiter)
     * - 0 disables throttling entirely (an explicit admin choice, not "unconfigured" - see
     * intConfig()'s own docblock for why that distinction matters).
     */
    public function getWhatsAppMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_WHATSAPP_MAX_PER_SECOND, 5, $storeId);
    }

    public function isAiContentEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_AI_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * No default — an empty string means "not configured", which OllamaClient treats as
     * "nothing to call" rather than trying (and failing) against a bogus URL.
     */
    public function getOllamaBaseUrl(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_AI_OLLAMA_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getOllamaModel(?int $storeId = null): string
    {
        $model = (string) $this->scopeConfig->getValue(
            self::XML_PATH_AI_OLLAMA_MODEL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $model !== '' ? $model : 'llama3.2';
    }

    public function getAiMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_AI_MAX_PER_SECOND, 2, $storeId);
    }

    public function isWebhookEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_WEBHOOK_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getWebhookOutboundUrl(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_WEBHOOK_OUTBOUND_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Signs every Model\Campaign\Action\SendWebhook outbound POST body (HMAC-SHA256, "X-Ordo-Signature"
     * header) so the receiving ERP/CRM/PIM can verify the call really came from this store.
     */
    public function getWebhookOutboundSecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WEBHOOK_OUTBOUND_SECRET, $storeId);
    }

    /**
     * Verifies Controller\Webhook\Receive's incoming "X-Ordo-Signature" header before its payload
     * is trusted to dispatch the "webhook_received" campaign trigger.
     */
    public function getWebhookInboundSecret(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_WEBHOOK_INBOUND_SECRET, $storeId);
    }

    /**
     * Client-side pace-setter for outbound webhook calls (Model\RateLimit\OutboundRateLimiter) -
     * 0 disables throttling entirely (an explicit admin choice, not "unconfigured" - see
     * intConfig()'s own docblock for why that distinction matters).
     */
    public function getWebhookMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_WEBHOOK_MAX_PER_SECOND, 5, $storeId);
    }

    public function isPushEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PUSH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * See isSmsFullyConfigured()'s own docblock — same "enabled AND credential present"
     * reasoning. Both VAPID keys, not just one: Model\Push\PushSender::send() needs both to build
     * the outbound auth header (VapidTokenBuilder::buildAuthorizationHeader()), so either being
     * empty means push can't actually send regardless of the other.
     */
    public function isPushFullyConfigured(?int $storeId = null): bool
    {
        return $this->isPushEnabled($storeId)
            && $this->getVapidPublicKey($storeId) !== ''
            && $this->getVapidPrivateKey($storeId) !== '';
    }

    /**
     * Base64url-encoded, uncompressed P-256 public key — sent to the browser verbatim as the
     * `applicationServerKey` for `pushManager.subscribe()`. Not a secret (see
     * getVapidPrivateKey() for that), so this is a plain text field, not obscure/encrypted.
     */
    public function getVapidPublicKey(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PUSH_VAPID_PUBLIC_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Base64url-encoded P-256 private key (PKCS#8/SEC1 raw scalar) — Model\Push\VapidTokenBuilder
     * signs every outbound push request's VAPID JWT with this. Never sent to the browser.
     */
    public function getVapidPrivateKey(?int $storeId = null): string
    {
        return $this->decryptedConfig(self::XML_PATH_PUSH_VAPID_PRIVATE_KEY, $storeId);
    }

    /**
     * A `mailto:` address or `https://` URL identifying this site's operator, per the VAPID spec
     * (RFC 8292) — carried in every VAPID JWT's `sub` claim so a push service can contact the
     * sender if its traffic needs throttling/investigating.
     */
    public function getVapidSubject(?int $storeId = null): string
    {
        return (string) $this->scopeConfig->getValue(
            self::XML_PATH_PUSH_VAPID_SUBJECT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Client-side pace-setter for outbound Web Push calls (Model\RateLimit\OutboundRateLimiter) -
     * 0 disables throttling entirely (an explicit admin choice, not "unconfigured" - see
     * intConfig()'s own docblock for why that distinction matters).
     */
    public function getPushMaxRequestsPerSecond(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_PUSH_MAX_PER_SECOND, 20, $storeId);
    }

    /**
     * Opt-in (default off) - see Model\Campaign\FrequencyCapManager's own docblock for why this
     * shouldn't suddenly start suppressing sends for an install that never asked for it.
     */
    /**
     * How many days before an order to look back for a customer's campaign click-throughs when
     * computing multi-touch revenue attribution (Model\Campaign\AttributionCalculator). Default
     * of 14 mirrors the "reasonable purchase-consideration window" used elsewhere in retail
     * attribution tooling - long enough to catch most B2B/B2C consideration cycles this module's
     * own campaigns target (reorder/offer/cart reminders), short enough that a stale click from
     * months ago doesn't get credited for an unrelated later order.
     */
    public function getAttributionWindowDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_ATTRIBUTION_WINDOW_DAYS, 14, $storeId);
    }

    /**
     * Off by default, same "not something to silently change a merchant's live campaign
     * behavior" posture as frequency_cap/quiet_hours - a split action's variants keep their
     * admin-configured weights forever unless this is explicitly turned on.
     */
    public function isAbTestAutoWinnerEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_AB_TEST_AUTO_WINNER_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * How many real sends a split action's variant needs (each) before Cron\
     * AutoPickCampaignSplitWinner will compare its CTR against the others - avoids declaring a
     * winner off a handful of sends where the "better" CTR is just noise. Default of 100
     * mirrors the rough rule-of-thumb minimum sample size vendors like Mailchimp/Optimizely
     * default their own auto-winner features to.
     */
    public function getAbTestMinSampleSize(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_AB_TEST_MIN_SAMPLE_SIZE, 100, $storeId);
    }

    /**
     * Which metric Cron\AutoPickCampaignSplitWinner compares a split action's variants by -
     * Model\Config\Source\AbTestDecisionMetric::CTR/CONVERSION_RATE/REVENUE. Defaults to CTR,
     * the original behavior, so an existing store with this feature already on sees no change
     * in what it optimizes for until an admin deliberately picks something else.
     */
    public function getAbTestDecisionMetric(?int $storeId = null): string
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_AB_TEST_DECISION_METRIC,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== '' ? $value : AbTestDecisionMetric::CTR;
    }

    public function isFrequencyCapEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_FREQUENCY_CAP_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getFrequencyCapMaxMessages(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_FREQUENCY_CAP_MAX_MESSAGES, 5, $storeId);
    }

    public function getFrequencyCapWindowHours(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_FREQUENCY_CAP_WINDOW_HOURS, 24, $storeId);
    }

    /**
     * Days a retry row that ran out of attempts is kept (Cron\PruneExhaustedRetries).
     * Installation-wide, at least 1.
     */
    public function getExhaustedRetryRetentionDays(): int
    {
        return max(1, $this->intConfig(self::XML_PATH_EXHAUSTED_RETRY_RETENTION_DAYS, 90, null));
    }

    public function getMessageLogRetentionDays(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_MESSAGE_LOG_RETENTION_DAYS, 180, $storeId);
    }

    /**
     * Opt-in (default off) - same "existing installs shouldn't suddenly have sends silently
     * deferred" reasoning as isFrequencyCapEnabled() above.
     */
    public function isQuietHoursEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_QUIET_HOURS_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Hour-of-day (0-23, in the resolved customer/store timezone) quiet hours begin. Clamped
     * defensively - the admin field only validates "digits", not a 0-23 range, since Magento has
     * no built-in JS validator for an arbitrary numeric range without extra client-side wiring.
     */
    public function getQuietHoursStartHour(?int $storeId = null): int
    {
        return max(0, min(23, $this->intConfig(self::XML_PATH_QUIET_HOURS_START_HOUR, 21, $storeId)));
    }

    /**
     * Hour-of-day (0-23) quiet hours end - may be numerically less than the start hour, which
     * means the window spans midnight (e.g. 21 -> 8); see Campaign\QuietHoursCalculator.
     */
    public function getQuietHoursEndHour(?int $storeId = null): int
    {
        return max(0, min(23, $this->intConfig(self::XML_PATH_QUIET_HOURS_END_HOUR, 8, $storeId)));
    }

    /**
     * How many years of a customer's annualized purchase run rate ClvCalculator projects
     * forward — the "lifespan estimate" of the AOV x frequency x lifespan CLV formula. Defaults
     * to 3, a middle-of-the-road horizon that works reasonably for both a B2C store (repeat
     * purchase categories) and a B2B account (multi-year relationships), without this module
     * guessing at either.
     */
    public function getClvProjectionYears(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CLV_PROJECTION_YEARS, 3, $storeId);
    }

    /**
     * Floor on the tenure (time since first order) ClvCalculator annualizes a customer's
     * purchase frequency against, in months. Without a floor, a customer whose first-ever order
     * was yesterday would annualize to an absurd, near-infinite run rate off a near-zero tenure
     * denominator. Defaults to 1 month.
     */
    public function getClvMinTenureMonths(?int $storeId = null): int
    {
        return $this->intConfig(self::XML_PATH_CLV_MIN_TENURE_MONTHS, 1, $storeId);
    }

    /**
     * Gates Cron\TagChurnRiskCustomers - "weekly digest to reps" toggle for the churn-risk
     * signal, same role Config::isSalesRepDigestEnabled() plays for the digest email itself.
     * Named after the digest, not the calculator, since Model\ChurnRisk\ChurnRiskCalculator's
     * own single-customer getter is always-on (it backs the churn_risk_at_least segment
     * condition unconditionally) - only the always-on tagging cron this gates is optional.
     */
    public function isChurnRiskDigestEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_CHURN_RISK_DIGEST_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * The churn-risk ratio (Model\ChurnRisk\ChurnRiskCalculator - elapsed days since last order
     * divided by the customer's own median order interval) at or above which
     * Cron\TagChurnRiskCustomers tags a customer "at risk" for the sales-rep digest - same
     * standing-threshold role getReorderAtRiskDriftRatio() plays for reorder-cycle risk, and the
     * same default (0.75, a customer three-quarters of the way through their own normal cadence)
     * for the same reason: noteworthy before they'd be considered fully "due" by any other cron.
     * A separate, standing threshold from the churn_risk_at_least segment condition's own
     * per-segment param - an admin building a segment picks their own threshold there.
     */
    public function getChurnRiskAtRiskRatio(?int $storeId = null): float
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_CHURN_RISK_AT_RISK_RATIO,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $value !== null && $value !== '' ? (float) $value : 0.75;
    }
}
