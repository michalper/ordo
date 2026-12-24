<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Magento builds the SOAP description and the REST schema of the whole shop in one go and reads
 * every parameter's "param" tag by its position, and class names only when written in full. One
 * missing tag or short class name here breaks SOAP for every service, Magento's own included.
 */
class WebapiInterfacesDocumentedTest extends TestCase
{
    private const string ETC = __DIR__ . '/../../../etc/';

    /**
     * @return array<string, array{class-string}>
     */
    public static function services(): array
    {
        $services = [];
        foreach (self::load('webapi.xml')->xpath('//service') ?: [] as $service) {
            /** @var class-string $class */
            $class = (string) $service['class'];
            $services[$class] = [$class];
        }

        return $services;
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('services')]
    public function testEveryParameterIsDocumentedInOrder(string $class): void
    {
        foreach ((new \ReflectionClass($class))->getMethods() as $method) {
            $doc = (string) $method->getDocComment();
            preg_match_all('/@param\s+\S+\s+\$(\w+)/', $doc, $documented);
            $expected = array_map(
                static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                $method->getParameters()
            );

            $name = $class . '::' . $method->getName();
            self::assertSame($expected, $documented[1], $name);
            self::assertMatchesRegularExpression('/@return\s+\S/', $doc, $name);
            self::assertDoesNotMatchRegularExpression('/@(param|return)\s+[A-Z]/', $doc, $name);
        }
    }

    public function testEveryValueOfTheDataObjectsIsDocumented(): void
    {
        $files = glob(self::ETC . '../Api/Data/*Interface.php') ?: [];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            /** @var class-string $class */
            $class = 'Ordo\Automation\Api\Data\\' . basename($file, '.php');
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class
                    || preg_match('/^(get|is)[A-Z]/', $method->getName()) !== 1
                ) {
                    continue;
                }

                self::assertMatchesRegularExpression(
                    '/@return\s+[^\sA-Z]/',
                    (string) $method->getDocComment(),
                    $class . '::' . $method->getName()
                );
            }
        }
    }

    public function testTheAiAgentKeyIsCheckedInEveryAreaThatServesTheApi(): void
    {
        foreach (['webapi_rest', 'webapi_soap'] as $area) {
            $plugins = self::load($area . '/di.xml')->xpath(
                '//type[@name="Ordo\Automation\Api\AiAgentQuoteManagementInterface"]'
                . '/plugin[@type="Ordo\Automation\Plugin\AiAgent\AuthenticateQuoteRequestPlugin"]'
            );

            self::assertCount(1, $plugins ?: [], $area);
        }
    }

    private static function load(string $file): \SimpleXMLElement
    {
        $xml = simplexml_load_string((string) file_get_contents(self::ETC . $file));
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);

        return $xml;
    }
}
