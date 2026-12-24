<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Email\EmailEngagementRecorder;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The store's own open and click tracking (docs/adr/0162) with Magento's real mail builder and
 * database. Nothing is sent. Needs no SendGrid key and no saved value of the setting.
 */
class OwnEmailTrackingTest extends TestCase
{
    private const string SETTING = 'ordo_channels/email/own_tracking';

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private ResourceConnection $resource;
    private string $messageId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode(Area::AREA_FRONTEND);
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        // The shop's address is part of the id: a long one must not be cut off in the database.
        $this->messageId = 'ordo.' . bin2hex(random_bytes(16)) . '@shop.a-company-with-a-long-name.example';
    }

    protected function tearDown(): void
    {
        $this->setTracking(null);
        self::$objectManager->get(PendingMessageIdHolder::class)->consume();
        $this->connection->delete(
            $this->resource->getTableName('ordo_message_log'),
            ['provider_message_id = ?' => "<{$this->messageId}>"]
        );
    }

    public function testARealEmailIsTrackedOnlyWhenSwitchedOn(): void
    {
        $storeId = (int) self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId();

        self::assertStringNotContainsString('/ordo/email/click', $this->buildEmail($storeId, false));

        $html = $this->buildEmail($storeId, true);
        self::assertStringContainsString('/ordo/email/open?m=' . urlencode($this->messageId), $html);
        self::assertStringContainsString('/ordo/email/unsubscribe/token/1.email.x"', $html);
        self::assertSame(1, preg_match('~href="[^"]*/ordo/email/click\?([^"]+)"~', $html, $match));
        parse_str(html_entity_decode($match[1]), $params);
        self::assertSame($this->messageId, $params['m']);
        self::assertIsString($params['u']);
        self::assertIsString($params['s']);
        self::assertStringStartsWith('http', $params['u']);
        self::assertTrue(
            self::$objectManager->get(TrackedLinkBuilder::class)->isValid($this->messageId, $params['u'], $params['s'])
        );
    }

    public function testCountsOneOpenAndOneClickPerLink(): void
    {
        $this->connection->insert($this->resource->getTableName('ordo_message_log'), [
            'channel' => 'email',
            'to_address' => 'tracking@example.com',
            'provider_message_id' => "<{$this->messageId}>",
        ]);
        $logId = $this->connection->lastInsertId();
        $recorder = self::$objectManager->get(EmailEngagementRecorder::class);

        foreach ([1, 2] as $ignored) {
            $recorder->recordOpened($this->messageId);
            $recorder->recordClicked($this->messageId, 'https://shop.example/a');
        }
        $recorder->recordClicked($this->messageId, 'https://shop.example/b');
        $recorder->recordOpened('unknown@shop.example');

        self::assertSame(
            [['opened', null], ['clicked', 'https://shop.example/a'], ['clicked', 'https://shop.example/b']],
            array_map('array_values', $this->connection->fetchAll(
                $this->connection->select()
                    ->from($this->resource->getTableName('ordo_message_log_event'), ['event_type', 'url'])
                    ->where('message_log_id = ?', $logId)
                    ->order('entity_id')
            ))
        );
    }

    private function buildEmail(int $storeId, bool $isTracked): string
    {
        $this->setTracking($isTracked ? '1' : '0');
        self::$objectManager->get(PendingMessageIdHolder::class)->set($this->messageId, $storeId);
        $builder = self::$objectManager->create(TransportBuilder::class);
        $message = $builder->setTemplateIdentifier('ordo_campaign_generic')
            ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
            ->setTemplateVars([
                'customer_name' => 'Jan',
                'message' => 'Hello',
                'store' => self::$objectManager->get(StoreManagerInterface::class)->getStore($storeId),
                'unsubscribe_url' => 'https://shop.example/ordo/email/unsubscribe/token/1.email.x',
            ])
            ->setFromByScope('general', $storeId)
            ->addTo('tracking@example.com')
            ->getTransport()
            ->getMessage();
        self::assertInstanceOf(EmailMessage::class, $message);

        // Not getBodyText(): on Magento 2.4.8 it calls a method that does not exist.
        return quoted_printable_decode((string) $message->getSymfonyMessage()->getBody()?->bodyToString());
    }

    private function setTracking(?string $value): void
    {
        $writer = self::$objectManager->get(WriterInterface::class);
        if ($value === null) {
            $writer->delete(self::SETTING);
        } else {
            $writer->save(self::SETTING, $value);
        }
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }
}
