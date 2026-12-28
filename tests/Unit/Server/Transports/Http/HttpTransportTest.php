<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Tests\Unit\Server\Transports\Http;

use Dtyq\PhpMcp\Server\FastMcp\Prompts\PromptManager;
use Dtyq\PhpMcp\Server\FastMcp\Resources\ResourceManager;
use Dtyq\PhpMcp\Server\FastMcp\Tools\RegisteredTool;
use Dtyq\PhpMcp\Server\FastMcp\Tools\ToolManager;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadata;
use Dtyq\PhpMcp\Server\Transports\Http\HttpTransport;
use Dtyq\PhpMcp\Server\Transports\Http\SessionManagerInterface;
use Dtyq\PhpMcp\Shared\Auth\AuthenticatorInterface;
use Dtyq\PhpMcp\Tests\BaseTest;
use Dtyq\PhpMcp\Types\Auth\AuthInfo;
use Dtyq\PhpMcp\Types\Tools\Tool;
use GuzzleHttp\Psr7\Request;

/**
 * @internal
 */
class HttpTransportTest extends BaseTest
{
    /**
     * @dataProvider provideMetadataWithoutAuthInfo
     * @param null|array<string, mixed> $sessionMetadata
     */
    public function testSessionWithoutAuthInfoNeverReachesTheTool(?array $sessionMetadata): void
    {
        $authenticator = $this->createAuthenticator();
        $called = false;
        $response = $this->callTool($sessionMetadata, $authenticator, $called);

        $this->assertSame(400, $response['status']);
        $this->assertSame(-32600, $response['body']['error']['code']);
        $this->assertSame(7, $response['body']['id']);
        $this->assertFalse($called);
        $this->assertSame(0, $authenticator->checks);
    }

    /**
     * @return array<string, array{null|array<string, mixed>}>
     */
    public static function provideMetadataWithoutAuthInfo(): array
    {
        return [
            'session ended' => [null],
            'recreated by a concurrent request' => [[]],
            'incomplete' => [['auth_info' => null]],
        ];
    }

    public function testExistingSessionIsStillChecked(): void
    {
        $authenticator = $this->createAuthenticator();
        $called = false;
        $response = $this->callTool(['auth_info' => AuthInfo::anonymous()], $authenticator, $called);

        $this->assertSame(200, $response['status']);
        $this->assertTrue($called);
        $this->assertSame(1, $authenticator->checks);
    }

    /**
     * @param null|array<string, mixed> $sessionMetadata
     * @return array{status: int, body: array<string, mixed>}
     */
    private function callTool(?array $sessionMetadata, AuthenticatorInterface $authenticator, bool &$called): array
    {
        $sessionManager = $this->createMock(SessionManagerInterface::class);
        $sessionManager->method('isValidSession')->willReturn(true);
        $sessionManager->method('getSessionMetadata')->willReturn($sessionMetadata);

        $toolManager = new ToolManager();
        $toolManager->register(RegisteredTool::withCallable(
            new Tool('run', ['type' => 'object', 'properties' => []]),
            static function () use (&$called) {
                $called = true;
                return 'ok';
            }
        ));
        $transport = new HttpTransport(
            $this->createApplication(),
            new TransportMetadata('server', '1.0', '', $toolManager, new PromptManager(), new ResourceManager()),
            $sessionManager,
            $authenticator
        );
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'run', 'arguments' => []]]);
        $response = $transport->handleRequest(new Request('POST', '/mcp', ['Mcp-Session-Id' => 'session'], (string) $body), 'server', '1.0');

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    /**
     * @return AuthenticatorInterface&object{checks: int}
     */
    private function createAuthenticator(): AuthenticatorInterface
    {
        return new class implements AuthenticatorInterface {
            public int $checks = 0;

            public function authenticate(string $server, string $version): AuthInfo
            {
                return AuthInfo::anonymous();
            }

            public function check(AuthInfo $authInfo): void
            {
                ++$this->checks;
            }
        };
    }
}
