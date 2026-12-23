<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Config\Source;

use Ordo\Automation\Model\Config\Source\CookieConsentMode;
use PHPUnit\Framework\TestCase;

class CookieConsentModeTest extends TestCase
{
    public function testOffersNoMagentoAndAnotherTool(): void
    {
        self::assertSame(
            ['0' => 'No', 'magento' => 'Yes, in Magento\'s cookie notice', 'other' => 'Yes, in another cookie tool'],
            array_map('strval', array_column((new CookieConsentMode())->toOptionArray(), 'label', 'value'))
        );
    }
}
