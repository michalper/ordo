<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Track;

use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\TrackingConsent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrackingConsentTest extends TestCase
{
    /**
     * @param array<string, string> $cookies
     */
    private function consent(string $mode, string $name, string $text, array $cookies): TrackingConsent
    {
        $config = $this->createStub(Config::class);
        $config->method('getCookieConsentMode')->willReturn($mode);
        $config->method('getCookieConsentName')->willReturn($name);
        $config->method('getCookieConsentText')->willReturn($text);
        $cookieManager = $this->createStub(CookieManagerInterface::class);
        $cookieManager->method('getCookie')->willReturnCallback(
            static fn (string $cookie): ?string => $cookies[$cookie] ?? null
        );
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn('1');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new TrackingConsent($config, $cookieManager, $storeManager);
    }

    /**
     * @return array<string, array{string, string, string, array<string, string>, bool}>
     */
    public static function answers(): array
    {
        return [
            'the store does not ask' => ['0', '', '', [], true],
            'Magento, no answer yet' => ['magento', '', '', [], false],
            'Magento, accepted' => ['magento', '', '', ['user_allowed_save_cookie' => '{"1":1}'], true],
            'Magento, another website' => ['magento', '', '', ['user_allowed_save_cookie' => '{"11":1}'], false],
            'other tool, no answer yet' => ['other', 'answer', 'ads:yes', [], false],
            'other tool, accepted' => ['other', 'answer', 'ads:yes', ['answer' => '{ads:yes}'], true],
            'other tool, refused' => ['other', 'answer', 'ads:yes', ['answer' => '{ads:no}'], false],
            'other tool, any value' => ['other', 'answer', '', ['answer' => '1'], true],
            'other tool, empty value' => ['other', 'answer', '', ['answer' => ''], false],
            'other tool, not set up' => ['other', '', '', ['answer' => '1'], false],
            'a name PHP changes' => ['other', 'my.answer now', '', ['my_answer_now' => '1'], true],
        ];
    }

    /**
     * @param array<string, string> $cookies
     */
    #[DataProvider('answers')]
    public function testReadsTheAnswer(string $mode, string $name, string $text, array $cookies, bool $expected): void
    {
        self::assertSame($expected, $this->consent($mode, $name, $text, $cookies)->isGiven());
    }

    public function testTellsTheBrowserWhichCookieToRead(): void
    {
        $magento = $this->consent('magento', 'ignored', 'ignored', []);
        self::assertTrue($magento->isRequired());
        self::assertSame('user_allowed_save_cookie', $magento->getCookieName());
        self::assertSame('"1":1', $magento->getExpectedText());

        $other = $this->consent('other', 'my.answer', 'ads:yes', []);
        self::assertTrue($other->isRequired());
        self::assertSame('my.answer', $other->getCookieName());
        self::assertSame('ads:yes', $other->getExpectedText());

        self::assertFalse($this->consent('0', '', '', [])->isRequired());
    }
}
