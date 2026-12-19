<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use Magento\Store\Ui\Component\Listing\Column\Store;
use PHPUnit\Framework\TestCase;

/**
 * Magento's Store listing column renders website / store / store view as HTML lines. Without the
 * html cell template the grid prints that markup as text (`<br/>&nbsp;...`), which is how the
 * Product Feed Health grid's Store column shipped.
 */
class HtmlColumnsUseHtmlCellTest extends TestCase
{
    private const array HTML_COLUMN_CLASSES = [Store::class];

    public function testColumnsThatRenderHtmlUseTheHtmlCellTemplate(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/view/adminhtml/ui_component/*_listing.xml');
        self::assertIsArray($files);

        $checked = [];
        $missing = [];
        foreach ($files as $file) {
            $xml = simplexml_load_file($file);
            self::assertNotFalse($xml, $file);

            foreach (self::HTML_COLUMN_CLASSES as $class) {
                $columns = $xml->xpath('//column[@class="' . $class . '"]');
                self::assertIsArray($columns);
                foreach ($columns as $column) {
                    $name = basename($file) . ':' . $column['name'];
                    $checked[] = $name;
                    if ((string) $column->settings->bodyTmpl !== 'ui/grid/cells/html') {
                        $missing[] = $name;
                    }
                }
            }
        }

        self::assertContains('ordo_productfeedrunlog_listing.xml:store_id', $checked);
        self::assertSame([], $missing);
    }
}
