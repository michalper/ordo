<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Email;

use Magento\Framework\Encryption\EncryptorInterface;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\Email\EmailRecipient;
use Ordo\Automation\Model\Email\EmailRecipientResolver;
use Ordo\Automation\Model\Email\GuestEmailConsent;
use Ordo\Automation\Model\Email\GuestUnsubscribe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GuestUnsubscribeTest extends TestCase
{
    public function testOnlyALinkWeSignedIsValid(): void
    {
        $links = $this->links(null);
        $token = $links->generate(7);

        self::assertMatchesRegularExpression('/^order-7\.[0-9a-f]{64}$/', $token);
        self::assertTrue($links->isValid($token));
        foreach (['', 'order-8' . substr($token, 7), $token . 'x', 'x' . $token, substr($token, 6), 'order-7.'] as $bad) {
            self::assertFalse($links->isValid($bad), $bad);
            self::assertFalse($links->unsubscribe($bad), $bad);
        }
    }

    #[DataProvider('recipients')]
    public function testTheAnswerIsKeptWhereTheNextEmailLooksForIt(
        ?EmailRecipient $recipient,
        int $guests,
        int $customers
    ): void {
        $guestConsent = $this->createMock(GuestEmailConsent::class);
        $guestConsent->expects(self::exactly($guests))->method('withdraw')->with('a@example.test', 4);
        $consent = $this->createMock(ConsentManager::class);
        $consent->expects(self::exactly($customers))->method('setConsent')
            ->with(42, ConsentChannel::Email, false, 'unsubscribe_link');
        $links = $this->links($recipient, $guestConsent, $consent);

        self::assertSame($recipient !== null, $links->unsubscribe($links->generate(7)));
    }

    /**
     * @return array<string, array{EmailRecipient|null, int, int}>
     */
    public static function recipients(): array
    {
        return [
            'guest' => [new EmailRecipient(null, 'a@example.test', 'A', 4, 7), 1, 0],
            'has an account now' => [new EmailRecipient(42, 'a@example.test', 'A', 4), 0, 1],
            'order deleted' => [null, 0, 0],
        ];
    }

    private function links(
        ?EmailRecipient $recipient,
        ?GuestEmailConsent $guestConsent = null,
        ?ConsentManager $consent = null
    ): GuestUnsubscribe {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $data): string => hash('sha256', $data));
        $recipients = $this->createStub(EmailRecipientResolver::class);
        $recipients->method('forGuestOrder')->willReturnMap([[7, $recipient]]);

        return new GuestUnsubscribe(
            $encryptor,
            $recipients,
            $guestConsent ?? $this->createStub(GuestEmailConsent::class),
            $consent ?? $this->createStub(ConsentManager::class)
        );
    }
}
