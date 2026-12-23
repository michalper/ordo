<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Block\Adminhtml\Segment\ConditionBuilder;
use Ordo\Automation\Model\Segment\ConditionFormConfig;
use PHPUnit\Framework\TestCase;

class ConditionBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($this->createStub(\stdClass::class));
        ObjectManager::setInstance($objectManager);
    }

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testANameCannotEndTheScriptElementAndABrokenCharacterCannotBreakThePage(): void
    {
        $config = $this->createStub(ConditionFormConfig::class);
        $config->method('get')->willReturn(['types' => [['label' => "</script> & \xB1"]]]);

        $json = (new ConditionBuilder($this->createStub(Context::class), $config))->getConfigJson();

        self::assertSame('{"types":[{"label":"\u003C\/script\u003E \u0026 \ufffd"}]}', $json);
    }
}
