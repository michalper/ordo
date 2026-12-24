<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Campaign\Action\SendEmail;
use PHPUnit\Framework\TestCase;

/**
 * The mail server refuses the first attempt. The email that goes out on the second one is built
 * again by Magento and must be the same: with its id and its one-click unsubscribe. Nothing is sent.
 */
class RetriedEmailHeadersTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private int $customerId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode(Area::AREA_FRONTEND);
    }

    protected function setUp(): void
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('retried-email-' . bin2hex(random_bytes(6)) . '@example.com')
            ->setFirstname('Retried')
            ->setLastname('Email')
            ->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $this->customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)
            ->save($customer)->getId();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        foreach (['ordo_message_log' => 'customer_id', 'customer_entity' => 'entity_id'] as $table => $column) {
            $resource->getConnection()->delete($resource->getTableName($table), ["$column = ?" => $this->customerId]);
        }
    }

    public function testTheSecondAttemptHasTheSameHeaders(): void
    {
        $attempts = [];
        $factory = $this->createStub(TransportInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(function (array $data) use (&$attempts): TransportInterface {
            $message = $data['message'];
            self::assertInstanceOf(EmailMessage::class, $message);
            $transport = $this->createStub(TransportInterface::class);
            $transport->method('sendMessage')->willReturnCallback(function () use (&$attempts, $message): void {
                $headers = $message->getSymfonyMessage()->getHeaders();
                $attempts[] = [
                    $headers->get('Message-ID')?->getBodyAsString(),
                    $headers->get('List-Unsubscribe')?->getBodyAsString(),
                    $headers->get('List-Unsubscribe-Post')?->getBodyAsString(),
                ];
                if (count($attempts) === 1) {
                    throw new \RuntimeException('The mail server is busy.');
                }
            });

            return $transport;
        });
        $builder = self::$objectManager->create(TransportBuilder::class, ['mailTransportFactory' => $factory]);
        $action = self::$objectManager->create(SendEmail::class, ['transportBuilder' => $builder]);

        $context = ['customer_id' => $this->customerId];
        $action->execute($context, ['template' => 'ordo_campaign_generic', 'topic' => 'account_updates']);

        self::assertCount(2, $attempts);
        self::assertNotNull($attempts[0][0]);
        self::assertStringContainsString('/ordo/email/unsubscribe/', (string) $attempts[0][1]);
        self::assertSame($attempts[0], $attempts[1]);

        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        self::assertSame(
            [$attempts[1][0]],
            $connection->fetchCol(
                $connection->select()
                    ->from($resource->getTableName('ordo_message_log'), 'provider_message_id')
                    ->where('customer_id = ?', $this->customerId)
            )
        );
    }
}
