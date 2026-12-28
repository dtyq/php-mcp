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
