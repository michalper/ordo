<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the admin grids and forms. Magento's mui/index/render endpoint only checks a data
 * provider's aclResource when one is set - without it, any logged-in admin user, whatever their
 * role, can pull the component's data (campaigns, B2B order approvals, message logs) even though
 * the page itself answers 403. Every Ordo ui_component must declare the same ACL resource as the
 * controller of the page that shows it.
 */
class UiComponentAclResourceTest extends TestCase
{
    private const UI_COMPONENT_DIR = __DIR__ . '/../../../view/adminhtml/ui_component';
    private const ACL_FILE = __DIR__ . '/../../../etc/acl.xml';

    /**
     * @return array<string, array{string}>
     */
    public static function ordoUiComponents(): array
    {
        $cases = [];
        foreach (glob(self::UI_COMPONENT_DIR . '/ordo_*.xml') ?: [] as $file) {
            $cases[basename($file)] = [$file];
        }

        return $cases;
    }

    public function testUiComponentsExist(): void
    {
        self::assertNotEmpty(self::ordoUiComponents());
    }

    #[DataProvider('ordoUiComponents')]
    public function testDataProviderDeclaresAnExistingAclResource(string $file): void
    {
        $xml = simplexml_load_file($file);
        self::assertNotFalse($xml, basename($file) . ' is not valid XML.');

        $resources = $xml->xpath(
            '//dataSource/argument[@name="dataProvider"]/argument[@name="data"]/item[@name="config"]'
            . '/item[@name="aclResource"]'
        ) ?: [];

        self::assertCount(1, $resources, basename($file) . ' has no aclResource on its data provider.');
        self::assertContains(
            trim((string) $resources[0]),
            $this->declaredAclResources(),
            basename($file) . ' points at an ACL resource etc/acl.xml does not declare.'
        );
    }

    /**
     * @return string[]
     */
    private function declaredAclResources(): array
    {
        $acl = simplexml_load_file(self::ACL_FILE);
        self::assertNotFalse($acl);

        return array_map(
            static fn (\SimpleXMLElement $node): string => (string) $node['id'],
            $acl->xpath('//resource[@id]') ?: []
        );
    }
}
