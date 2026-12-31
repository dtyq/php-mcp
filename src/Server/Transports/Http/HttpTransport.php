<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Server\Transports\Http;

use Dtyq\PhpMcp\Server\Transports\Core\AbstractTransport;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadata;
use Dtyq\PhpMcp\Server\Transports\Http\Event\HttpTransportAuthenticatedEvent;
use Dtyq\PhpMcp\Shared\Auth\AuthenticatorInterface;
use Dtyq\PhpMcp\Shared\Auth\NullAuthenticator;
use Dtyq\PhpMcp\Shared\Kernel\Application;
use Dtyq\PhpMcp\Shared\Utilities\JsonUtils;
use Dtyq\PhpMcp\Types\Constants\TransportTypes;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;

class HttpTransport extends AbstractTransport
{
    private SessionManagerInterface $sessionManager;

    private AuthenticatorInterface $authenticator;

    public function __construct(
        Application $application,
        TransportMetadata $transportMetadata,
        ?SessionManagerInterface $sessionManager = null,
        ?AuthenticatorInterface $authenticator = null
    ) {
        parent::__construct($application, $transportMetadata);

        if (is_null($sessionManager)) {
            if ($application->has(SessionManagerInterface::class)) {
                $sessionManager = $application->get(SessionManagerInterface::class);
            } else {
                // Default to file-based session manager if none provided
                $sessionManager = new FileSessionManager($application->getPacker());
            }
        }
        if (is_null($authenticator)) {
            if ($application->has(NullAuthenticator::class)) {
                $authenticator = $application->get(NullAuthenticator::class);
            } else {
                // Default to null authenticator if none provided
                $authenticator = new NullAuthenticator();
            }
        }

        $this->sessionManager = $sessionManager;
        $this->authenticator = $authenticator;
    }

