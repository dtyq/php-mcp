<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Server\Transports\Core;

use Closure;
use Dtyq\PhpMcp\Server\FastMcp\Prompts\PromptManager;
use Dtyq\PhpMcp\Server\FastMcp\Prompts\RegisteredPrompt;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResource;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResourceTemplate;
use Dtyq\PhpMcp\Server\FastMcp\Resources\ResourceManager;
use Dtyq\PhpMcp\Server\FastMcp\Tools\RegisteredTool;
use Dtyq\PhpMcp\Server\FastMcp\Tools\ToolManager;
use Dtyq\PhpMcp\Shared\Exceptions\ValidationError;
use Dtyq\PhpMcp\Shared\Kernel\Packer\PackerInterface;
use Dtyq\PhpMcp\Shared\Utilities\StaticMethodCall;
use Opis\Closure\SerializableClosure;

/**
 * Splits transport metadata into session data and shareable definitions, and restores it.
 *
 * Definitions (tool, prompt and resource metadata, and closures) are usually identical for every
 * session, so they are packed one by one and identified by the hash of their content. The session
 * data only lists these identifiers, in registration order, together with the static method calls.
 * Bound parameters of static method calls may belong to one user, so they always stay in the session.
 * The same applies to all state added by custom subclasses of registered items.
 *
 * Sharing requires a packer that returns the same output for the same value. Otherwise the result is
 * still correct, but every session stores its own definitions. With opis/closure 3.x this applies to
 * closures that are created again for every session.
 *
 * This class does not access any storage.
 */
class TransportMetadataCodec
{
    private PackerInterface $packer;

    private CustomItemSplitter $customItemSplitter;

    public function __construct(PackerInterface $packer)
    {
        $this->packer = $packer;
        $this->customItemSplitter = new CustomItemSplitter();
    }

    /**
     * Split transport metadata into session data and packed definitions.
     *
     * Definitions are indexed by content hash. Returns null if the metadata or a manager is a custom
     * subclass, because its additional state cannot be restored from the public accessors.
     *
     * @return null|array{session: array<string, mixed>, definitions: array<string, string>}
     */
    public function split(TransportMetadata $metadata): ?array
    {
        $toolManager = $metadata->getToolManager();
        $promptManager = $metadata->getPromptManager();
        $resourceManager = $metadata->getResourceManager();

        if (get_class($metadata) !== TransportMetadata::class
            || get_class($toolManager) !== ToolManager::class
            || get_class($promptManager) !== PromptManager::class
            || get_class($resourceManager) !== ResourceManager::class
        ) {
            return null;
        }

        $definitions = [];
        $session = [
            'name' => $metadata->getName(),
            'version' => $metadata->getVersion(),
            'instructions' => $metadata->getInstructions(),
            'tools' => [],
            'prompts' => [],
            'resources' => [],
            'templates' => [],
        ];

        foreach ($toolManager->getAll() as $tool) {
            $session['tools'][] = get_class($tool) === RegisteredTool::class
                ? $this->splitItem($tool->getTool(), $tool->getCallable(), $tool->getStaticMethod(), $definitions)
                : $this->splitCustomItem($tool, $definitions);
        }
        foreach ($promptManager->getAll() as $prompt) {
            $session['prompts'][] = get_class($prompt) === RegisteredPrompt::class
                ? $this->splitItem($prompt->getPrompt(), $prompt->getCallable(), $prompt->getStaticMethod(), $definitions)
                : $this->splitCustomItem($prompt, $definitions);
        }
        foreach ($resourceManager->getAll() as $resource) {
            $session['resources'][] = get_class($resource) === RegisteredResource::class
                ? $this->splitItem($resource->getResource(), $resource->getCallable(), $resource->getStaticMethod(), $definitions)
                : $this->splitCustomItem($resource, $definitions);
        }
        foreach ($resourceManager->getAllTemplates() as $template) {
            $session['templates'][] = get_class($template) === RegisteredResourceTemplate::class
                ? $this->splitItem($template->getTemplate(), $template->getCallable(), null, $definitions)
                : $this->splitCustomItem($template, $definitions);
        }

        return ['session' => $session, 'definitions' => $definitions];
    }

