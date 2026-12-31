<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Tests\Unit\Server\Framework\Hyperf;

use Dtyq\PhpMcp\Server\FastMcp\Prompts\PromptManager;
use Dtyq\PhpMcp\Server\FastMcp\Resources\ResourceManager;
use Dtyq\PhpMcp\Server\FastMcp\Tools\RegisteredTool;
use Dtyq\PhpMcp\Server\FastMcp\Tools\ToolManager;
use Dtyq\PhpMcp\Server\Framework\Hyperf\RedisSessionManager;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadata;
use Dtyq\PhpMcp\Shared\Kernel\Packer\OpisClosurePacker;
use Dtyq\PhpMcp\Shared\Utilities\StaticMethodCall;
use Dtyq\PhpMcp\Types\Tools\Tool;
use Hyperf\Redis\RedisFactory;
use Hyperf\Redis\RedisProxy;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/redis_stubs.php';

/**
 * @internal
 */
class RedisSessionManagerTest extends TestCase
{
    private const DEFINITION_PREFIX = '{mcp:definition}:';

    private RedisProxy $redis;

    private RedisSessionManager $manager;

    protected function setUp(): void
    {
        $this->redis = new RedisProxy();
        $this->manager = new RedisSessionManager(new OpisClosurePacker(), new RedisFactory($this->redis), 100);
    }

    public function testDefinitionsAreStoredOnceForManyUsers(): void
    {
        $sessions = [];
        for ($user = 0; $user < 100; ++$user) {
            $sessions['user-' . $user] = $this->openSession('user-' . $user, $user % 2 === 0 ? ['a', 'b', 'c'] : ['c', 'a']);
        }

        $this->assertCount(3, $this->redis->keys(self::DEFINITION_PREFIX . '*'));
        $this->assertCount(100, $this->manager->getActiveSessions());

        foreach ($sessions as $user => $sessionId) {
            $metadata = $this->manager->getSessionMetadata($sessionId);
            $this->assertNotNull($metadata);
            $this->assertSame(['transport_metadata', 'auth_info'], array_keys(array_merge(['transport_metadata' => null, 'auth_info' => null], $metadata)));
            $this->assertSame($user, $metadata['auth_info']);
            $tools = $metadata['transport_metadata']->getToolManager();
            $this->assertSame((int) substr($user, 5) % 2 === 0 ? ['a', 'b', 'c'] : ['c', 'a'], $tools->getNames());
            $this->assertSame($user, $tools->execute('a', []));
        }
    }

    public function testReadingASessionKeepsItsDefinitionsAlive(): void
    {
        $sessionId = $this->openSession('user', ['a']);

        for ($request = 0; $request < 10; ++$request) {
            $this->redis->now += 99;
            $this->assertTrue($this->manager->updateSessionActivity($sessionId));
            $this->assertNotNull($this->manager->getSessionMetadata($sessionId));
        }

        $this->redis->now += 100;
        $this->assertFalse($this->manager->isValidSession($sessionId));
        $this->redis->now += 100;
        $this->assertSame([], $this->redis->keys(self::DEFINITION_PREFIX . '*'));
    }

    public function testWorksWithoutScripts(): void
    {
        $this->redis->scriptsAvailable = false;
        $this->testReadingASessionKeepsItsDefinitionsAlive();
        $this->testDefinitionsAreStoredOnceForManyUsers();
    }

    public function testNewSessionRenewsExistingDefinitions(): void
    {
        $this->openSession('first', ['a']);
        $this->redis->now += 150;
        $second = $this->openSession('second', ['a']);
        $this->redis->now += 99;

        $this->assertNotNull($this->manager->getSessionMetadata($second));
        $this->assertCount(1, $this->redis->writtenKeys);
    }

    public function testMissingDefinitionEndsTheSessionAndIsWrittenAgain(): void
    {
        $sessionId = $this->openSession('user', ['a', 'b']);
        $this->redis->del($this->redis->keys(self::DEFINITION_PREFIX . '*')[0]);

        $this->assertNull($this->manager->getSessionMetadata($sessionId));
        $this->assertFalse($this->manager->isValidSession($sessionId));
        $this->assertNotNull($this->manager->getSessionMetadata($this->openSession('user', ['a', 'b'])));
    }

