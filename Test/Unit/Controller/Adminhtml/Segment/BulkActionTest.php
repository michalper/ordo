<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\Segment\BulkAction;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use Ordo\Automation\Test\Unit\Model\Segment\MakesBulkActionMenuTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class BulkActionTest extends AbstractAdminActionTestCase
{
    use MakesBulkActionMenuTrait;

    private bool $mayManageCustomers = true;
    private SegmentFactory $segmentFactory;
    private SegmentResource $segmentResource;
    private SegmentBulkActionPublisher $segmentBulkActionPublisher;
    private Segment $segment;

    protected function setUp(): void
    {
        $this->segmentResource = $this->createMock(SegmentResource::class);
        $this->segmentBulkActionPublisher = $this->createMock(SegmentBulkActionPublisher::class);

        $this->segment = $this->createMock(Segment::class);
        $this->segmentFactory = $this->createMock(SegmentFactory::class);
        $this->segmentFactory->method('create')->willReturn($this->segment);
    }

    private function makeController(): BulkAction
    {
        return new BulkAction(
            $this->makeContext(),
            $this->segmentFactory,
            $this->segmentResource,
            $this->segmentBulkActionPublisher,
            $this->makeBulkActionMenu($this->mayManageCustomers)
        );
    }

    private function makeRedirect(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);
        return $redirect;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteFailsWhenSegmentIdInvalid(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 0],
            ['action_type', null, 'add_tag'],
        ]);

        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteFailsWhenSegmentDoesNotExist(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'add_tag'],
        ]);
        $this->segment->method('getEntityId')->willReturn(null);

        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        self::assertNotNull($controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteFailsWhenActionTypeInvalid(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'delete_everything'],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);

        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteFailsWhenTagMissingForAddTag(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'add_tag'],
            ['tag', null, ''],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);

        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        $controller->execute();
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function invalidPointsProvider(): array
    {
        return [
            'not a number' => ['add_points', 'not-a-number'],
            'missing' => ['add_points', null],
            'a fraction' => ['add_points', '1.5'],
            'nothing to add' => ['add_points', '0'],
            'loyalty points cannot be taken away' => ['add_loyalty_points', '-5'],
            'no loyalty points' => ['add_loyalty_points', '0'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('invalidPointsProvider')]
    public function testRefusesPointsThatChangeNothingOrMakeNoSense(string $action, mixed $points): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, $action],
            ['points', null, $points],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);

        $this->messageManager->expects(self::once())->method('addErrorMessage')
            ->with('Please enter a valid number of points.');
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        $controller->execute();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    public static function actionProvider(): array
    {
        return [
            'remove a tag' => ['remove_tag', 'tag', 'vip', ['tags' => ['vip']]],
            'take score points away' => ['add_points', 'points', '-7', ['points' => -7]],
            'one loyalty point' => ['add_loyalty_points', 'points', '1', ['points' => 1]],
            'customer group' => ['change_customer_group', 'group_id', '2', ['group_id' => 2]],
            'sales rep' => ['assign_lead_routing_rule', 'tag', 'ignored', []],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('actionProvider')]
    public function testQueuesTheActionWithItsValue(string $action, string $field, string $value, array $params): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, $action],
            [$field, null, $value],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);
        $this->segmentBulkActionPublisher->expects(self::once())->method('publishForSegment')->with(5, $action, $params);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('refusedGroupProvider')]
    public function testRefusesAGroupThatCannotBeUsed(bool $mayManageCustomers, mixed $groupId, string $error): void
    {
        $this->mayManageCustomers = $mayManageCustomers;
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'change_customer_group'],
            ['group_id', null, $groupId],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);

        $this->messageManager->expects(self::once())->method('addErrorMessage')->with($error);
        $this->segmentBulkActionPublisher->expects(self::never())->method('publishForSegment');

        $controller->execute();
    }

    /**
     * @return array<string, array{bool, mixed, string}>
     */
    public static function refusedGroupProvider(): array
    {
        return [
            'nothing chosen' => [true, '', 'Please choose a customer group.'],
            'a deleted group' => [true, '9', 'Please choose a customer group.'],
            'the group for guests' => [true, '0', 'Please choose a customer group.'],
            'no right to manage customers' => [false, '2', 'Invalid bulk action type.'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteQueuesTheSegmentWithoutResolvingItAndQuotesTheLastCount(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'add_points'],
            ['points', null, '10'],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);
        $this->segment->method('getData')->willReturnMap([['estimated_audience_size', null, '1234']]);

        $this->segmentBulkActionPublisher->expects(self::once())
            ->method('publishForSegment')
            ->with(5, 'add_points', ['points' => 10]);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'Queued "Add score points" for everyone in this segment (1234 customer(s) at the last count).'
                . ' It runs in the background.'
        ));

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteQueuesATagForASegmentThatWasNeverCounted(): void
    {
        $controller = $this->makeController();
        $this->makeRedirect();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, 5],
            ['action_type', null, 'add_tag'],
            ['tag', null, ' vip '],
        ]);
        $this->segment->method('getEntityId')->willReturn(5);
        $this->segment->method('getData')->willReturnMap([['estimated_audience_size', null, null]]);

        $this->segmentBulkActionPublisher->expects(self::once())
            ->method('publishForSegment')
            ->with(5, 'add_tag', ['tags' => ['vip']]);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'Queued "Add a tag" for everyone in this segment. It runs in the background.'
        ));

        $controller->execute();
    }
}
