<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Observer\ResumeEmailAfterAddressChange;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class ResumeEmailAfterAddressChangeTest extends TestCase
{
    private ConsentManager&MockObject $consentManager;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function customer(string $email): CustomerInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn('42');
        $customer->method('getEmail')->willReturn($email);

        return $customer;
    }

    private function saved(?CustomerInterface $customer, ?CustomerInterface $before): void
    {
        $event = new Event(['customer_data_object' => $customer, 'orig_customer_data_object' => $before]);

        (new ResumeEmailAfterAddressChange($this->consentManager, $this->logger))
            ->execute(new EventObserver(['event' => $event]));
    }

    public function testResumesEmailsWhenTheAddressChanges(): void
    {
        $this->consentManager->expects(self::once())->method('resumeBouncedEmail')->with(self::identicalTo(42));

        $this->saved($this->customer('new@example.com'), $this->customer('old@example.com'));
    }

    public function testDoesNothingWhenTheAddressStaysTheSame(): void
    {
        $this->consentManager->expects(self::never())->method('resumeBouncedEmail');

        $this->saved($this->customer('jan@example.com'), $this->customer('Jan@example.com'));
    }

    public function testDoesNothingForANewCustomerOrAnIncompleteEvent(): void
    {
        $this->consentManager->expects(self::never())->method('resumeBouncedEmail');

        $this->saved($this->customer('new@example.com'), null);
        $this->saved(null, $this->customer('old@example.com'));
    }

    public function testAnErrorIsLoggedAndDoesNotBreakTheSave(): void
    {
        $this->consentManager->method('resumeBouncedEmail')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: could not resume emails of customer #42 after an address change: db gone'
        );

        $this->saved($this->customer('new@example.com'), $this->customer('old@example.com'));
    }
}