    public function testReplacedDefinitionIsNotUsed(): void
    {
        $sessionId = $this->openSession('user', ['a', 'b']);
        [$first, $second] = $this->redis->keys(self::DEFINITION_PREFIX . '*');
        $this->redis->data[$first] = $this->redis->data[$second];

        $this->assertNull($this->manager->getSessionMetadata($sessionId));
        $this->assertNotNull($this->manager->getSessionMetadata($this->openSession('user', ['a', 'b'])));
    }

    public function testTerminatingOneSessionDoesNotAffectOthers(): void
    {
        $first = $this->openSession('first', ['a']);
        $second = $this->openSession('second', ['a']);

        $this->assertTrue($this->manager->terminateSession($first));
        $this->assertNotNull($this->manager->getSessionMetadata($second));
    }

    public function testReadsSessionsWrittenByOlderVersions(): void
    {
        $sessionId = $this->manager->createSession();
        $packed = (new OpisClosurePacker())->pack(['transport_metadata' => $this->createMetadata('user', ['a']), 'auth_info' => 'user']);
        $this->redis->hSet('mcp:session:' . $sessionId, 'metadata', $packed);

        $metadata = $this->manager->getSessionMetadata($sessionId);

        $this->assertNotNull($metadata);
        $this->assertSame('user', $metadata['transport_metadata']->getToolManager()->execute('a', []));
    }

    public function testMetadataWithoutToolsOrTransportMetadata(): void
    {
        $empty = $this->openSession('user', []);
        $custom = $this->manager->createSession();
        $this->manager->setSessionMetadata($custom, ['custom' => 1]);

        $metadata = $this->manager->getSessionMetadata($empty);
        $this->assertNotNull($metadata);
        $this->assertSame(0, $metadata['transport_metadata']->getToolManager()->count());
        $this->assertSame(['custom' => 1], $this->manager->getSessionMetadata($custom));
        $this->assertSame([], $this->manager->getSessionMetadata($this->manager->createSession()));
        $this->assertNull($this->manager->getSessionMetadata('unknown'));
    }

    public function testTransportMetadataIsNotStoredWhenDisabled(): void
    {
        $this->manager = $this->createManagerWithoutTransportMetadata();
        $sessionId = $this->openSession('user', ['a', 'b']);

        $this->assertSame(['auth_info' => 'user'], $this->manager->getSessionMetadata($sessionId));
        $this->assertSame(['mcp:session:' . $sessionId], array_keys($this->redis->data));
    }

    public function testSwitchingTheOptionKeepsExistingSessions(): void
    {
        $storing = $this->manager;
        $withMetadata = $this->openSession('first', ['a']);
        $this->manager = $this->createManagerWithoutTransportMetadata();
        $withoutMetadata = $this->openSession('second', ['a']);

        $metadata = $this->manager->getSessionMetadata($withMetadata);
        $this->assertNotNull($metadata);
        $this->assertSame('first', $metadata['transport_metadata']->getToolManager()->execute('a', []));
        $this->assertSame(['auth_info' => 'second'], $storing->getSessionMetadata($withoutMetadata));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function runTool(array $arguments): string
    {
        return $arguments['user'];
    }

    private function createManagerWithoutTransportMetadata(): RedisSessionManager
    {
        return new RedisSessionManager(new OpisClosurePacker(), new RedisFactory($this->redis), 100, false);
    }

    /**
     * @param array<int, string> $tools
     */
    private function openSession(string $user, array $tools): string
    {
        $sessionId = $this->manager->createSession();
        $this->assertTrue($this->manager->setSessionMetadata($sessionId, [
            'transport_metadata' => $this->createMetadata($user, $tools),
            'auth_info' => $user,
        ]));

        return $sessionId;
    }

    /**
     * @param array<int, string> $tools
     */
    private function createMetadata(string $user, array $tools): TransportMetadata
    {
        $toolManager = new ToolManager();
        foreach ($tools as $name) {
            $toolManager->register(RegisteredTool::withStaticMethod(
                new Tool($name, ['type' => 'object', 'properties' => []], 'Description of ' . $name),
                new StaticMethodCall(self::class, 'runTool', ['user' => $user])
            ));
        }

        return new TransportMetadata('server', '1.0', '', $toolManager, new PromptManager(), new ResourceManager());
    }
}
