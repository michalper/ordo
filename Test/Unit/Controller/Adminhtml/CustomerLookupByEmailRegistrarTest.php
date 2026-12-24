<?php

declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerSearchResultsInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Ordo\Automation\Controller\Adminhtml\CustomerLookupByEmailRegistrar;
use PHPUnit\Framework\TestCase;

class CustomerLookupByEmailRegistrarTest extends TestCase
{
    private Registry $registry;

    protected function setUp(): void
    {
        $this->registry = new Registry();
    }

    public function testAnUnknownEmailRegistersNothing(): void
    {
        self::assertFalse($this->makeRegistrar([])->resolveAndRegister('jan@example.com', 'ordo_gdpr'));
        self::assertNull($this->registry->registry('ordo_gdpr_customer_email'));
    }

    public function testTheOnlyAccountIsUsedWhateverItsWebsite(): void
    {
        $registrar = $this->makeRegistrar([42 => 2]);

        self::assertTrue($registrar->resolveAndRegister('jan@example.com', 'ordo_gdpr'));
        self::assertSame(42, $this->registry->registry('ordo_gdpr_customer_id'));
        self::assertSame('Jan@example.com', $this->registry->registry('ordo_gdpr_customer_email'));
        self::assertNull($this->registry->registry('ordo_gdpr_accounts'));
    }

    public function testSeveralAccountsAreLeftToTheAdmin(): void
    {
        $registrar = $this->makeRegistrar([42 => 2, 7 => 1]);

        // 99 is not an account with this email.
        self::assertTrue($registrar->resolveAndRegister('jan@example.com', 'ordo_gdpr', 99));
        self::assertNull($this->registry->registry('ordo_gdpr_customer_id'));
        self::assertSame('jan@example.com', $this->registry->registry('ordo_gdpr_customer_email'));
        self::assertSame(
            [42 => 'Website 2', 7 => 'Website 1'],
            $this->registry->registry('ordo_gdpr_accounts')
        );
    }

    public function testThePickedAccountIsUsed(): void
    {
        $registrar = $this->makeRegistrar([42 => 2, 7 => 1]);

        self::assertTrue($registrar->resolveAndRegister('jan@example.com', 'ordo_gdpr', 7));
        self::assertSame(7, $this->registry->registry('ordo_gdpr_customer_id'));
        self::assertNull($this->registry->registry('ordo_gdpr_accounts'));
    }

    /**
     * @param array<int, int> $websiteIds customer id => website id
     */
    private function makeRegistrar(array $websiteIds): CustomerLookupByEmailRegistrar
    {
        $customers = [];
        foreach ($websiteIds as $customerId => $websiteId) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getId')->willReturn((string) $customerId);
            $customer->method('getEmail')->willReturn('Jan@example.com');
            $customer->method('getWebsiteId')->willReturn((string) $websiteId);
            $customers[] = $customer;
        }

        $criteria = $this->createStub(SearchCriteria::class);
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->expects(self::once())->method('addFilter')->with('email', 'jan@example.com')->willReturnSelf();
        $builder->method('create')->willReturn($criteria);
        $builderFactory = $this->createStub(SearchCriteriaBuilderFactory::class);
        $builderFactory->method('create')->willReturn($builder);

        $results = $this->createStub(CustomerSearchResultsInterface::class);
        $results->method('getItems')->willReturn($customers);
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $repository->expects(self::once())->method('getList')->with($criteria)->willReturn($results);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsite')->willReturnCallback(function (int $websiteId): Website {
            $website = $this->createStub(Website::class);
            $website->method('getName')->willReturn('Website ' . $websiteId);

            return $website;
        });

        return new CustomerLookupByEmailRegistrar($repository, $builderFactory, $storeManager, $this->registry);
    }
}