    public function handleRequest(RequestInterface $request, string $server, string $version): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        try {
            // Get session ID from header
            $sessionId = $this->getSessionIdFromRequest($request);

            if ($method === 'DELETE' && $sessionId) {
                // Handle session termination
                $this->terminateSession($sessionId);
                return new Response(204, [
                    'Access-Control-Allow-Origin' => '*',
                    'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS, DELETE',
                    'Access-Control-Allow-Headers' => 'Content-Type, Accept, Mcp-Session-Id',
                ]);
            }

            if ($method !== 'POST') {
                return new Response(405, [
                    'Content-Type' => 'application/json',
                    'Access-Control-Allow-Origin' => '*',
                    'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type, Accept, Mcp-Session-Id',
                ], JsonUtils::encode(['error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE));
            }

            // Parse the request body to check if it's an initialization request
            $body = $request->getBody()->getContents();
            $jsonData = JsonUtils::decode($body, true);

            $headers = [
                'Content-Type' => 'application/json',
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                'Access-Control-Allow-Headers' => 'Content-Type, Accept, Mcp-Session-Id',
            ];

            $isInitializeRequest = $this->isInitializeRequest($jsonData);

            // Handle session validation
            if (! $isInitializeRequest) {
                // Non-initialization requests must have valid session ID
                if (! $sessionId || ! $this->sessionManager->isValidSession($sessionId)) {
                    return $this->createInvalidSessionResponse($jsonData['id'] ?? null);
                }
                $this->sessionManager->updateSessionActivity($sessionId);

                $sessionMetadata = $this->sessionManager->getSessionMetadata($sessionId);
                $authInfo = $sessionMetadata['auth_info'] ?? null;
                if ($authInfo === null) {
                    // Every initialized session has auth_info. It is missing if the session ended, its metadata is
                    // incomplete, or a concurrent request removed it. Never continue, otherwise the check below
                    // would be skipped.
                    return $this->createInvalidSessionResponse($jsonData['id'] ?? null);
                }
                if (method_exists($this->authenticator, 'check')) {
                    // If authenticator supports check method, use it。next version must
                    $this->authenticator->check($authInfo);
                }

                $historyTransportMetadata = $sessionMetadata['transport_metadata'] ?? null;
                if ($historyTransportMetadata instanceof TransportMetadata) {
                    $this->transportMetadata = $historyTransportMetadata;
                } elseif (($sessionMetadata['server'] ?? $server) !== $server || ($sessionMetadata['version'] ?? $version) !== $version) {
                    // Without its own tools, the session would use those of the requested server, although it was
                    // only authenticated for another one.
                    return $this->createInvalidSessionResponse($jsonData['id'] ?? null);
                }
            } else {
                $authInfo = $this->authenticator->authenticate($server, $version);
                $this->app->getEventDispatcher()->dispatch(new HttpTransportAuthenticatedEvent($server, $version, $authInfo, $this->transportMetadata));

                $sessionId = $this->sessionManager->createSession();
                $this->sessionManager->setSessionMetadata($sessionId, [
                    'transport_metadata' => $this->transportMetadata,
                    'auth_info' => $authInfo,
                    'server' => $server,
                    'version' => $version,
                ]);
                $headers['Mcp-Session-Id'] = $sessionId;
            }

            $responseBody = $this->handleMessage($body);
            if (! $responseBody) {
                return new Response(200, [
                    'Content-Type' => 'application/json',
                ], JsonUtils::encode([
                    'jsonrpc' => '2.0',
                    'result' => new stdClass(),
                    'id' => $jsonData['id'] ?? null,
                ]));
            }

            return new Response(200, $headers, $responseBody);
        } catch (Throwable $exception) {
            return new Response(500, [
                'Content-Type' => 'application/json',
            ], JsonUtils::encode(['error' => 'Error: ' . $exception->getMessage()]));
        }
    }

    /**
     * Get session manager instance.
     */
    public function getSessionManager(): SessionManagerInterface
    {
        return $this->sessionManager;
    }

    /**
     * Terminate a session (delegated to session manager).
     */
    public function terminateSession(string $sessionId): bool
    {
        $terminated = $this->sessionManager->terminateSession($sessionId);
        if ($terminated) {
            $this->logger->info('Session terminated', ['sessionId' => $sessionId]);
        }
        return $terminated;
    }

    /**
     * Get all active sessions (delegated to session manager).
     *
     * @return string[]
     */
    public function getActiveSessions(): array
    {
        return $this->sessionManager->getActiveSessions();
    }

    public function start(): void
    {
    }

    public function stop(): void
    {
    }

    public function sendMessage(string $message): void
    {
    }

    protected function getTransportType(): string
    {
        return TransportTypes::TRANSPORT_TYPE_HTTP;
    }

    /**
     * Create the response that asks the client to initialize a new session.
     *
     * @param null|int|string $requestId
     */
    private function createInvalidSessionResponse($requestId): ResponseInterface
    {
        return new Response(400, [
            'Content-Type' => 'application/json',
        ], JsonUtils::encode([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => -32600,
                'message' => 'Invalid or missing Mcp-Session-Id header',
            ],
            'id' => $requestId,
        ]));
    }

    /**
     * Get session ID from request headers.
     */
    private function getSessionIdFromRequest(RequestInterface $request): ?string
    {
        $sessionHeaders = $request->getHeader('Mcp-Session-Id');
        if (empty($sessionHeaders)) {
            // Try alternative header name (some clients might use different case)
            $sessionHeaders = $request->getHeader('MCP-Session-ID');
        }

        return ! empty($sessionHeaders) ? $sessionHeaders[0] : null;
    }

    /**
     * Check if the request is an initialization request.
     *
     * @param mixed $jsonData
     */
    private function isInitializeRequest($jsonData): bool
    {
        if (! is_array($jsonData)) {
            return false;
        }

        // Handle single request
        if (isset($jsonData['method'])) {
            return $jsonData['method'] === 'initialize';
        }

        // Handle batch requests
        if (isset($jsonData[0])) {
            foreach ($jsonData as $request) {
                if (isset($request['method']) && $request['method'] === 'initialize') {
                    return true;
                }
            }
        }

        return false;
    }
}
