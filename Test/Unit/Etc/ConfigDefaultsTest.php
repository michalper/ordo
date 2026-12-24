<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * An empty field on the settings page looks like "not set", while the module uses a number for it.
 * Every such number has to be in etc/config.xml, so the page shows the value that is really used.
 */
class ConfigDefaultsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function numberGetters(): array
    {
        $getters = [];
        foreach ((new ReflectionClass(Config::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            $isNumber = $type instanceof ReflectionNamedType && in_array($type->getName(), ['int', 'float'], true);
            if ($isNumber && $method->getNumberOfRequiredParameters() === 0) {
                $getters[$method->getName()] = [$method->getName()];
            }
        }

        return $getters;
    }

    #[DataProvider('numberGetters')]
    public function testTheSettingsPageShowsTheNumberThatIsUsed(string $getter): void
    {
        $paths = [];
        $used = $this->read($getter, static function (string $path) use (&$paths): null {
            $paths[] = $path;

            return null;
        });

        $shown = $this->read($getter, fn (string $path): ?string => $this->node('config.xml', 'default/' . $path));
        self::assertSame($used, $shown);

        foreach ($paths as $path) {
            [$section, $group, $field] = explode('/', $path);
            $type = $this->node(
                'adminhtml/system.xml',
                "system/section[@id='$section']/group[@id='$group']/field[@id='$field']/@type"
            );
            if ($type === 'text') {
                self::assertNotNull($this->node('config.xml', 'default/' . $path), "$path has no default to show.");
            }
        }
    }

    /**
     * @param callable(string): ?string $value
     */
    private function read(string $getter, callable $value): mixed
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback($value);

        return (new Config($scopeConfig, $this->createStub(EncryptorInterface::class)))->$getter();
    }

    private function node(string $file, string $path): ?string
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/' . $file);
        self::assertNotFalse($xml);
        $nodes = $xml->xpath('/config/' . $path);

        return $nodes === [] || $nodes === null || $nodes === false ? null : (string) $nodes[0];
    }
}
