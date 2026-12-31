<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Server\Transports\Core;

use Closure;
use Dtyq\PhpMcp\Server\FastMcp\Prompts\RegisteredPrompt;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResource;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResourceTemplate;
use Dtyq\PhpMcp\Server\FastMcp\Tools\RegisteredTool;
use Dtyq\PhpMcp\Types\Prompts\Prompt;
use Dtyq\PhpMcp\Types\Resources\Resource;
use Dtyq\PhpMcp\Types\Resources\ResourceTemplate;
use Dtyq\PhpMcp\Types\Tools\Tool;
use Opis\Closure\SerializableClosure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use Serializable;
use SplObjectStorage;

/**
 * Takes the shareable definitions out of custom subclasses of registered items.
 *
 * The state a subclass adds may belong to one user or be large, and cannot be told apart from shareable
 * data. So only the definition objects are taken out. Everything else, including closures and bound
 * parameters, stays in the shell, which is stored in the session. Registered items held by the subclass
 * (decorators) are handled the same way.
 */
class CustomItemSplitter
{
    private const DEFINITION_CLASSES = [Tool::class, Prompt::class, Resource::class, ResourceTemplate::class];

    /**
     * Create a copy of the item without its definitions. The item itself is not changed.
     *
     * Each definition is listed with the properties that lead to it, as [declaring class, property name].
     *
     * @return array{shell: object, definitions: array<int, array{path: array<int, array{0: string, 1: string}>, value: object}>}
     */
    public function split(object $item): array
    {
        $definitions = [];
        $shell = $this->copyWithoutDefinitions($item, [], $definitions, new SplObjectStorage());

        return ['shell' => $shell, 'definitions' => $definitions];
    }

    /**
     * Put a definition back into the shell.
     *
     * @param array<int, array{0: string, 1: string}> $path
     */
    public function restoreDefinition(object $shell, array $path, object $definition): void
    {
        $last = array_pop($path);
        foreach ($path as [$class, $name]) {
            $shell = $this->property($class, $name)->getValue($shell);
        }
        $this->property($last[0], $last[1])->setValue($shell, $definition);
    }

    /**
     * @param array<int, array{0: string, 1: string}> $path
     * @param array<int, array{path: array<int, array{0: string, 1: string}>, value: object}> $definitions
     * @param SplObjectStorage<object, object> $copies Copies by original, so items that refer to each other are supported
     */
    private function copyWithoutDefinitions(object $item, array $path, array &$definitions, SplObjectStorage $copies): object
    {
        if (isset($copies[$item])) {
            return $copies[$item];
        }

        $properties = $this->getCopyableProperties($item);
        if ($properties === null) {
            return $item;
        }

        // Not cloned: readonly properties of a clone cannot be cleared, and __clone() may have side effects.
        $copy = (new ReflectionClass($item))->newInstanceWithoutConstructor();
        $copies[$item] = $copy;

        foreach ($properties as $property) {
            $propertyPath = array_merge($path, [[$property->getDeclaringClass()->getName(), $property->getName()]]);
            if (! $property->isInitialized($item)) {
                continue;
            }
            $value = $property->getValue($item);
            if (is_object($value) && in_array(get_class($value), self::DEFINITION_CLASSES, true)) {
                $definitions[] = ['path' => $propertyPath, 'value' => $value];
                continue;
            }
            if ($this->isRegisteredItem($value)) {
                $value = $this->copyWithoutDefinitions($value, $propertyPath, $definitions, $copies);
            }
            $property->setValue($copy, $value);
        }

        return $copy;
    }

    /**
     * Get all instance properties, including private properties of parent classes.
     *
     * @return null|array<int, ReflectionProperty> Null if the object must be kept as it is
     */
    private function getCopyableProperties(object $item): ?array
    {
        // Custom serialization may need the definitions that would be missing in the copy.
        if ($item instanceof Serializable
            || method_exists($item, '__serialize') || method_exists($item, '__unserialize')
            || method_exists($item, '__sleep') || method_exists($item, '__wakeup')
        ) {
            return null;
        }

        $properties = [];
        for ($class = new ReflectionClass($item); $class !== false; $class = $class->getParentClass()) {
            // The generated name of an anonymous class does not exist in other processes.
            if ($class->isAnonymous()) {
                return null;
            }
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                // Property hooks (PHP 8.4) may run custom code on access.
                if (method_exists($property, 'hasHooks') && $property->hasHooks()) {
                    return null;
                }
                // An overridden property is the same storage as the one of the parent class.
                $key = $property->isPrivate() ? $class->getName() . '::' . $property->getName() : $property->getName();
                $properties[$key] = $properties[$key] ?? $this->property($class->getName(), $property->getName());
                // The closure would keep using the original item instead of the copy.
                if ($properties[$key]->isInitialized($item) && $this->isBoundToRegisteredItem($properties[$key]->getValue($item))) {
                    return null;
                }
            }
        }

        // Undeclared properties are not copied.
        return count((array) $item) > count($this->filterInitialized($properties, $item)) ? null : array_values($properties);
    }

    /**
     * @param array<string, ReflectionProperty> $properties
     * @return array<string, ReflectionProperty>
     */
    private function filterInitialized(array $properties, object $item): array
    {
        return array_filter($properties, static function (ReflectionProperty $property) use ($item) {
            return $property->isInitialized($item);
        });
    }

    private function property(string $class, string $name): ReflectionProperty
    {
        $property = new ReflectionProperty($class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property;
    }

    /**
     * @param mixed $value
     */
    private function isRegisteredItem($value): bool
    {
        return $value instanceof RegisteredTool
            || $value instanceof RegisteredPrompt
            || $value instanceof RegisteredResource
            || $value instanceof RegisteredResourceTemplate;
    }

    /**
     * @param mixed $value
     */
    private function isBoundToRegisteredItem($value): bool
    {
        // Only opis/closure 3.x can unwrap it.
        $unwrap = [$value, 'getClosure'];
        if ($value instanceof SerializableClosure && is_callable($unwrap)) {
            $value = call_user_func($unwrap);
        }

        return $value instanceof Closure && $this->isRegisteredItem((new ReflectionFunction($value))->getClosureThis());
    }
}
