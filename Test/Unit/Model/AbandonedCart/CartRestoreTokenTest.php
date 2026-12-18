<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\AbandonedCart;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CartRestoreTokenTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private CartRestoreToken $token;

    protected function setUp(): void
    {
        // A stand-in for the installation's keyed hash: deterministic, and different per input.
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(fn (string $data) => hash('sha256', 'key|' . $data));
        $this->token = new CartRestoreToken($encryptor);
    }

    public function testAFreshTokenResolvesToItsCartUntilItExpires(): void
    {
        $token = $this->token->generate(42, self::NOW);
        $expiresAt = self::NOW + 30 * 86400;

        self::assertStringStartsWith('42.' . $expiresAt . '.', $token);
        self::assertSame(42, $this->token->resolve($token, self::NOW));
        self::assertSame(42, $this->token->resolve($token, $expiresAt));
        self::assertNull($this->token->resolve($token, $expiresAt + 1));
    }

    /**
     * @return array<string, array{callable(string): string}>
     */
    public static function tamperedProvider(): array
    {
        return [
            'another cart' => [fn (string $t) => '43' . substr($t, 2)],
            'a later expiry' => [fn (string $t) => preg_replace('/^42\.(\d+)\./', '42.9999999999.', $t)],
            'a wrong signature' => [fn (string $t) => substr($t, 0, -1) . (str_ends_with($t, 'a') ? 'b' : 'a')],
            'missing a part' => [fn (string $t) => substr($t, 0, (int) strrpos($t, '.'))],
            'a non-numeric id' => [fn (string $t) => 'x' . $t],
            'empty' => [fn (string $t) => ''],
        ];
    }

    /**
     * @param callable(string): string $tamper
     */
    #[DataProvider('tamperedProvider')]
    public function testATamperedOrMalformedTokenResolvesToNothing(callable $tamper): void
    {
        $token = (string) $tamper($this->token->generate(42, self::NOW));

        self::assertNull($this->token->resolve($token, self::NOW));
    }

    public function testTheLinkPointsAtTheCartStoreViewsStorefront(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturnMap([[UrlInterface::URL_TYPE_LINK, null, 'https://shop.example/de/']]);

        $url = $this->token->restoreUrl(42, $store);

        self::assertMatchesRegularExpression(
            '#^https://shop\.example/de/ordo/cart/restore/\?token=42\.\d+\.[0-9a-f]{64}$#',
            $url
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(42, $this->token->resolve((string) $query['token']));
    }
}
