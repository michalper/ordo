<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Model\ResourceModel\Db\VersionControl\Snapshot;
use Magento\Newsletter\Model\CustomerSubscriberCache;
use Ordo\Automation\Model\Queue\LoadedCustomerReleaser;
use PHPUnit\Framework\TestCase;

class LoadedCustomerReleaserTest extends TestCase
{
    public function testReleasesTheModelTheSubscriptionAndTheSnapshot(): void
    {
        $registry = $this->createMock(CustomerRegistry::class);
        $registry->expects(self::once())->method('remove')->with(7);
        $subscriberCache = $this->createMock(CustomerSubscriberCache::class);
        $subscriberCache->expects(self::once())->method('setCustomerSubscriber')->with(7, null);
        $snapshot = $this->createMock(Snapshot::class);
        $snapshot->expects(self::once())->method('clear')->with();

        (new LoadedCustomerReleaser($registry, $subscriberCache, $snapshot))->release(7);
    }
}
