<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\AttributeInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentChannelPreference;
use Ordo\Automation\Model\ConsentChannelPreferenceFactory;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentPreferences;
use Ordo\Automation\Model\ConsentPreferencesFactory;
use Ordo\Automation\Model\ConsentPreferencesManagement;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\UserContextCustomerIdResolver;
use Ordo\Automation\Setup\Patch\Data\AddCustomerMaxMessagesPerWindowAttribute;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class ConsentPreferencesManagementTest extends TestCase
{
    private ConsentManager $consentManager;
    private UserContextInterface $userContext;
    private ConsentPreferencesFactory $consentPreferencesFactory;
    private ConsentChannelPreferenceFactory $consentChannelPreferenceFactory;
    private CustomerRepositoryInterface $customerRepository;

    protected function setUp(): void
    {
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->userContext = $this->createStub(UserContextInterface::class);

        $this->consentPreferencesFactory = $this->createStub(ConsentPreferencesFactory::class);
        $this->consentPreferencesFactory->method('create')->willReturnCallback(
            fn () => new ConsentPreferences()
        );

        $this->consentChannelPreferenceFactory = $this->createStub(ConsentChannelPreferenceFactory::class);
        $this->consentChannelPreferenceFactory->method('create')->willReturnCallback(
            fn () => new ConsentChannelPreference()
        );

        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $noAttributeCustomer = $this->createStub(CustomerInterface::class);
        $noAttributeCustomer->method('getCustomAttribute')->willReturn(null);
        $this->customerRepository->method('getById')->willReturn($noAttributeCustomer);
    }

    private function makeManagement(): ConsentPreferencesManagement
    {
        return new ConsentPreferencesManagement(
            $this->consentManager,
            $this->userContext,
            $this->consentPreferencesFactory,
            $this->consentChannelPreferenceFactory,
            new UserContextCustomerIdResolver(),
            $this->customerRepository
        );
    }

    public function testGetMyPreferencesBuildsOneChannelPreferencePerDeliveryChannelPlusAds(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->method('getConsentStates')->with(42)->willReturn([
            'email' => false,
            'ads' => false,
        ]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $preferences = $this->makeManagement()->getMyPreferences();

        self::assertFalse($preferences->getEmail()->getConsented());
        self::assertFalse($preferences->getEmail()->getPromotional());
        self::assertTrue($preferences->getEmail()->getAccountUpdates());
        self::assertTrue($preferences->getSms()->getConsented());
        self::assertFalse($preferences->getAds());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyPreferencesThrowsNoSuchEntityExceptionForAGuest(): void
    {
        $this->userContext->method('getUserId')->willReturn(null);

        $this->expectException(NoSuchEntityException::class);

        $this->makeManagement()->getMyPreferences();
    }

    public function testSetMyChannelConsentDelegatesToConsentManagerAndReturnsFreshPreferences(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->expects(self::once())->method('setConsent')
            ->with(42, ConsentChannel::Sms, false, 'storefront');
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $preferences = $this->makeManagement()->setMyChannelConsent('sms', false);

        self::assertTrue($preferences->getSms()->getConsented());
    }

    public function testSetMyChannelConsentThrowsLocalizedExceptionForAnInvalidChannel(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->expects(self::never())->method('setConsent');

        $this->expectException(LocalizedException::class);

        $this->makeManagement()->setMyChannelConsent('bogus', true);
    }

    public function testSetMyTopicConsentDelegatesToConsentManagerAndReturnsFreshPreferences(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->expects(self::once())->method('setTopicConsent')
            ->with(42, ConsentChannel::WhatsApp, ConsentTopic::Promotional, true, 'storefront');
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $this->makeManagement()->setMyTopicConsent('whatsapp', 'promotional', true);
    }

    public function testSetMyTopicConsentThrowsLocalizedExceptionForAnInvalidChannelOrTopic(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->expects(self::never())->method('setTopicConsent');

        $this->expectException(LocalizedException::class);

        $this->makeManagement()->setMyTopicConsent('email', 'bogus', true);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSetMyChannelConsentThrowsNoSuchEntityExceptionForAGuest(): void
    {
        $this->userContext->method('getUserId')->willReturn(null);

        $this->expectException(NoSuchEntityException::class);

        $this->makeManagement()->setMyChannelConsent('email', true);
    }

    /**
     * Regression for a full-repo /simplify finding: this now goes through
     * UserContextCustomerIdResolver (same as CreditLimitManagement/LoyaltyPointsManagement/
     * LoyaltyWalletPassManagement) instead of its own hand-rolled "=== null" check, so a guest's
     * id-0 GraphQL context (UserContextInterface::getUserId() returns 0, not null, for a guest)
     * is rejected here directly too - no longer solely reliant on every GraphQL resolver calling
     * in to have already pre-filtered it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyPreferencesThrowsNoSuchEntityExceptionForGuestCustomerIdZero(): void
    {
        $this->userContext->method('getUserId')->willReturn(0);

        $this->expectException(NoSuchEntityException::class);

        $this->makeManagement()->getMyPreferences();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyPreferencesReadsTheCustomersOwnMaxMessagesPerWindowAttribute(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn('3');
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturn($attribute);
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);

        self::assertSame(3, $this->makeManagement()->getMyPreferences()->getMaxMessagesPerWindow());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSetMyMaxMessagesPerWindowSavesTheAttributeAndReturnsFreshPreferences(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $customer = $this->createMock(CustomerInterface::class);
        $customer->expects(self::once())->method('setCustomAttribute')
            ->with(AddCustomerMaxMessagesPerWindowAttribute::ATTRIBUTE_CODE, 3);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);
        $this->customerRepository->expects(self::once())->method('save')->with($customer);

        $this->makeManagement()->setMyMaxMessagesPerWindow(3);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSetMyMaxMessagesPerWindowClearsTheAttributeWhenGivenNull(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $customer = $this->createMock(CustomerInterface::class);
        $customer->expects(self::once())->method('setCustomAttribute')
            ->with(AddCustomerMaxMessagesPerWindowAttribute::ATTRIBUTE_CODE, null);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->makeManagement()->setMyMaxMessagesPerWindow(null);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSetMyMaxMessagesPerWindowTreatsAZeroOrNegativeValueAsClearing(): void
    {
        $this->userContext->method('getUserId')->willReturn(42);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->consentManager->method('getConsentStates')->willReturn([]);
        $this->consentManager->method('getTopicConsentStates')->willReturn([]);

        $customer = $this->createMock(CustomerInterface::class);
        $customer->expects(self::once())->method('setCustomAttribute')
            ->with(AddCustomerMaxMessagesPerWindowAttribute::ATTRIBUTE_CODE, null);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->makeManagement()->setMyMaxMessagesPerWindow(0);
    }
}
