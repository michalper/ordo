<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

/**
 * For crons with many collaborators of which a test needs only a few.
 */
trait BuildsWithStubsTrait
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, object> $arguments by constructor parameter name; the rest are stubs
     * @return T
     */
    private function buildWithStubs(string $class, array $arguments): object
    {
        $constructor = new \ReflectionMethod($class, '__construct');
        foreach ($constructor->getParameters() as $parameter) {
            /** @var \ReflectionNamedType $type every collaborator has a plain class type */
            $type = $parameter->getType();
            /** @var class-string $typeName */
            $typeName = $type->getName();
            $arguments[$parameter->getName()] ??= $this->createStub($typeName);
        }

        return new $class(...$arguments);
    }
}
