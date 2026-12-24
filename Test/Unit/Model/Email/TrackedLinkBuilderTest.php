<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Email;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrackedLinkBuilderTest extends TestCase
{
    private const string IMAGE = '<img src="https://shop.example/pl/ordo/email/open?m=id%40shop.example" width="1"'
        . ' height="1" alt="" style="border:0"/>';

    private function builder(): TrackedLinkBuilder
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example/pl/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnMap([[3, $store]]);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $data): string => hash('sha256', $data));

        return new TrackedLinkBuilder($encryptor, $storeManager);
    }

    private function click(string $url): string
    {
        return 'https://shop.example/pl/ordo/email/click?m=id%40shop.example&amp;u=' . urlencode($url)
            . '&amp;s=' . hash('sha256', 'email-click|id@shop.example|' . $url);
    }

    public function testSendsEveryLinkThroughTheStoreAndAddsTheImageBeforeTheEndOfTheBody(): void
    {
        $html = "<BODY><a class=\"b\" href=\"https://shop.example/a?x=1&amp;y=2#top\">A</a>"
            . "<A\nhref = 'http://other.example/ż'>B</A></BODY></html>";

        self::assertSame(
            '<BODY><a class="b" href="' . $this->click('https://shop.example/a?x=1&y=2#top') . '">A</a>'
            . "<A\nhref = '" . $this->click('http://other.example/ż') . "'>B</A>" . self::IMAGE . '</BODY></html>',
            $this->builder()->addTracking($html, 'id@shop.example', 3)
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function untouchedHtml(): array
    {
        return [
            'mail and phone' => ['<a href="mailto:a@shop.example">m</a><a href="tel:123">t</a>'],
            'anchor in the email' => ['<a href="#top">up</a>'],
            'no address' => ['<a name="top">up</a>'],
            'another attribute' => ['<a data-href="https://shop.example/">x</a>'],
            'not a link' => ['<link href="https://shop.example/a.css"><img src="https://shop.example/a.png">'],
            'unsubscribe' => ['<a href="https://shop.example/pl/ordo/email/unsubscribe/token/1.email.x">u</a>'],
            'too long to save' => ['<a href="https://shop.example/' . str_repeat('a', 1004) . '">l</a>'],
        ];
    }

    #[DataProvider('untouchedHtml')]
    public function testLeavesTheRestAlone(string $html): void
    {
        self::assertSame($html . self::IMAGE, $this->builder()->addTracking($html, 'id@shop.example', 3));
    }

    public function testTheLongestAddressThatCanBeSavedIsTracked(): void
    {
        $url = 'https://shop.example/' . str_repeat('ż', 1003);

        self::assertStringContainsString(
            $this->click($url),
            $this->builder()->addTracking('<a href="' . $url . '">l</a>', 'id@shop.example', 3)
        );
    }

    public function testKeepsAnEmailTheRegularExpressionCannotRead(): void
    {
        // Not valid HTML, but a value that makes PCRE give up with the limit below.
        $html = '<a ' . str_repeat('x ', 2000) . 'href="https://shop.example/">l</a>';
        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '10');
        ini_set('pcre.jit', '0');
        try {
            $tracked = $this->builder()->addTracking($html, 'id@shop.example', 3);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }

        self::assertSame($html . self::IMAGE, $tracked);
    }

    public function testASignatureFitsOneMessageAndOneAddressOnly(): void
    {
        $builder = $this->builder();
        $signature = hash('sha256', 'email-click|id@shop.example|https://shop.example/');

        self::assertTrue($builder->isValid('id@shop.example', 'https://shop.example/', $signature));
        self::assertFalse($builder->isValid('id@shop.example', 'https://evil.example/', $signature));
        self::assertFalse($builder->isValid('other@shop.example', 'https://shop.example/', $signature));
        self::assertFalse($builder->isValid('id@shop.example', 'https://shop.example/', ''));
    }
}
