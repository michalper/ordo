<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Newsletter\Model\CustomerSubscriberCache;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Queue\LoadedCustomerReleaser;
use PHPUnit\Framework\TestCase;

/**
 * Real Magento keeps three things per loaded customer. This proves the releaser is wired (di.xml)
 * to the very instances core uses, which a mock cannot show.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/LoadedCustomerReleaserTest.php
 */
class LoadedCustomerReleaserTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $customerId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->customerId !== null) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
            $this->customerId = null;
        }
    }

    public function testReleasesEverythingCoreKeepsForALoadedCustomer(): void
    {
        $repository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $registry = self::$objectManager->get(CustomerRegistry::class);
        $subscriberCache = self::$objectManager->get(CustomerSubscriberCache::class);
        // The di.xml virtual type Magento_Customer gives its customer resource model.
        $snapshot = self::$objectManager->get('EavVersionControlSnapshot');

        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-release-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Release');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $this->customerId = (int) $repository->save($customer)->getId();

        $registry->remove($this->customerId);
        $repository->getById($this->customerId);
        $model = $registry->retrieve($this->customerId);
        self::assertFalse($snapshot->isModified($model), 'sanity check: core must hold a snapshot');
        self::assertNotNull($subscriberCache->getCustomerSubscriber($this->customerId));

        self::$objectManager->get(LoadedCustomerReleaser::class)->release($this->customerId);

        self::assertTrue($snapshot->isModified($model), 'the snapshot must be gone');
        self::assertNull($subscriberCache->getCustomerSubscriber($this->customerId));
        self::assertNotSame($model, $registry->retrieve($this->customerId), 'the model must be loaded anew');
    }
}
