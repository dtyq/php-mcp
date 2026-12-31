<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Server\Framework\Hyperf;

use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadata;
use Dtyq\PhpMcp\Server\Transports\Core\TransportMetadataCodec;
use Dtyq\PhpMcp\Server\Transports\Http\SessionManagerInterface;
use Dtyq\PhpMcp\Shared\Kernel\Packer\PackerInterface;
use Hyperf\Redis\RedisFactory;
use Hyperf\Redis\RedisProxy;

/**
 * Redis-based session manager implementation.
 *
 * This implementation stores sessions in Redis and is suitable for:
 * - Production environments with high performance requirements
 * - Multi-process applications with shared session state
 * - Distributed systems requiring centralized session storage
 *
 * Features:
 * - Automatic session expiration with TTL
 * - High performance with Redis
 * - Concurrent access support
 * - Identical tool, prompt and resource definitions are stored once and shared by all sessions
 */
class RedisSessionManager implements SessionManagerInterface
{
    /**
     * Renew the given keys and return the 1-based positions of the missing ones.
     */
    private const RENEW_DEFINITIONS_SCRIPT = <<<'LUA'
local missing = {}
for index = 1, #KEYS do
    if redis.call('EXPIRE', KEYS[index], ARGV[1]) == 0 then
        missing[#missing + 1] = index
    end
end
return missing
LUA;

    protected RedisProxy $redisProxy;

    // Session TTL in seconds (default: 30 minutes)
    private int $sessionTtl = 1800;

    // Redis key prefix for sessions
    private string $keyPrefix = 'mcp:session:';

    // Redis key prefix for shared definitions. The hash tag keeps them in one cluster slot, so they can be
    // read and renewed together. It must not start with the session prefix used by getActiveSessions().
    private string $definitionKeyPrefix = '{mcp:definition}:';

    private PackerInterface $packer;

    private TransportMetadataCodec $transportMetadataCodec;

    // Whether sessions keep the tools, prompts and resources they were initialized with
    private bool $storeTransportMetadata;

    /**
     * @param bool $storeTransportMetadata Set to false if every process registers the same tools, prompts and
     *                                     resources on its own. Requests then use those of the current process,
     *                                     and nothing about them is written to or read from Redis. Items registered
     *                                     while a session is initialized (HttpTransportAuthenticatedEvent) need true.
     */
    public function __construct(
        PackerInterface $packer,
        RedisFactory $redisFactory,
        ?int $sessionTtl = null,
        bool $storeTransportMetadata = true
    ) {
        $this->packer = $packer;
        $this->transportMetadataCodec = new TransportMetadataCodec($packer);
        $this->redisProxy = $redisFactory->get('default');
        if ($sessionTtl !== null) {
            $this->sessionTtl = $sessionTtl;
        }
        $this->storeTransportMetadata = $storeTransportMetadata;
    }

    /**
     * Create a new session and return the session ID.
     */
    public function createSession(): string
    {
        $sessionId = $this->generateSessionId();
        $sessionKey = $this->getSessionKey($sessionId);

        $sessionData = [
            'created_at' => time(),
            'last_activity' => time(),
        ];

        // Store session data with TTL
        $this->redisProxy->hMSet($sessionKey, $sessionData);
        $this->redisProxy->expire($sessionKey, $this->sessionTtl);

        return $sessionId;
    }

    /**
     * Check if a session exists and is valid.
     */
    public function isValidSession(string $sessionId): bool
    {
        $sessionKey = $this->getSessionKey($sessionId);
        return $this->redisProxy->exists($sessionKey) > 0;
    }

    /**
     * Update the last activity timestamp for a session.
     */
    public function updateSessionActivity(string $sessionId): bool
    {
        $sessionKey = $this->getSessionKey($sessionId);

        if (! $this->isValidSession($sessionId)) {
            return false;
        }

        // Update last activity and refresh TTL
        $this->redisProxy->hSet($sessionKey, 'last_activity', time());
        $this->redisProxy->expire($sessionKey, $this->sessionTtl);

        return true;
    }

    /**
     * Terminate a session.
     */
    public function terminateSession(string $sessionId): bool
    {
        $sessionKey = $this->getSessionKey($sessionId);

        if (! $this->isValidSession($sessionId)) {
            return false;
        }

        return $this->redisProxy->del($sessionKey) > 0;
    }

    /**
     * Get all active session IDs.
     */
    public function getActiveSessions(): array
    {
        $pattern = $this->keyPrefix . '*';
        $keys = $this->redisProxy->keys($pattern);

        // Extract session IDs from keys
        return array_map(function ($key) {
            return substr($key, strlen($this->keyPrefix));
        }, $keys);
    }

    /**
     * Clean up expired sessions.
     *
     * Note: Redis automatically handles TTL expiration, but this method
     * can be used to manually clean up sessions if needed.
     */
    public function cleanupExpiredSessions(): int
    {
        // Redis handles TTL automatically, but we can scan for any orphaned sessions
        $pattern = $this->keyPrefix . '*';
        $keys = $this->redisProxy->keys($pattern);
        $cleanedCount = 0;

        foreach ($keys as $key) {
            $ttl = $this->redisProxy->ttl($key);
            // If TTL is -1 (no expiration set) or expired, clean it up
            if ($ttl === -1 || $ttl === -2) {
                $this->redisProxy->del($key);
                ++$cleanedCount;
            }
        }

        return $cleanedCount;
    }

    /**
     * Get session details (for debugging/monitoring).
     *
     * @param string $sessionId The session ID
     * @return null|array<string, int> Session details or null if not found
     */
    public function getSessionDetails(string $sessionId): ?array
    {
        $sessionKey = $this->getSessionKey($sessionId);

        if (! $this->isValidSession($sessionId)) {
            return null;
        }

        $sessionData = $this->redisProxy->hGetAll($sessionKey);

        if (empty($sessionData)) {
            return null;
        }

        // Convert string values back to integers
        return [
            'created_at' => (int) $sessionData['created_at'],
            'last_activity' => (int) $sessionData['last_activity'],
            'ttl' => $this->redisProxy->ttl($sessionKey),
        ];
    }

    /**
     * Get session count.
     *
     * @return int Number of active sessions
     */
    public function getSessionCount(): int
    {
        $pattern = $this->keyPrefix . '*';
        $keys = $this->redisProxy->keys($pattern);
        return count($keys);
    }

    /**
     * Set metadata for a session.
     *
     * Transport metadata is split: shared definitions are stored once, and the session only keeps
     * references to them and the data that may belong to one user. It is left out completely if this
     * manager is configured not to store it.
     */
    public function setSessionMetadata(string $sessionId, array $metadata): bool
    {
        $sessionKey = $this->getSessionKey($sessionId);

        if (! $this->isValidSession($sessionId)) {
            return false;
        }

        if (! $this->storeTransportMetadata) {
            unset($metadata['transport_metadata']);
        }

        $transportMetadata = $metadata['transport_metadata'] ?? null;
        if ($transportMetadata instanceof TransportMetadata) {
            $split = $this->transportMetadataCodec->split($transportMetadata);
            if ($split !== null) {
                // Definitions first, so a stored session never references definitions that were not written.
                $this->storeDefinitions($split['definitions']);
                unset($metadata['transport_metadata']);
                $metadata['transport_metadata_session'] = $split['session'];
            }
        }

        // Store packed metadata in Redis hash
        $this->redisProxy->hSet($sessionKey, 'metadata', $this->packer->pack($metadata));

        // Update last activity and refresh TTL
        $this->redisProxy->hSet($sessionKey, 'last_activity', time());
        $this->redisProxy->expire($sessionKey, $this->sessionTtl);

        return true;
    }

    /**
     * Get metadata for a session.
     *
     * Returns null if the session does not exist, or if one of its shared definitions is missing or
     * damaged (for example evicted by Redis). In the latter case the session is removed, so the client initializes a new one.
     */
    public function getSessionMetadata(string $sessionId): ?array
    {
        $sessionKey = $this->getSessionKey($sessionId);

        if (! $this->isValidSession($sessionId)) {
            return null;
        }

        $metadata = $this->redisProxy->hGet($sessionKey, 'metadata');

        if ($metadata === false || $metadata === null) {
            return [];
        }

        $metadata = $this->packer->unpack($metadata);

        // Sessions written before definitions were shared contain transport_metadata itself.
        if (isset($metadata['transport_metadata_session'])) {
            $session = $metadata['transport_metadata_session'];
            $definitions = $this->loadDefinitions($this->transportMetadataCodec->getDefinitionIds($session));
            if ($definitions === null) {
                $this->redisProxy->del($sessionKey);
                return null;
            }
            unset($metadata['transport_metadata_session']);
            $metadata['transport_metadata'] = $this->transportMetadataCodec->restore($session, $definitions);
        }

        return $metadata;
    }

    /**
     * Store the definitions that do not exist yet and renew the others.
     *
     * @param array<string, string> $definitions Packed definitions indexed by content hash
     */
    private function storeDefinitions(array $definitions): void
    {
        $ids = array_map('strval', array_keys($definitions));
        foreach ($this->renewDefinitions($ids) as $id) {
            // Same key means same content, so concurrent writes are harmless.
            $this->redisProxy->setex($this->definitionKeyPrefix . $id, $this->getDefinitionTtl(), $definitions[$id]);
        }
    }

    /**
     * Load and renew definitions.
     *
     * @param array<int, string> $ids
     * @return null|array<string, string> Null if any definition is missing or damaged
     */
    private function loadDefinitions(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }

        $keys = $this->getDefinitionKeys($ids);
        $values = $this->redisProxy->mget($keys);
        if (! is_array($values) || count($values) !== count($ids)) {
            return null;
        }

        foreach ($ids as $index => $id) {
            if (! is_string($values[$index])) {
                return null;
            }
            // The session identifies definitions by content, so replaced content must not be used.
            if (! hash_equals($id, hash('sha256', $values[$index]))) {
                $this->redisProxy->del($keys[$index]);
                return null;
            }
        }
        $this->renewDefinitions($ids);

        return array_combine($ids, $values);
    }

