<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Ordo\Automation\Api\Data\FreeGiftEligibilityInterface;
use Ordo\Automation\Api\Data\FreeGiftSelectionInterface;
use Ordo\Automation\Api\FreeGiftManagementInterface;
use Ordo\Automation\Model\GuestFreeGiftManagement;
use PHPUnit\Framework\TestCase;

class GuestFreeGiftManagementTest extends TestCase
{
    public function testReadsTheCartBehindTheMaskedId(): void
    {
        $eligibility = $this->createStub(FreeGiftEligibilityInterface::class);
        $management = $this->createMock(FreeGiftManagementInterface::class);
        $management->expects(self::once())->method('getEligibility')->with(7)->willReturn($eligibility);

        self::assertSame($eligibility, $this->guestManagement($management)->getEligibility('masked'));
    }

    public function testSelectsGiftsInTheCartBehindTheMaskedId(): void
    {
        $eligibility = $this->createStub(FreeGiftEligibilityInterface::class);
        $selection = $this->createStub(FreeGiftSelectionInterface::class);
        $management = $this->createMock(FreeGiftManagementInterface::class);
        $management->expects(self::once())->method('selectGifts')->with(7, $selection)->willReturn($eligibility);

        self::assertSame($eligibility, $this->guestManagement($management)->selectGifts('masked', $selection));
    }

    private function guestManagement(FreeGiftManagementInterface $management): GuestFreeGiftManagement
    {
        $maskedIds = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $maskedIds->expects(self::once())->method('execute')->with('masked')->willReturn(7);

        return new GuestFreeGiftManagement($management, $maskedIds);
    }
}
