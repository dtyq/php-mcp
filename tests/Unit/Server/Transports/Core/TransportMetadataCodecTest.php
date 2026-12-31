<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Tests\Unit\Server\Transports\Core;

use Dtyq\PhpMcp\Server\FastMcp\Prompts\PromptManager;
use Dtyq\PhpMcp\Server\FastMcp\Prompts\RegisteredPrompt;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResource;
use Dtyq\PhpMcp\Server\FastMcp\Resources\RegisteredResourceTemplate;
use Dtyq\PhpMcp\Server\FastMcp\Resources\ResourceManager;
use Dtyq\PhpMcp\Server\FastMcp\Tools\RegisteredTool;
use Dtyq\PhpMcp\Server\FastMcp\Tools\ToolManager;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadata;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadataCodec;
use Dtyq\PhpMcp\Shared\Exceptions\ValidationError;
use Dtyq\PhpMcp\Shared\Kernel\Packer\OpisClosurePacker;
use Dtyq\PhpMcp\Shared\Utilities\StaticMethodCall;
use Dtyq\PhpMcp\Types\Prompts\Prompt;
use Dtyq\PhpMcp\Types\Resources\Resource;
use Dtyq\PhpMcp\Types\Resources\ResourceTemplate;
use Dtyq\PhpMcp\Types\Resources\TextResourceContents;
use Dtyq\PhpMcp\Types\Tools\Tool;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class TransportMetadataCodecTest extends TestCase
{
    private OpisClosurePacker $packer;

    private TransportMetadataCodec $codec;

    protected function setUp(): void
    {
        $this->packer = new OpisClosurePacker();
        $this->codec = new TransportMetadataCodec($this->packer);
    }

    public function testUsersShareDefinitionsButKeepTheirOwnParametersAndTools(): void
    {
        $first = $this->splitThroughStorage($this->createMetadata([$this->createUserTool('search', 'user-a'), $this->createUserTool('export', 'user-a')]));
        $second = $this->splitThroughStorage($this->createMetadata([$this->createUserTool('export', 'user-b')]));

        $this->assertCount(2, $first['definitions']);
        $this->assertCount(1, $second['definitions']);
        $this->assertSame([], array_diff_key($second['definitions'], $first['definitions']));
        $this->assertStringNotContainsString('user-a', implode('', $first['definitions']));
        $this->assertStringNotContainsString('user-b', implode('', $second['definitions']));

        $definitions = $first['definitions'];
        $restoredFirst = $this->codec->restore($first['session'], $definitions)->getToolManager();
        $restoredSecond = $this->codec->restore($second['session'], $definitions)->getToolManager();

        $this->assertSame(['search', 'export'], $restoredFirst->getNames());
        $this->assertSame(['export'], $restoredSecond->getNames());
        $this->assertSame('user-a:q', $restoredFirst->execute('export', ['text' => 'q']));
        $this->assertSame('user-b:q', $restoredSecond->execute('export', ['text' => 'q']));
    }

    public function testRestoresEveryKindOfItem(): void
    {
        $suffix = '!';
        $metadata = $this->createMetadata([
            RegisteredTool::withCallable($this->createTool('closure'), static function (array $arguments) use ($suffix) {
                return $arguments['text'] . $suffix;
            }),
        ]);
        $metadata->getPromptManager()->register(RegisteredPrompt::withCallable(new Prompt('greet', 'Greeting'), static function () {
            return 'hello';
        }));
        $metadata->getResourceManager()->register(RegisteredResource::withStaticMethod(
            new Resource('test://static', 'static'),
            new StaticMethodCall(self::class, 'readResource', ['owner' => 'user-a'])
        ));
        $metadata->getResourceManager()->registerTemplate(new RegisteredResourceTemplate(
            new ResourceTemplate('test://{id}', 'template'),
            static function (array $parameters) {
                return new TextResourceContents('test://' . $parameters['id'], 'content');
            }
        ));

        $split = $this->splitThroughStorage($metadata);
        $ids = $this->codec->getDefinitionIds($split['session']);
        $restored = $this->codec->restore($split['session'], $split['definitions']);

        $this->assertSame(array_map('strval', array_keys($split['definitions'])), $ids);
        $this->assertSame(['server', '1.0', 'instructions'], [$restored->getName(), $restored->getVersion(), $restored->getInstructions()]);
        $this->assertSame('hi!', $restored->getToolManager()->execute('closure', ['text' => 'hi']));
        $this->assertEquals($metadata->getPromptManager()->execute('greet', []), $restored->getPromptManager()->execute('greet', []));
        $this->assertEquals(
            $metadata->getResourceManager()->getContent('test://static'),
            $restored->getResourceManager()->getContent('test://static')
        );
        $this->assertSame(['test://{id}'], $restored->getResourceManager()->getTemplateUris());
        $this->assertEquals(
            $metadata->getResourceManager()->generateFromTemplate('test://{id}', ['id' => '7']),
            $restored->getResourceManager()->generateFromTemplate('test://{id}', ['id' => '7'])
        );
    }

    public function testKeepsCustomRegisteredItemsAndRefusesCustomContainers(): void
    {
        $split = $this->splitThroughStorage($this->createMetadata([
            new CustomRegisteredTool($this->createTool('custom'), null, new StaticMethodCall(self::class, 'runTool', ['user' => 'user-a'])),
        ]));
        $restored = $this->codec->restore($split['session'], $split['definitions'])->getToolManager()->get('custom');

        $this->assertInstanceOf(CustomRegisteredTool::class, $restored);
        $this->assertSame('user-a:q', $restored->execute(['text' => 'q']));
        $this->assertNull($this->codec->split(new CustomTransportMetadata('server', '1.0', '', new ToolManager(), new PromptManager(), new ResourceManager())));
    }

    public function testCustomToolsShareOnlyTheirDefinition(): void
    {
        $observer = new ToolObserver('user-a');
        $tools = [
            new ObservedTool($this->createUserTool('search', 'user-a'), $observer),
            new ObservedTool($this->createUserTool('export', 'user-a'), $observer),
        ];
        $first = $this->splitThroughStorage($this->createMetadata($tools));
        $second = $this->splitThroughStorage($this->createMetadata([
            new ObservedTool($this->createUserTool('search', 'user-b'), new ToolObserver('user-b')),
            new ObservedTool($this->createUserTool('export', 'user-b'), new ToolObserver('user-b')),
        ]));

        // Two tools, although each one is held by the subclass and by the tool it wraps.
        $this->assertCount(2, $first['definitions']);
        $this->assertSame($first['definitions'], $second['definitions']);
        $this->assertStringNotContainsString('user-a', implode('', $first['definitions']));
        $this->assertStringNotContainsString('Description of', $this->packer->pack($first['session']));
        $this->assertCount(2, $this->codec->getDefinitionIds($first['session']));

        $restored = $this->codec->restore($first['session'], $first['definitions'])->getToolManager();
        $this->assertSame('user-a>user-a:q', $restored->execute('search', ['text' => 'q']));
        $this->assertEquals($tools[1], $restored->get('export'));
        $restoredTools = array_values($restored->getAll());
        $this->assertInstanceOf(ObservedTool::class, $restoredTools[0]);
        $this->assertInstanceOf(ObservedTool::class, $restoredTools[1]);
        $this->assertSame($restoredTools[0]->observer, $restoredTools[1]->observer);

        $restored = $this->codec->restore($second['session'], $first['definitions'])->getToolManager();
        $this->assertSame('user-b>user-b:q', $restored->execute('search', ['text' => 'q']));

        // Splitting must not change the tools of the running server.
        $this->assertSame('user-a>user-a:q', $tools[0]->execute(['text' => 'q']));
    }

    public function testRestoresCustomPromptsAndResources(): void
    {
        $metadata = $this->createMetadata([]);
        $metadata->getPromptManager()->register(new CustomRegisteredPrompt(new Prompt('greet', 'Greeting'), static function () {
            return 'hello';
        }));
        $metadata->getResourceManager()->register(new CustomRegisteredResource(
            new Resource('test://static', 'static'),
            null,
            new StaticMethodCall(self::class, 'readResource', ['owner' => 'user-a'])
        ));
        $metadata->getResourceManager()->registerTemplate(new CustomRegisteredResourceTemplate(
            new ResourceTemplate('test://{id}', 'template'),
            static function (array $parameters) {
                return new TextResourceContents('test://' . $parameters['id'], 'content');
            }
        ));

        $split = $this->splitThroughStorage($metadata);
        $restored = $this->codec->restore($split['session'], $split['definitions']);

        $this->assertCount(3, $split['definitions']);
        $this->assertInstanceOf(CustomRegisteredPrompt::class, $restored->getPromptManager()->get('greet'));
        $this->assertEquals($metadata->getPromptManager()->execute('greet', []), $restored->getPromptManager()->execute('greet', []));
        $this->assertInstanceOf(CustomRegisteredResource::class, $restored->getResourceManager()->get('test://static'));
        $this->assertEquals(
            $metadata->getResourceManager()->getContent('test://static'),
            $restored->getResourceManager()->getContent('test://static')
        );
        $this->assertEquals(
            $metadata->getResourceManager()->generateFromTemplate('test://{id}', ['id' => '7']),
            $restored->getResourceManager()->generateFromTemplate('test://{id}', ['id' => '7'])
        );
    }

    public function testKeepsToolsWithCustomSerializationInTheSession(): void
    {
        $split = $this->splitThroughStorage($this->createMetadata([
            new SleepingTool($this->createTool('sleeping'), null, new StaticMethodCall(self::class, 'runTool', ['user' => 'user-a'])),
        ]));

        $this->assertSame([], $split['definitions']);
        $restored = $this->codec->restore($split['session'], [])->getToolManager();
        $this->assertSame('user-a:q', $restored->execute('sleeping', ['text' => 'q']));
    }

    public function testClosureBoundToCustomToolKeepsUsingTheSameTool(): void
    {
        $split = $this->splitThroughStorage($this->createMetadata([new ContextTool($this->createTool('context'))]));

        $this->assertSame([], $split['definitions']);
        $restored = $this->codec->restore($split['session'], [])->getToolManager();
        $this->assertSame('q', $restored->execute('context', ['text' => 'q']));
    }

    public function testKeepsAnonymousClassesAsTheyAre(): void
    {
        // Their generated class name cannot be used by the process that restores the session.
        $tool = new class($this->createUserTool('search', 'user-a')) extends RegisteredTool {
            private RegisteredTool $inner;

            public function __construct(RegisteredTool $inner)
            {
                parent::__construct($inner->getTool(), null, $inner->getStaticMethod());
                $this->inner = $inner;
            }

            public function execute(array $arguments)
            {
                return $this->inner->execute($arguments);
            }
        };
        $split = $this->codec->split($this->createMetadata([$tool]));

        $this->assertNotNull($split);
        $this->assertSame([], $split['definitions']);
        $this->assertSame($tool, $split['session']['tools'][0]['shell']);
    }

    public function testReadsCustomToolsStoredAsOneDefinition(): void
    {
        // Format of 0.1.14.
        $split = $this->splitThroughStorage($this->createMetadata([]));
        $packed = $this->packer->pack(['value' => new ObservedTool($this->createUserTool('search', 'user-a'), new ToolObserver('user-a'))]);
        $split['session']['tools'] = [['whole' => 'id']];

        $this->assertSame(['id'], $this->codec->getDefinitionIds($split['session']));
        $restored = $this->codec->restore($split['session'], ['id' => $packed])->getToolManager();
        $this->assertSame('user-a>user-a:q', $restored->execute('search', ['text' => 'q']));
    }

    public function testMissingDefinitionIsRejected(): void
    {
        $split = $this->splitThroughStorage($this->createMetadata([$this->createUserTool('search', 'user-a')]));

        $this->expectException(ValidationError::class);
        $this->codec->restore($split['session'], []);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function runTool(array $arguments): string
    {
        return $arguments['user'] . ':' . $arguments['text'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function readResource(array $arguments): string
    {
        return 'owned by ' . $arguments['owner'];
    }

    /**
     * Split metadata and pack the session data, as a session manager does.
     *
     * @return array{session: array<string, mixed>, definitions: array<string, string>}
     */
    private function splitThroughStorage(TransportMetadata $metadata): array
    {
        $split = $this->codec->split($metadata);
        $this->assertNotNull($split);

        return [
            'session' => $this->packer->unpack($this->packer->pack($split['session'])),
            'definitions' => $split['definitions'],
        ];
    }

    /**
     * @param array<int, RegisteredTool> $tools
     */
    private function createMetadata(array $tools): TransportMetadata
    {
        $toolManager = new ToolManager();
        foreach ($tools as $tool) {
            $toolManager->register($tool);
        }

        return new TransportMetadata('server', '1.0', 'instructions', $toolManager, new PromptManager(), new ResourceManager());
    }

    private function createUserTool(string $name, string $user): RegisteredTool
    {
        return RegisteredTool::withStaticMethod($this->createTool($name), new StaticMethodCall(self::class, 'runTool', ['user' => $user]));
    }

    private function createTool(string $name): Tool
    {
        return new Tool($name, ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'Description of ' . $name);
    }
}

/**
 * @internal
 */
class CustomRegisteredTool extends RegisteredTool
{
}

/**
 * @internal
 */
class CustomTransportMetadata extends TransportMetadata
{
}

/**
 * @internal
 */
class ToolObserver
{
    public string $user;

    public function __construct(string $user)
    {
        $this->user = $user;
    }
}

/**
 * Decorator that holds the original tool and a shared object.
 *
 * @internal
 */
class ObservedTool extends RegisteredTool
{
    public ToolObserver $observer;

    private RegisteredTool $inner;

    public function __construct(RegisteredTool $inner, ToolObserver $observer)
    {
        parent::__construct($inner->getTool(), null, $inner->getStaticMethod());
        $this->inner = $inner;
        $this->observer = $observer;
    }

    public function execute(array $arguments)
    {
        return $this->observer->user . '>' . $this->inner->execute($arguments);
    }
}

/**
 * Tool whose closure reads state that is set during execution.
 *
 * @internal
 */
class ContextTool extends RegisteredTool
{
    private string $context = 'unset';

    public function __construct(Tool $tool)
    {
        parent::__construct($tool, function () {
            return $this->context;
        });
    }

    public function execute(array $arguments)
    {
        $this->context = $arguments['text'];
        return parent::execute($arguments);
    }
}

/**
 * @internal
 */
class SleepingTool extends RegisteredTool
{
    public function __wakeup(): void
    {
        // Fails if the definition is missing.
        $this->getName();
    }
}

/**
 * @internal
 */
class CustomRegisteredPrompt extends RegisteredPrompt
{
}

/**
 * @internal
 */
class CustomRegisteredResource extends RegisteredResource
{
}

/**
 * @internal
 */
class CustomRegisteredResourceTemplate extends RegisteredResourceTemplate
{
}