    /**
     * Renew definitions in one round trip.
     *
     * @param array<int, string> $ids
     * @return array<int, string> Identifiers of missing definitions
     */
    private function renewDefinitions(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $arguments = $this->getDefinitionKeys($ids);
        $arguments[] = (string) $this->getDefinitionTtl();
        $missing = $this->redisProxy->eval(self::RENEW_DEFINITIONS_SCRIPT, $arguments, count($ids));
        if (! is_array($missing)) {
            // Scripts are not available, so renew one by one.
            return array_values(array_filter($ids, function (string $id) {
                return ! $this->redisProxy->expire($this->definitionKeyPrefix . $id, $this->getDefinitionTtl());
            }));
        }

        return array_map(static function ($position) use ($ids) {
            return $ids[(int) $position - 1];
        }, $missing);
    }

    /**
     * @param array<int, string> $ids
     * @return array<int, string>
     */
    private function getDefinitionKeys(array $ids): array
    {
        return array_map(function (string $id) {
            return $this->definitionKeyPrefix . $id;
        }, $ids);
    }

    /**
     * Definitions are renewed whenever a session is created or read, and must outlive these sessions.
     */
    private function getDefinitionTtl(): int
    {
        return $this->sessionTtl * 2;
    }

    /**
     * Get Redis key for session.
     *
     * @param string $sessionId The session ID
     * @return string Redis key for the session
     */
    private function getSessionKey(string $sessionId): string
    {
        return $this->keyPrefix . $sessionId;
    }

    /**
     * Generate a cryptographically secure session ID.
     *
     * @return string UUID v4 format session ID
     */
    private function generateSessionId(): string
    {
        // Generate UUID v4 format session ID (globally unique and cryptographically secure)
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0F | 0x40); // Version 4
        $data[8] = chr(ord($data[8]) & 0x3F | 0x80); // Variant bits

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
