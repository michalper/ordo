<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\Email;

use Magento\Framework\Mail\MimePartInterfaceFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;
use Ordo\Automation\Plugin\Email\MimePartTrackingPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MimePartTrackingPluginTest extends TestCase
{
    /**
     * @param array<string, mixed> $data
     * @return array<array-key, mixed>
     */
    private function create(?string $messageId, bool $isEnabled, array $data): array
    {
        $holder = new PendingMessageIdHolder();
        if ($messageId !== null) {
            $holder->set($messageId, 3);
        }
        $config = $this->createStub(Config::class);
        $config->method('isOwnEmailTrackingEnabled')->willReturnMap([[3, $isEnabled], [null, $isEnabled]]);
        $builder = $this->createStub(TrackedLinkBuilder::class);
        $builder->method('addTracking')->willReturnMap([['<p>hi</p>', 'id@shop.example', 3, '<p>tracked</p>']]);

        $result = (new MimePartTrackingPlugin($holder, $config, $builder))
            ->beforeCreate($this->createStub(MimePartInterfaceFactory::class), $data);
        self::assertSame($messageId, $holder->getMessageId(), 'the id is still needed for the message itself');

        return $result;
    }

    public function testTracksTheHtmlOfALoggedEmail(): void
    {
        self::assertSame(
            [['content' => '<p>tracked</p>', 'type' => 'text/html']],
            $this->create('id@shop.example', true, ['content' => '<p>hi</p>', 'type' => 'text/html'])
        );
    }

    /**
     * @return array<string, array{string|null, bool, array<string, mixed>}>
     */
    public static function untrackedParts(): array
    {
        $html = ['content' => '<p>hi</p>', 'type' => 'text/html'];

        return [
            'another email of the store' => [null, true, $html],
            'switched off' => ['id@shop.example', false, $html],
            'plain text' => ['id@shop.example', true, ['content' => 'hi', 'type' => 'text/plain']],
            'no type' => ['id@shop.example', true, ['content' => '<p>hi</p>']],
            'no text' => ['id@shop.example', true, ['content' => null, 'type' => 'text/html']],
            'nothing' => ['id@shop.example', true, []],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('untrackedParts')]
    public function testLeavesTheRestAlone(?string $messageId, bool $isEnabled, array $data): void
    {
        self::assertSame([$data], $this->create($messageId, $isEnabled, $data));
    }
}
