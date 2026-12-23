<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\OfferRepositoryInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Offer;
use Ordo\Automation\Model\OfferManagement;
use Ordo\Automation\Model\ResourceModel\Offer as OfferResource;
use Ordo\Automation\Model\UserContextCustomerIdResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OfferManagementTest extends TestCase
{
    private OfferRepositoryInterface $offerRepository;
    private Config $config;
    private UserContextInterface $userContext;
    private OfferResource $offerResource;
    private OfferManagement $management;

    protected function setUp(): void
    {
        $this->offerRepository = $this->createMock(OfferRepositoryInterface::class);
        $this->config = $this->createStub(Config::class);
        $this->userContext = $this->createStub(UserContextInterface::class);
        $this->offerResource = $this->createMock(OfferResource::class);

        $this->management = new OfferManagement(
            $this->offerRepository,
            $this->config,
            $this->userContext,
            new UserContextCustomerIdResolver(),
            $this->offerResource
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendThrowsWhenOfferBelongsToDifferentCustomer(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $this->offerRepository->method('getById')->willReturnMap([[10, $offer]]);

        $this->userContext->method('getUserId')->willReturn(9);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        $this->expectException(NoSuchEntityException::class);
        $this->management->selfExtend(10);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendThrowsWhenUserContextHasNoCustomerId(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $this->offerRepository->method('getById')->willReturn($offer);

        $this->userContext->method('getUserId')->willReturn(null);

        $this->expectException(NoSuchEntityException::class);
        $this->management->selfExtend(10);
    }

    /**
     * Found during a full-repo /code-review: UserContextInterface::getUserId() returns 0, not
     * null, for a GraphQL guest (Model\GraphQl\Resolver\ExtendOffer calls selfExtend() with no
     * guard of its own) - a bare `=== null` check alone would let a guest through to the
     * owner-match comparison, which only fails closed if no offer actually has customer_id = 0.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendThrowsForGuestCustomerIdZero(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $this->offerRepository->method('getById')->willReturn($offer);

        $this->userContext->method('getUserId')->willReturn(0);

        $this->expectException(NoSuchEntityException::class);
        $this->management->selfExtend(10);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendThrowsWhenAlreadyAtMaxExtensions(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getStatus')->willReturn('sent');
        $offer->method('canSelfExtend')->willReturnMap([[1, false]]);
        $this->offerRepository->method('getById')->willReturn($offer);

        $this->userContext->method('getUserId')->willReturn(5);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->config->method('getOfferMaxSelfExtensions')->willReturn(1);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer has already been extended the maximum of 1 time(s).');
        $this->management->selfExtend(10);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendPushesExpiryAndIncrementsCount(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getStatus')->willReturn('sent');
        $offer->method('canSelfExtend')->willReturnMap([[2, true]]);
        $offer->method('getExpiresAt')->willReturn('2026-01-01 00:00:00');
        $offer->method('getExtensionCount')->willReturn(0);
        $this->offerRepository->method('getById')->willReturnMap([[10, $offer]]);
        $this->offerRepository->expects(self::never())->method('save');
        $this->offerResource->expects(self::once())->method('claimSelfExtension')
            ->with($offer, '2026-01-08 00:00:00', 0)
            ->willReturn(true);

        $this->userContext->method('getUserId')->willReturn(5);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->config->method('getOfferMaxSelfExtensions')->willReturn(2);
        $this->config->method('getOfferSelfExtensionDays')->willReturn(7);

        self::assertSame($offer, $this->management->selfExtend(10));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendRetriesAndThrowsWhenItLosesTheRaceAndTheOfferIsNowAtMax(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getStatus')->willReturn('sent');
        $offer->method('canSelfExtend')->willReturnMap([[2, true]]);
        $offer->method('getExpiresAt')->willReturn('2026-01-01 00:00:00');
        $offer->method('getExtensionCount')->willReturn(0);

        $reloaded = $this->createStub(Offer::class);
        $reloaded->method('getStatus')->willReturn('sent');
        $reloaded->method('canSelfExtend')->willReturn(false);

        $this->offerRepository->expects(self::exactly(2))->method('getById')->with(10)
            ->willReturnOnConsecutiveCalls($offer, $reloaded);
        $this->offerResource->method('claimSelfExtension')->willReturn(false);

        $this->userContext->method('getUserId')->willReturn(5);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->config->method('getOfferMaxSelfExtensions')->willReturn(2);
        $this->config->method('getOfferSelfExtensionDays')->willReturn(7);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer has already been extended the maximum of 2 time(s).');
        $this->management->selfExtend(10);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelfExtendRetriesAndThrowsWhenItLosesTheRaceButTheOfferIsStillUnderMax(): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getStatus')->willReturn('sent');
        $offer->method('canSelfExtend')->willReturnMap([[2, true]]);
        $offer->method('getExpiresAt')->willReturn('2026-01-01 00:00:00');
        $offer->method('getExtensionCount')->willReturn(0);

        $reloaded = $this->createStub(Offer::class);
        $reloaded->method('getStatus')->willReturn('sent');
        $reloaded->method('canSelfExtend')->willReturn(true);

        $this->offerRepository->expects(self::exactly(2))->method('getById')->with(10)
            ->willReturnOnConsecutiveCalls($offer, $reloaded);
        $this->offerResource->method('claimSelfExtension')->willReturn(false);

        $this->userContext->method('getUserId')->willReturn(5);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->config->method('getOfferMaxSelfExtensions')->willReturn(2);
        $this->config->method('getOfferSelfExtensionDays')->willReturn(7);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer was extended by another request just now. Please try again.');
        $this->management->selfExtend(10);
    }

    /**
     * The button is hidden for these, but the address behind it, the REST route and the GraphQL
     * mutation all end up here.
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('closedStatuses')]
    public function testSelfExtendRefusesAnOfferThatIsNotOpen(string $status): void
    {
        $offer = $this->createMock(Offer::class);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getStatus')->willReturn($status);
        $offer->method('canSelfExtend')->willReturn(true);
        $this->offerRepository->method('getById')->willReturn($offer);
        $this->offerResource->expects(self::never())->method('claimSelfExtension');

        $this->userContext->method('getUserId')->willReturn(5);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer can no longer be extended.');
        $this->management->selfExtend(10);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function closedStatuses(): array
    {
        return ['draft' => ['draft'], 'accepted' => ['accepted'], 'rejected' => ['rejected'], 'expired' => ['expired']];
    }
}