    /**
     * Get the unique definition identifiers referenced by session data.
     *
     * @param array<string, mixed> $session
     * @return array<int, string>
     */
    public function getDefinitionIds(array $session): array
    {
        $ids = [];
        foreach (['tools', 'prompts', 'resources', 'templates'] as $group) {
            foreach ($session[$group] as $item) {
                foreach (['whole', 'definition', 'callable'] as $field) {
                    if (isset($item[$field])) {
                        $ids[$item[$field]] = true;
                    }
                }
                foreach ($item['shell_definitions'] ?? [] as $definition) {
                    $ids[$definition['id']] = true;
                }
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * Restore transport metadata from session data and packed definitions.
     *
     * @param array<string, mixed> $session
     * @param array<string, string> $definitions Packed definitions indexed by content hash
     */
    public function restore(array $session, array $definitions): TransportMetadata
    {
        $toolManager = new ToolManager();
        foreach ($session['tools'] as $item) {
            $toolManager->register($this->restoreCustomItem($item, $definitions) ?? new RegisteredTool(
                $this->unpackDefinition($item['definition'], $definitions),
                $this->restoreCallable($item, $definitions),
                $this->restoreStaticMethod($item)
            ));
        }

        $promptManager = new PromptManager();
        foreach ($session['prompts'] as $item) {
            $promptManager->register($this->restoreCustomItem($item, $definitions) ?? new RegisteredPrompt(
                $this->unpackDefinition($item['definition'], $definitions),
                $this->restoreCallable($item, $definitions),
                $this->restoreStaticMethod($item)
            ));
        }

        $resourceManager = new ResourceManager();
        foreach ($session['resources'] as $item) {
            $resourceManager->register($this->restoreCustomItem($item, $definitions) ?? new RegisteredResource(
                $this->unpackDefinition($item['definition'], $definitions),
                $this->restoreCallable($item, $definitions),
                $this->restoreStaticMethod($item)
            ));
        }
        foreach ($session['templates'] as $item) {
            $resourceManager->registerTemplate($this->restoreCustomItem($item, $definitions) ?? new RegisteredResourceTemplate(
                $this->unpackDefinition($item['definition'], $definitions),
                $this->restoreCallable($item, $definitions)
            ));
        }

        return new TransportMetadata(
            $session['name'],
            $session['version'],
            $session['instructions'],
            $toolManager,
            $promptManager,
            $resourceManager
        );
    }

    /**
     * Split one registered item; the static method call stays in the session because of its bound parameters.
     *
     * @param null|Closure|SerializableClosure $callable
     * @param array<string, string> $definitions
     * @return array<string, mixed>
     */
    private function splitItem(object $definition, $callable, ?StaticMethodCall $staticMethod, array &$definitions): array
    {
        $item = ['definition' => $this->addDefinition($definition, $definitions)];
        if ($callable !== null) {
            $item['callable'] = $this->addDefinition($callable, $definitions);
        }
        if ($staticMethod !== null) {
            // Kept as an object, so custom subclasses are preserved.
            $item['static_method'] = $staticMethod;
        }

        return $item;
    }

    /**
     * Split a custom subclass; all state except its definitions stays in the session.
     *
     * @param array<string, string> $definitions
     * @return array<string, mixed>
     */
    private function splitCustomItem(object $registered, array &$definitions): array
    {
        $split = $this->customItemSplitter->split($registered);
        $references = [];
        foreach ($split['definitions'] as $definition) {
            $references[] = ['path' => $definition['path'], 'id' => $this->addDefinition($definition['value'], $definitions)];
        }

        return ['shell' => $split['shell'], 'shell_definitions' => $references];
    }

    /**
     * Pack a value and return its content hash.
     *
     * @param array<string, string> $definitions
     */
    private function addDefinition(object $value, array &$definitions): string
    {
        $packed = $this->packer->pack(['value' => $value]);
        $id = hash('sha256', $packed);
        $definitions[$id] = $packed;

        return $id;
    }

    /**
     * @param array<string, string> $definitions
     * @return mixed
     */
    private function unpackDefinition(string $id, array $definitions)
    {
        if (! isset($definitions[$id])) {
            throw ValidationError::requiredFieldMissing('definition', 'transport metadata');
        }

        return $this->packer->unpack($definitions[$id])['value'];
    }

    /**
     * Restore a custom subclass, or return null if the item is not one.
     *
     * @param array<string, mixed> $item
     * @param array<string, string> $definitions
     * @return mixed
     */
    private function restoreCustomItem(array $item, array $definitions)
    {
        if (isset($item['whole'])) {
            // Written by 0.1.14, which shared custom subclasses as one piece.
            return $this->unpackDefinition($item['whole'], $definitions);
        }
        if (! isset($item['shell'])) {
            return null;
        }

        foreach ($item['shell_definitions'] as $definition) {
            $this->customItemSplitter->restoreDefinition(
                $item['shell'],
                $definition['path'],
                $this->unpackDefinition($definition['id'], $definitions)
            );
        }

        return $item['shell'];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, string> $definitions
     * @return mixed
     */
    private function restoreCallable(array $item, array $definitions)
    {
        return isset($item['callable']) ? $this->unpackDefinition($item['callable'], $definitions) : null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function restoreStaticMethod(array $item): ?StaticMethodCall
    {
        return $item['static_method'] ?? null;
    }
}
