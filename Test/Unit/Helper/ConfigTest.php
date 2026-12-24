<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Config\Source\AbandonedCartFallbackChannel;
use Ordo\Automation\Model\Config\Source\AbTestDecisionMetric;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private ScopeConfigInterface $scopeConfig;
    private Config $config;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createStub(ScopeConfigInterface::class);

        $encryptor = $this->createStub(EncryptorInterface::class);
        // Obscure-field getters route every value through Encryptor::decrypt() (see
        // Config::decryptedConfig()) — this stub is an identity function so plaintext test
        // fixtures ("secret-token" etc.) pass through unchanged, same as the real decrypt() would
        // do for a value it actually encrypted.
        $encryptor->method('decrypt')->willReturnArgument(0);

        $this->config = new Config($this->scopeConfig, $encryptor);
    }

    public function testFlagGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);

        self::assertTrue($this->config->isReorderReminderEnabled());
        self::assertTrue($this->config->isAbandonedCartEnabled());
        self::assertTrue($this->config->isBrowseAbandonmentEnabled());
        self::assertTrue($this->config->isOfferReminderEnabled());
        self::assertTrue($this->config->isCreditLimitAlertEnabled());
        self::assertTrue($this->config->isLifecycleEmailsEnabled());
        self::assertTrue($this->config->isOrderApprovalEnabled());
        self::assertTrue($this->config->isSalesRepDigestEnabled());
        self::assertTrue($this->config->isTrackingEnabled());
        self::assertTrue($this->config->isPopupEnabled());
        self::assertTrue($this->config->isNotificationEnabled());
        self::assertTrue($this->config->isNpsSurveyEnabled());
        self::assertTrue($this->config->isShoppingFeedEnabled());
        self::assertTrue($this->config->isWebhookEnabled());
        self::assertTrue($this->config->isEmailEnabled());
        self::assertTrue($this->config->isFreeGiftEnabled());
        self::assertTrue($this->config->isCreditLimitCheckoutBlockEnabled());
        self::assertTrue($this->config->isLeadScoringEnabled());
        self::assertTrue($this->config->isLeadRoutingEnabled());
        self::assertTrue($this->config->isSmsEnabled());
        self::assertTrue($this->config->isWhatsAppEnabled());
        self::assertTrue($this->config->isPushEnabled());
        self::assertTrue($this->config->isFrequencyCapEnabled());
        self::assertTrue($this->config->isAbandonedCartFallbackEnabled());
        self::assertTrue($this->config->isAbTestAutoWinnerEnabled());
        self::assertTrue($this->config->isQuietHoursEnabled());
        self::assertTrue($this->config->isMetaCatalogFeedEnabled());
        self::assertTrue($this->config->isReviewRequestEnabled());
        self::assertTrue($this->config->isWishlistAbandonmentEnabled());
        self::assertTrue($this->config->isEmailTemplateVersioningEnabled());
        self::assertTrue($this->config->isReferralEnabled());
        self::assertTrue($this->config->isLoyaltyPointsEnabled());
        self::assertTrue($this->config->isPriceWatchEnabled());
        self::assertTrue($this->config->isAiContentEnabled());
        self::assertTrue($this->config->isAiAgentEnabled());
        self::assertTrue($this->config->isGtmBridgeEnabled());
        self::assertTrue($this->config->isExitIntentEnabled());
        self::assertTrue($this->config->isSocialProofEnabled());
        self::assertTrue($this->config->isLowStockWidgetEnabled());
        self::assertTrue($this->config->isEmailCaptureEnabled());
        self::assertTrue($this->config->isCustomerAnniversaryTriggerEnabled());
        self::assertTrue($this->config->isSegmentBlastTriggerEnabled());
        self::assertTrue($this->config->isGuestCampaignsEnabled());
        self::assertTrue($this->config->isGa4Enabled());
        self::assertTrue($this->config->isMetaCapiEnabled());
        self::assertTrue($this->config->isCustomerInactiveTriggerEnabled());
        self::assertTrue($this->config->isAnomalyAlertsEnabled());
        self::assertTrue($this->config->isLoyaltyMilestonesEnabled());
        self::assertTrue($this->config->isStalledPaymentReminderEnabled());
        self::assertTrue($this->config->isChurnRiskDigestEnabled());
        self::assertTrue($this->config->isRcsEnabled());
        self::assertTrue($this->config->isCrossSellWidgetEnabled());
        self::assertTrue($this->config->isChannelConsentCaptureEnabled());
        self::assertTrue($this->config->isWalletPassEnabled());
        self::assertTrue($this->config->isCheckoutAbandonmentEnabled());
    }

    #[TestWith([null, []])]
    #[TestWith(['', []])]
    #[TestWith(['banktransfer', ['banktransfer']])]
    #[TestWith(['banktransfer,checkmo', ['banktransfer', 'checkmo']])]
    public function testCreditLimitPaymentMethods(?string $saved, array $expected): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturnMap([['ordo_b2b/credit_limit/payment_methods', 'default', null, $saved]]);

        self::assertSame($expected, $this->config->getCreditLimitPaymentMethods());
    }

    public function testIsSmsFullyConfiguredTrueWhenEnabledWithACredential(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturn('AC123');

        self::assertTrue($this->config->isSmsFullyConfigured());
    }

    public function testIsSmsFullyConfiguredFalseWhenEnabledButNoCredentialSaved(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturn('');

        self::assertFalse($this->config->isSmsFullyConfigured());
    }

    public function testIsSmsFullyConfiguredFalseWhenDisabledEvenWithACredentialSaved(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->scopeConfig->method('getValue')->willReturn('AC123');

        self::assertFalse($this->config->isSmsFullyConfigured());
    }

    public function testIsWhatsAppFullyConfiguredTrueWhenEnabledWithACredential(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturn('access-token');

        self::assertTrue($this->config->isWhatsAppFullyConfigured());
    }

    public function testIsWhatsAppFullyConfiguredFalseWhenEnabledButNoAccessTokenSaved(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturn('');

        self::assertFalse($this->config->isWhatsAppFullyConfigured());
    }

    public function testIsPushFullyConfiguredRequiresEnabledAndBothVapidKeys(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/push/vapid_public_key', 'store', null, 'public-key'],
            ['ordo_channels/push/vapid_private_key', 'store', null, 'private-key'],
        ]);
        self::assertTrue($this->config->isPushFullyConfigured());
    }

    public function testIsPushFullyConfiguredFalseWhenOnlyOneVapidKeyIsSaved(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(true);
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/push/vapid_public_key', 'store', null, 'public-key'],
            ['ordo_channels/push/vapid_private_key', 'store', null, ''],
        ]);

        self::assertFalse($this->config->isPushFullyConfigured(), 'public key alone cannot sign the VAPID auth header');
    }

    public function testWalletPassGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_wallet_pass/google_issuer_id', 'store', null, '3388000000022199568'],
            ['ordo_automation/loyalty_wallet_pass/google_class_id', 'store', null, 'rewards_class'],
            ['ordo_automation/loyalty_wallet_pass/google_service_account_email', 'store', null, 'svc@example.com'],
            ['ordo_automation/loyalty_wallet_pass/google_private_key', 'store', null, 'private-key-pem'],
        ]);

        self::assertSame('3388000000022199568', $this->config->getWalletPassGoogleIssuerId());
        self::assertSame('rewards_class', $this->config->getWalletPassGoogleClassId());
        self::assertSame('svc@example.com', $this->config->getWalletPassGoogleServiceAccountEmail());
        self::assertSame('private-key-pem', $this->config->getWalletPassGooglePrivateKey());
    }

    public function testWalletPassGettersReturnEmptyStringWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getWalletPassGoogleIssuerId());
        self::assertSame('', $this->config->getWalletPassGoogleClassId());
        self::assertSame('', $this->config->getWalletPassGoogleServiceAccountEmail());
        self::assertSame('', $this->config->getWalletPassGooglePrivateKey());
    }

    public function testGetTwilioRcsMessagingServiceSidDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/rcs/twilio_messaging_service_sid', 'store', null, 'MG123'],
        ]);

        self::assertSame('MG123', $this->config->getTwilioRcsMessagingServiceSid());
    }

    public function testGetTwilioRcsMaxRequestsPerSecondDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/rcs/twilio_max_requests_per_second', 'store', null, '5'],
        ]);

        self::assertSame(5, $this->config->getTwilioRcsMaxRequestsPerSecond());
    }

    public function testGetTwilioRcsMaxRequestsPerSecondDefaultsToOne(): void
    {
        self::assertSame(1, $this->config->getTwilioRcsMaxRequestsPerSecond());
    }

    public function testGetCrossSellItemCountDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/cross_sell_item_count', 'store', null, '6'],
        ]);

        self::assertSame(6, $this->config->getCrossSellItemCount());
    }

    public function testGetCrossSellItemCountDefaultsToFour(): void
    {
        self::assertSame(4, $this->config->getCrossSellItemCount());
    }

    public function testGetSocialProofMinimumViewsDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/social_proof_minimum_views', 'store', null, '5'],
        ]);

        self::assertSame(5, $this->config->getSocialProofMinimumViews());
    }

    public function testGetSocialProofMinimumViewsDefaultsToThree(): void
    {
        self::assertSame(3, $this->config->getSocialProofMinimumViews());
    }

    public function testGetSocialProofMessageTemplateDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/social_proof_message_template', 'store', null, '{count} viewed today'],
        ]);

        self::assertSame('{count} viewed today', $this->config->getSocialProofMessageTemplate());
    }

    public function testGetSocialProofMessageTemplateDefaultsToAStandardMessage(): void
    {
        self::assertSame('{count} people viewed this today', $this->config->getSocialProofMessageTemplate());
    }

    public function testGetLowStockThresholdDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/low_stock_threshold', 'store', null, '2'],
        ]);

        self::assertSame(2, $this->config->getLowStockThreshold());
    }

    public function testGetLowStockThresholdDefaultsToFive(): void
    {
        self::assertSame(5, $this->config->getLowStockThreshold());
    }

    public function testGetLowStockMessageTemplateDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/low_stock_message_template', 'store', null, '{qty} left!'],
        ]);

        self::assertSame('{qty} left!', $this->config->getLowStockMessageTemplate());
    }

    public function testGetLowStockMessageTemplateDefaultsToAStandardMessage(): void
    {
        self::assertSame('Only {qty} left in stock', $this->config->getLowStockMessageTemplate());
    }

    public function testGetEmailCaptureDelaySecondsDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/email_capture_delay_seconds', 'store', null, '15'],
        ]);

        self::assertSame(15, $this->config->getEmailCaptureDelaySeconds());
    }

    public function testGetEmailCaptureDelaySecondsDefaultsToEight(): void
    {
        self::assertSame(8, $this->config->getEmailCaptureDelaySeconds());
    }

    public function testGetEmailCaptureHeadlineDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/email_capture_headline', 'store', null, 'Join us!'],
        ]);

        self::assertSame('Join us!', $this->config->getEmailCaptureHeadline());
    }

    public function testGetEmailCaptureHeadlineDefaultsToAStandardMessage(): void
    {
        self::assertSame('Get 10% off your first order', $this->config->getEmailCaptureHeadline());
    }

    public function testGetEmailCaptureBodyDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/email_capture_body', 'store', null, 'Custom body'],
        ]);

        self::assertSame('Custom body', $this->config->getEmailCaptureBody());
    }

    public function testGetEmailCaptureBodyDefaultsToAStandardMessage(): void
    {
        self::assertSame(
            'Sign up for our newsletter and get 10% off your first order.',
            $this->config->getEmailCaptureBody()
        );
    }

    public function testGetEmailCaptureCtaLabelDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/email_capture_cta_label', 'store', null, 'Join'],
        ]);

        self::assertSame('Join', $this->config->getEmailCaptureCtaLabel());
    }

    public function testGetEmailCaptureCtaLabelDefaultsToSubscribe(): void
    {
        self::assertSame('Subscribe', $this->config->getEmailCaptureCtaLabel());
    }

    public function testPushGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/push/vapid_public_key', 'store', null, 'public-key-b64url'],
            ['ordo_channels/push/vapid_private_key', 'store', null, 'private-key-b64url'],
            ['ordo_channels/push/vapid_subject', 'store', null, 'mailto:ops@example.com'],
        ]);

        self::assertSame('public-key-b64url', $this->config->getVapidPublicKey());
        self::assertSame('private-key-b64url', $this->config->getVapidPrivateKey());
        self::assertSame('mailto:ops@example.com', $this->config->getVapidSubject());
    }

    public function testPushGettersReturnEmptyStringWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getVapidPublicKey());
        self::assertSame('', $this->config->getVapidPrivateKey());
        self::assertSame('', $this->config->getVapidSubject());
    }

    public function testTwilioGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/sms/twilio_account_sid', 'store', null, 'AC123'],
            ['ordo_channels/sms/twilio_auth_token', 'store', null, 'secret-token'],
            ['ordo_channels/sms/twilio_api_key_sid', 'store', null, 'SK123'],
            ['ordo_channels/sms/twilio_api_key_secret', 'store', null, 'secret-key'],
            ['ordo_channels/sms/twilio_from_number', 'store', null, '+15550001111'],
        ]);

        self::assertSame('AC123', $this->config->getTwilioAccountSid());
        self::assertSame('secret-token', $this->config->getTwilioAuthToken());
        self::assertSame('SK123', $this->config->getTwilioApiKeySid());
        self::assertSame('secret-key', $this->config->getTwilioApiKeySecret());
        self::assertSame('+15550001111', $this->config->getTwilioFromNumber());
    }

    public function testTwilioGettersReturnEmptyStringWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getTwilioAccountSid());
        self::assertSame('', $this->config->getTwilioAuthToken());
        self::assertSame('', $this->config->getTwilioApiKeySid());
        self::assertSame('', $this->config->getTwilioApiKeySecret());
        self::assertSame('', $this->config->getTwilioFromNumber());
    }

    public function testAdAudienceAndShoppingFeedGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_integrations/ad_audience_sync/data_manager_client_id', 'store', null, 'gid'],
            ['ordo_integrations/ad_audience_sync/data_manager_client_secret', 'store', null, 'gsecret'],
            ['ordo_integrations/ad_audience_sync/data_manager_refresh_token', 'store', null, 'grefresh'],
            ['ordo_integrations/ad_audience_sync/google_ads_account_id', 'store', null, '1234567890'],
            ['ordo_integrations/ad_audience_sync/meta_access_token', 'store', null, 'mtoken'],
            ['ordo_integrations/ad_audience_sync/meta_ad_account_id', 'store', null, '9999'],
            ['ordo_integrations/ad_audience_sync/tiktok_access_token', 'store', null, 'tiktok-token'],
            ['ordo_integrations/ad_audience_sync/tiktok_advertiser_id', 'store', null, '555'],
            ['ordo_integrations/conversion_tracking/ga4_measurement_id', 'store', null, 'G-ABC123'],
            ['ordo_integrations/conversion_tracking/ga4_api_secret', 'store', null, 'ga4secret'],
            ['ordo_integrations/conversion_tracking/meta_capi_pixel_id', 'store', null, '1234567890'],
            ['ordo_integrations/conversion_tracking/meta_capi_access_token', 'store', null, 'capitoken'],
            ['ordo_integrations/shopping_feed/title', 'store', null, 'My Feed'],
            ['ordo_integrations/shopping_feed/description', 'store', null, 'My Feed Description'],
            ['ordo_integrations/meta_catalog_feed/default_brand', 'store', null, 'Acme'],
        ]);

        self::assertSame('gid', $this->config->getDataManagerClientId());
        self::assertSame('gsecret', $this->config->getDataManagerClientSecret());
        self::assertSame('grefresh', $this->config->getDataManagerRefreshToken());
        self::assertSame('1234567890', $this->config->getGoogleAdsAccountId());
        self::assertSame('mtoken', $this->config->getMetaAccessToken());
        self::assertSame('9999', $this->config->getMetaAdAccountId());
        self::assertSame('tiktok-token', $this->config->getTiktokAccessToken());
        self::assertSame('555', $this->config->getTiktokAdvertiserId());
        self::assertSame('G-ABC123', $this->config->getGa4MeasurementId());
        self::assertSame('ga4secret', $this->config->getGa4ApiSecret());
        self::assertSame('1234567890', $this->config->getMetaCapiPixelId());
        self::assertSame('capitoken', $this->config->getMetaCapiAccessToken());
        self::assertSame('My Feed', $this->config->getShoppingFeedTitle());
        self::assertSame('My Feed Description', $this->config->getShoppingFeedDescription());
        self::assertSame('Acme', $this->config->getMetaCatalogFeedDefaultBrand());
    }

    public function testAiAgentGettersDelegateToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_integrations/ai_agent/name', 'store', null, 'My Store'],
            ['ordo_integrations/ai_agent/description', 'store', null, 'A great store'],
            ['ordo_integrations/ai_agent/contact_email', 'store', null, 'shop@example.com'],
        ]);

        self::assertSame('My Store', $this->config->getAiAgentName());
        self::assertSame('A great store', $this->config->getAiAgentDescription());
        self::assertSame('shop@example.com', $this->config->getAiAgentContactEmail());
    }

    public function testAiAgentGettersReturnEmptyStringWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getAiAgentName());
        self::assertSame('', $this->config->getAiAgentDescription());
        self::assertSame('', $this->config->getAiAgentContactEmail());
    }

    /**
     * Test mode is one installation-wide switch, read at default scope only.
     */
    public function testSendTestModeReadsTheDefaultScopeSwitchAndTrimmedRecipient(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturnMap([
            ['ordo_channels/test_mode/enabled', 'default', null, true],
        ]);
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/test_mode/email_recipient', 'default', null, '  qa@example.test '],
        ]);

        self::assertTrue($this->config->isSendTestModeEnabled());
        self::assertSame('qa@example.test', $this->config->getSendTestModeEmailRecipient());
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function couponExpiryReminderDaysProvider(): array
    {
        return [
            'set' => ['5', 5],
            'zero turns it off' => ['0', 0],
            'unset falls back to 3' => [null, 3],
            'negative is off' => ['-2', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('couponExpiryReminderDaysProvider')]
    public function testCouponExpiryReminderDaysBeforeReadsTheDefaultScope(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/coupon_expiry/reminder_days_before', 'default', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getCouponExpiryReminderDaysBefore());
    }

    public function testSendTestModeIsOffWithNoRecipientWhenUnset(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturn(false);
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertFalse($this->config->isSendTestModeEnabled());
        self::assertSame('', $this->config->getSendTestModeEmailRecipient());
    }

    public function testReviewRequestMaxAgeDaysTreatsANegativeValueAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('-5');

        self::assertSame(0, $this->config->getReviewRequestMaxAgeDays());
    }

    public function testReorderMaxAgeDaysReadsTheStoreValueAndTreatsANegativeOneAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path, string $scope, ?int $storeId): ?string
                => $path === 'ordo_automation/reorder/max_age_days' ? [2 => '7', 3 => '-5'][$storeId ?? 0] ?? null : null
        );

        self::assertSame(7, $this->config->getReorderMaxAgeDays(2));
        self::assertSame(0, $this->config->getReorderMaxAgeDays(3));
        self::assertSame(30, $this->config->getReorderMaxAgeDays());
    }

    public function testStalledPaymentMaxAgeDaysTreatsANegativeValueAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('-5');

        self::assertSame(0, $this->config->getStalledPaymentMaxAgeDays());
    }

    public function testStalledPaymentMaxAgeDaysReadsItsOwnPath(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $path === 'ordo_automation/stalled_payment/max_age_days' ? '45' : null
        );

        self::assertSame(45, $this->config->getStalledPaymentMaxAgeDays());
    }

    public function testHealthAdminWarningReadsTheDefaultScopeSwitch(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturnMap([
            ['ordo_automation/health/admin_warning', 'default', null, true],
        ]);

        self::assertTrue($this->config->isHealthAdminWarningEnabled());
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function visitorTagRetentionProvider(): array
    {
        return [
            'configured' => ['30', 30],
            'unset falls back to 90' => [null, 90],
            'empty falls back to 90' => ['', 90],
            'zero is raised to 1' => ['0', 1],
            'one stays one' => ['1', 1],
        ];
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function campaignOutcomeRetentionProvider(): array
    {
        return [
            'configured' => ['400', 400],
            'unset falls back to 365' => [null, 365],
            'below 90 is raised to 90' => ['30', 90],
            'ninety stays ninety' => ['90', 90],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('campaignOutcomeRetentionProvider')]
    public function testCampaignOutcomeRetentionDays(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/health/campaign_outcome_retention_days', 'store', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getCampaignOutcomeRetentionDays());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('visitorTagRetentionProvider')]
    public function testVisitorTagRetentionDays(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/visitor_tag_retention_days', 'store', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getVisitorTagRetentionDays());
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function scheduledActionRetentionProvider(): array
    {
        return [
            'configured' => ['30', 30],
            'unset falls back to 90' => [null, 90],
            'empty falls back to 90' => ['', 90],
            'zero is raised to 1' => ['0', 1],
            'negative is raised to 1' => ['-5', 1],
            'one stays one' => ['1', 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scheduledActionRetentionProvider')]
    public function testScheduledActionRetentionDays(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/health/scheduled_action_retention_days', 'store', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getScheduledActionRetentionDays());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scheduledActionRetentionProvider')]
    public function testReminderLogRetentionDays(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/health/reminder_log_retention_days', 'store', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getReminderLogRetentionDays());
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function exhaustedRetryRetentionProvider(): array
    {
        return [
            'configured' => ['30', 30],
            'unset falls back to 90' => [null, 90],
            'empty falls back to 90' => ['', 90],
            'zero is raised to 1' => ['0', 1],
            'one stays one' => ['1', 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exhaustedRetryRetentionProvider')]
    public function testExhaustedRetryRetentionDays(mixed $stored, int $expected): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/health/exhausted_retry_retention_days', 'store', null, $stored],
        ]);

        self::assertSame($expected, $this->config->getExhaustedRetryRetentionDays());
    }

    public function testOwnerSummaryReadsTheDefaultScopeSwitch(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturnMap([
            ['ordo_automation/owner_summary/enabled', 'default', null, true],
        ]);

        self::assertTrue($this->config->isOwnerSummaryEnabled());
    }

    public function testOwnerSummaryRecipientIsTheConfiguredAddressTrimmed(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/owner_summary/recipient', 'default', null, ' owner@example.test '],
            ['trans_email/ident_general/email', 'default', null, 'general@example.test'],
        ]);

        self::assertSame('owner@example.test', $this->config->getOwnerSummaryRecipient());
    }

    public function testOwnerSummaryRecipientFallsBackToTheGeneralContact(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/owner_summary/recipient', 'default', null, '  '],
            ['trans_email/ident_general/email', 'default', null, 'general@example.test'],
        ]);

        self::assertSame('general@example.test', $this->config->getOwnerSummaryRecipient());
    }

    public function testOwnerSummaryRecipientIsEmptyWhenNeitherIsSet(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getOwnerSummaryRecipient());
    }

    public function testAbandonedCartMaxAgeDaysReadsTheStoreValueAndTreatsANegativeOneAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/abandoned_cart/max_age_days', 'store', 2, '7'],
            ['ordo_automation/abandoned_cart/max_age_days', 'store', 3, '-5'],
        ]);

        self::assertSame(7, $this->config->getAbandonedCartMaxAgeDays(2));
        self::assertSame(0, $this->config->getAbandonedCartMaxAgeDays(3));
    }

    public function testCheckoutAbandonmentMaxAgeDaysReadsTheStoreValueAndTreatsANegativeOneAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/checkout_abandonment/max_age_days', 'store', 2, '7'],
            ['ordo_automation/checkout_abandonment/max_age_days', 'store', 3, '-5'],
            ['ordo_automation/checkout_abandonment/max_age_days', 'store', 4, '0'],
        ]);

        self::assertSame(7, $this->config->getCheckoutAbandonmentMaxAgeDays(2));
        self::assertSame(0, $this->config->getCheckoutAbandonmentMaxAgeDays(3));
        self::assertSame(0, $this->config->getCheckoutAbandonmentMaxAgeDays(4));
    }

    public function testWishlistAbandonmentMaxAgeDaysTreatsANegativeValueAsNoLimit(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('-5');

        self::assertSame(0, $this->config->getWishlistAbandonmentMaxAgeDays());
    }

    public function testIntGettersUseDefaultWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame(3, $this->config->getReorderMinOrders());
        self::assertSame(2, $this->config->getReorderLeadDays());
        self::assertSame(120, $this->config->getAbandonedCartDelayMinutes());
        self::assertSame(1, $this->config->getAbandonedCartMaxReminders());
        self::assertSame(30, $this->config->getAbandonedCartMaxAgeDays());
        self::assertSame(60, $this->config->getBrowseAbandonmentDelayMinutes());
        self::assertSame(1, $this->config->getBrowseAbandonmentMaxReminders());
        self::assertSame(60, $this->config->getCheckoutAbandonmentDelayMinutes());
        self::assertSame(1, $this->config->getCheckoutAbandonmentMaxReminders());
        self::assertSame(30, $this->config->getCheckoutAbandonmentMaxAgeDays());
        self::assertSame(2, $this->config->getOfferLeadDays());
        self::assertSame(1, $this->config->getOfferMaxSelfExtensions());
        self::assertSame(7, $this->config->getOfferSelfExtensionDays());
        self::assertSame(80, $this->config->getCreditLimitWarningThreshold());
        self::assertSame(14, $this->config->getReviewRequestDelayDays());
        self::assertSame(30, $this->config->getReviewRequestMaxAgeDays());
        self::assertSame(30, $this->config->getStalledPaymentMaxAgeDays());
        self::assertSame(7, $this->config->getWishlistAbandonmentDelayDays());
        self::assertSame(1, $this->config->getWishlistAbandonmentMaxReminders());
        self::assertSame(30, $this->config->getWishlistAbandonmentMaxAgeDays());
        self::assertSame(7, $this->config->getCreditLimitAlertCooldownDays());
        self::assertSame(90, $this->config->getWinBackInactiveDays());
        self::assertSame(3, $this->config->getClvProjectionYears());
        self::assertSame(1, $this->config->getClvMinTenureMonths());
        self::assertSame(2, $this->config->getOrderApprovalEscalationDays());
        self::assertSame(3, $this->config->getOrderApprovalEscalationMaxRemindersPerTier());
        self::assertSame(7, $this->config->getTrackingRetentionDays());
        self::assertSame(3, $this->config->getTrackingViewThreshold());
        self::assertSame(1, $this->config->getTrackingClickThreshold());
        self::assertSame(15, $this->config->getPopupPollIntervalSeconds());
        self::assertSame(20, $this->config->getNotificationPollIntervalSeconds());
        self::assertSame(25, $this->config->getNpsSurveyPollIntervalSeconds());
        self::assertSame(24, $this->config->getPopupFrequencyCapHours());
        self::assertSame(30, $this->config->getPopupMaxAgeDays());
        self::assertSame(100, $this->config->getScoreThreshold());
        self::assertSame(100, $this->config->getLoyaltySilverThreshold());
        self::assertSame(500, $this->config->getLoyaltyGoldThreshold());
        self::assertSame(5, $this->config->getFrequencyCapMaxMessages());
        self::assertSame(24, $this->config->getFrequencyCapWindowHours());
        self::assertSame(180, $this->config->getMessageLogRetentionDays());
        self::assertSame(14, $this->config->getAttributionWindowDays());
        self::assertSame(21, $this->config->getQuietHoursStartHour());
        self::assertSame(8, $this->config->getQuietHoursEndHour());
        self::assertSame(1, $this->config->getTwilioMaxRequestsPerSecond());
        self::assertSame(5, $this->config->getWhatsAppMaxRequestsPerSecond());
        self::assertSame(20, $this->config->getPushMaxRequestsPerSecond());
        self::assertSame(5, $this->config->getWebhookMaxRequestsPerSecond());
        self::assertSame(200, $this->config->getPriceWatchScanBatchSize());
        self::assertSame(2, $this->config->getAiMaxRequestsPerSecond());
        self::assertSame(24, $this->config->getAbandonedCartFallbackDelayHours());
        self::assertSame(0, $this->config->getAbandonedCartFallbackWhatsAppTemplateId());
        self::assertSame(100, $this->config->getAbTestMinSampleSize());
        self::assertSame(AbTestDecisionMetric::CTR, $this->config->getAbTestDecisionMetric());
        self::assertSame(60, $this->config->getAiAgentRateLimitPerMinute());
        self::assertSame(5, $this->config->getAiAgentEstimatedDeliveryDays());
        self::assertSame(30, $this->config->getCustomerInactiveRefireCooldownDays());
        self::assertSame(7, $this->config->getAnomalyLookbackDays());
        self::assertSame(20, $this->config->getAnomalyMinSampleSize());
        self::assertSame(30, $this->config->getAnomalyRevenueDropThresholdPercent());
        self::assertSame(50, $this->config->getAnomalyConversionOutlierThresholdPercent());
        self::assertSame(7, $this->config->getAnomalyAlertCooldownDays());
        self::assertSame(4, $this->config->getStalledPaymentLeadHours());
    }

    public function testOutboundRateLimitGettersReturnAnExplicitZeroRatherThanFallingBackToTheDefault(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');

        self::assertSame(0, $this->config->getTwilioMaxRequestsPerSecond());
        self::assertSame(0, $this->config->getWhatsAppMaxRequestsPerSecond());
        self::assertSame(0, $this->config->getPushMaxRequestsPerSecond());
        self::assertSame(0, $this->config->getWebhookMaxRequestsPerSecond());
        self::assertSame(0, $this->config->getAiMaxRequestsPerSecond());
    }

    public function testWebhookOutboundUrlReturnsTheConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('https://erp.example.test/ordo-webhook');

        self::assertSame('https://erp.example.test/ordo-webhook', $this->config->getWebhookOutboundUrl());
    }

    public function testWebhookOutboundUrlIsEmptyWhenUnconfigured(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getWebhookOutboundUrl());
    }

    public function testGetOllamaBaseUrlReturnsTheConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('http://ollama.local:11434');

        self::assertSame('http://ollama.local:11434', $this->config->getOllamaBaseUrl());
    }

    public function testGetOllamaBaseUrlIsEmptyWhenUnconfigured(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('', $this->config->getOllamaBaseUrl());
    }

    public function testGetOllamaModelReturnsTheConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('llama3.1');

        self::assertSame('llama3.1', $this->config->getOllamaModel());
    }

    public function testGetOllamaModelFallsBackToLlama32WhenUnconfigured(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame('llama3.2', $this->config->getOllamaModel());
    }

    public function testGetAbandonedCartFallbackChannelReturnsTheConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('whatsapp');

        self::assertSame('whatsapp', $this->config->getAbandonedCartFallbackChannel());
    }

    public function testGetAbandonedCartFallbackChannelFallsBackToSmsWhenUnconfigured(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame(AbandonedCartFallbackChannel::SMS, $this->config->getAbandonedCartFallbackChannel());
    }

    public function testWebhookSecretsDecryptTheirConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/webhook/outbound_secret', 'store', null, 'webhook-outbound-secret'],
            ['ordo_channels/webhook/inbound_secret', 'store', null, 'webhook-inbound-secret'],
        ]);

        self::assertSame('webhook-outbound-secret', $this->config->getWebhookOutboundSecret());
        self::assertSame('webhook-inbound-secret', $this->config->getWebhookInboundSecret());
    }

    public function testOrderApprovalEscalationChainEmailsSplitsAndTrimsLines(): void
    {
        $this->scopeConfig->method('getValue')->willReturn("first@example.com\n second@example.com \r\n\nthird@example.com");

        self::assertSame(
            ['first@example.com', 'second@example.com', 'third@example.com'],
            $this->config->getOrderApprovalEscalationChainEmails()
        );
    }

    public function testOrderApprovalEscalationChainEmailsIsEmptyWhenUnconfigured(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame([], $this->config->getOrderApprovalEscalationChainEmails());
    }

    public function testQuietHoursHourGettersClampOutOfRangeConfigValues(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/quiet_hours/start_hour', 'store', null, '99'],
            ['ordo_channels/quiet_hours/end_hour', 'store', null, '-5'],
        ]);

        self::assertSame(23, $this->config->getQuietHoursStartHour());
        self::assertSame(0, $this->config->getQuietHoursEndHour());
    }

    public function testIntGetterHonorsExplicitZero(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0');

        self::assertSame(0, $this->config->getTrackingRetentionDays());
    }

    public function testIntGetterUsesConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('42');

        self::assertSame(42, $this->config->getReorderMinOrders());
    }

    public function testAbandonedCartMinSubtotalIsFloat(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('99.90');

        self::assertSame(99.9, $this->config->getAbandonedCartMinSubtotal());
    }

    public function testCheckoutAbandonmentMinSubtotalIsFloat(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('49.90');

        self::assertSame(49.9, $this->config->getCheckoutAbandonmentMinSubtotal());
    }

    public function testGetReorderAtRiskDriftRatioUsesDefaultWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame(0.75, $this->config->getReorderAtRiskDriftRatio());
    }

    public function testGetReorderAtRiskDriftRatioUsesConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0.9');

        self::assertSame(0.9, $this->config->getReorderAtRiskDriftRatio());
    }

    public function testGetChurnRiskAtRiskRatioUsesDefaultWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        self::assertSame(0.75, $this->config->getChurnRiskAtRiskRatio());
    }

    public function testGetChurnRiskAtRiskRatioUsesConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn('0.9');

        self::assertSame(0.9, $this->config->getChurnRiskAtRiskRatio());
    }

    public function testGetAbTestDecisionMetricUsesConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(AbTestDecisionMetric::REVENUE);

        self::assertSame(AbTestDecisionMetric::REVENUE, $this->config->getAbTestDecisionMetric());
    }

    public function testNewsletterConsentIsReadForTheSubscribersStore(): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturnMap([
            ['ordo_channels/email/newsletter_consent', 'store', 3, true],
            ['ordo_channels/email/newsletter_consent', 'store', null, false],
        ]);

        self::assertTrue($this->config->isNewsletterConsentEnabled(3));
        self::assertFalse($this->config->isNewsletterConsentEnabled());
    }

    public function testCookieConsentSettings(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_tracking/tracking/cookie_consent', 'store', 3, 'other'],
            ['ordo_tracking/tracking/cookie_consent_name', 'store', 3, ' cookie-answer '],
            ['ordo_tracking/tracking/cookie_consent_text', 'store', 3, "marketing:true\n"],
        ]);

        self::assertSame('other', $this->config->getCookieConsentMode(3));
        self::assertSame('cookie-answer', $this->config->getCookieConsentName(3));
        self::assertSame('marketing:true', $this->config->getCookieConsentText(3));
        self::assertSame('0', $this->config->getCookieConsentMode());
        self::assertSame('', $this->config->getCookieConsentName());
        self::assertSame('', $this->config->getCookieConsentText());
    }

    /**
     * @return array<string, array{bool, string|null, bool}>
     */
    public static function ownEmailTracking(): array
    {
        return [
            'on' => [true, null, true],
            'off' => [false, null, false],
            'on, but SendGrid reports already' => [true, 'sg-key', false],
        ];
    }

    #[DataProvider('ownEmailTracking')]
    public function testOwnEmailTrackingIsNotUsedTogetherWithSendGrid(bool $flag, ?string $key, bool $expected): void
    {
        $this->scopeConfig->method('isSetFlag')->willReturnMap([
            ['ordo_channels/email/own_tracking', 'store', 3, $flag],
        ]);
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/email/sendgrid_webhook_verification_key', 'store', 3, $key],
        ]);

        self::assertSame($expected, $this->config->isOwnEmailTrackingEnabled(3));
    }

    public function testObscureFieldGettersDecryptTheirConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/email/sendgrid_webhook_verification_key', 'store', null, 'sg-verify-secret'],
            ['ordo_channels/whatsapp/access_token', 'store', null, 'wa-access-secret'],
            ['ordo_channels/whatsapp/app_secret', 'store', null, 'wa-app-secret'],
            ['ordo_channels/whatsapp/webhook_verify_token', 'store', null, 'wa-verify-secret'],
        ]);

        self::assertSame('sg-verify-secret', $this->config->getSendGridWebhookVerificationKey());
        self::assertSame('wa-access-secret', $this->config->getWhatsAppAccessToken());
        self::assertSame('wa-app-secret', $this->config->getWhatsAppAppSecret());
        self::assertSame('wa-verify-secret', $this->config->getWhatsAppWebhookVerifyToken());
    }

    public function testWhatsAppPhoneNumberIdAndBusinessAccountIdAreNotEncrypted(): void
    {
        // Unlike the other WhatsApp getters above, these two read scopeConfig directly (not
        // through decryptedConfig()) - real Meta identifiers, not secrets, so there's nothing to
        // decrypt.
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_channels/whatsapp/phone_number_id', 'store', null, '123456789012345'],
            ['ordo_channels/whatsapp/business_account_id', 'store', null, '987654321098765'],
        ]);

        self::assertSame('123456789012345', $this->config->getWhatsAppPhoneNumberId());
        self::assertSame('987654321098765', $this->config->getWhatsAppBusinessAccountId());
    }

    public function testGetLoyaltyPointsPerDollarDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_points/points_per_dollar', 'store', null, '3'],
        ]);

        self::assertSame(3, $this->config->getLoyaltyPointsPerDollar());
    }

    public function testGetLoyaltyPointsPerDollarDefaultsToOne(): void
    {
        self::assertSame(1, $this->config->getLoyaltyPointsPerDollar());
    }

    public function testGetLoyaltyPointsRedemptionCostDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_points/redemption_cost', 'store', null, '250'],
        ]);

        self::assertSame(250, $this->config->getLoyaltyPointsRedemptionCost());
    }

    public function testGetLoyaltyPointsRedemptionCostDefaultsToFiveHundred(): void
    {
        self::assertSame(500, $this->config->getLoyaltyPointsRedemptionCost());
    }

    public function testGetLoyaltyPointsRedemptionRuleIdDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_points/redemption_rule_id', 'store', null, '9'],
        ]);

        self::assertSame(9, $this->config->getLoyaltyPointsRedemptionRuleId());
    }

    public function testGetLoyaltyPointsRedemptionRuleIdDefaultsToZero(): void
    {
        self::assertSame(0, $this->config->getLoyaltyPointsRedemptionRuleId());
    }

    public function testGetLoyaltyPointsExpiryDaysDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_points/expiry_days', 'store', null, '180'],
        ]);

        self::assertSame(180, $this->config->getLoyaltyPointsExpiryDays());
    }

    public function testGetLoyaltyPointsExpiryDaysDefaultsToZero(): void
    {
        self::assertSame(0, $this->config->getLoyaltyPointsExpiryDays());
    }

    public function testGetLoyaltyPointsExpiryWarningDaysDelegatesToScopeConfig(): void
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['ordo_automation/loyalty_points/expiry_warning_days', 'store', null, '7'],
        ]);

        self::assertSame(7, $this->config->getLoyaltyPointsExpiryWarningDays());
    }

    public function testGetLoyaltyPointsExpiryWarningDaysDefaultsToZero(): void
    {
        self::assertSame(0, $this->config->getLoyaltyPointsExpiryWarningDays());
    }
}
