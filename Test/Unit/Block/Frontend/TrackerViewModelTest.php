<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Frontend;

use Magento\Framework\UrlInterface;
use Ordo\Automation\Block\Frontend\TrackerViewModel;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\TrackingConsent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrackerViewModelTest extends TestCase
{
    public function testIsTrackingEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isTrackingEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isTrackingEnabled());
    }

    public function testIsTrackingEnabledReturnsFalseWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isTrackingEnabled')->willReturn(false);

        self::assertFalse((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isTrackingEnabled());
    }

    public function testIsPollEnabledReturnsFalseWhenAllThreeConcernsAreDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPopupEnabled')->willReturn(false);
        $config->method('isNotificationEnabled')->willReturn(false);
        $config->method('isNpsSurveyEnabled')->willReturn(false);

        self::assertFalse((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isPollEnabled());
    }

    public function testIsPollEnabledReturnsTrueWhenOnlyOneConcernIsEnabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPopupEnabled')->willReturn(false);
        $config->method('isNotificationEnabled')->willReturn(true);
        $config->method('isNpsSurveyEnabled')->willReturn(false);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isPollEnabled());
    }

    public function testGetPollIntervalSecondsReturnsTheFastestEnabledConcernsInterval(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPopupEnabled')->willReturn(true);
        $config->method('getPopupPollIntervalSeconds')->willReturn(15);
        $config->method('isNotificationEnabled')->willReturn(true);
        $config->method('getNotificationPollIntervalSeconds')->willReturn(5);
        $config->method('isNpsSurveyEnabled')->willReturn(true);
        $config->method('getNpsSurveyPollIntervalSeconds')->willReturn(25);

        self::assertSame(5, (new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->getPollIntervalSeconds());
    }

    public function testGetPollIntervalSecondsIgnoresDisabledConcernsOwnInterval(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPopupEnabled')->willReturn(true);
        $config->method('getPopupPollIntervalSeconds')->willReturn(15);
        $config->method('isNotificationEnabled')->willReturn(false);
        $config->method('getNotificationPollIntervalSeconds')->willReturn(1);
        $config->method('isNpsSurveyEnabled')->willReturn(false);

        self::assertSame(15, (new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->getPollIntervalSeconds());
    }

    public function testIsPushEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPushEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isPushEnabled());
    }

    public function testGetVapidPublicKeyReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getVapidPublicKey')->willReturn('public-key-b64url');

        self::assertSame('public-key-b64url', (new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->getVapidPublicKey());
    }

    public function testIsGtmBridgeEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isGtmBridgeEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isGtmBridgeEnabled());
    }

    public function testIsExitIntentEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isExitIntentEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isExitIntentEnabled());
    }

    public function testIsSocialProofEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSocialProofEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isSocialProofEnabled());
    }

    public function testIsLowStockWidgetEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLowStockWidgetEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isLowStockWidgetEnabled());
    }

    public function testIsCrossSellWidgetEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCrossSellWidgetEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isCrossSellWidgetEnabled());
    }

    public function testIsChannelConsentCaptureEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isChannelConsentCaptureEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isChannelConsentCaptureEnabled());
    }

    public function testIsEmailCaptureEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isEmailCaptureEnabled')->willReturn(true);

        self::assertTrue((new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class)))->isEmailCaptureEnabled());
    }

    public function testEmailCaptureCopyDelegatesToConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getEmailCaptureDelaySeconds')->willReturn(12);
        $config->method('getEmailCaptureHeadline')->willReturn('Headline');
        $config->method('getEmailCaptureBody')->willReturn('Body');
        $config->method('getEmailCaptureCtaLabel')->willReturn('Go');

        $viewModel = new TrackerViewModel($config, $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class));

        self::assertSame(12, $viewModel->getEmailCaptureDelaySeconds());
        self::assertSame('Headline', $viewModel->getEmailCaptureHeadline());
        self::assertSame('Body', $viewModel->getEmailCaptureBody());
        self::assertSame('Go', $viewModel->getEmailCaptureCtaLabel());
    }

    public function testEmailCaptureConfirmTextAsksToCheckTheInbox(): void
    {
        $viewModel = new TrackerViewModel($this->createStub(Config::class), $this->createStub(TrackingConsent::class), $this->createStub(UrlInterface::class));

        self::assertSame(
            'Almost done! Check your inbox and click the link in our email to confirm your subscription.',
            $viewModel->getEmailCaptureConfirmText()
        );
    }

    public function testPassesOnWhichCookieHoldsTheConsent(): void
    {
        $consent = $this->createStub(TrackingConsent::class);
        $consent->method('isRequired')->willReturn(true);
        $consent->method('getCookieName')->willReturn('cookie-answer');
        $consent->method('getExpectedText')->willReturn('marketing:true');
        $viewModel = new TrackerViewModel(
            $this->createStub(Config::class),
            $consent,
            $this->createStub(UrlInterface::class)
        );

        self::assertTrue($viewModel->isCookieConsentRequired());
        self::assertSame('cookie-answer', $viewModel->getConsentCookieName());
        self::assertSame('marketing:true', $viewModel->getConsentCookieText());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function storeAddresses(): array
    {
        return [
            'an ordinary shop' => ['https://shop.test/ordo/track/', '/ordo/track/'],
            'a shop in a subfolder' => ['http://shop.test:8080/shop/ordo/track/', '/shop/ordo/track/'],
            'a store code in the address' => ['https://shop.test/pl/ordo/track/', '/pl/ordo/track/'],
        ];
    }

    #[DataProvider('storeAddresses')]
    public function testTrackPathFollowsTheAddressOfTheStore(string $url, string $path): void
    {
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->expects(self::once())->method('getUrl')->with('ordo/track')->willReturn($url);

        self::assertSame($path, (new TrackerViewModel(
            $this->createStub(Config::class),
            $this->createStub(TrackingConsent::class),
            $urlBuilder
        ))->getTrackPath());
    }
}
