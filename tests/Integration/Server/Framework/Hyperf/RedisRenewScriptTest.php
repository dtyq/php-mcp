<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\PhpMcp\Tests\Integration\Server\Framework\Hyperf;

use Dtyq\PhpMcp\Server\Framework\Hyperf\RedisSessionManager;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;

/**
 * Runs the renew script on a real Redis, which the in-memory replacement of the unit tests cannot do.
 *
 * Set MCP_TEST_REDIS (host:port) to a disposable Redis instance to enable it.
 *
 * @internal
 */
class RedisRenewScriptTest extends TestCase
{
    public function testRenewsExistingKeysAndReportsMissingPositions(): void
    {
        $address = (string) getenv('MCP_TEST_REDIS');
        if ($address === '' || ! class_exists(Redis::class)) {
            $this->markTestSkipped('MCP_TEST_REDIS or the redis extension is not available.');
        }

        [$host, $port] = explode(':', $address);
        $redis = new Redis();
        $redis->connect($host, (int) $port);
        $prefix = '{mcp:definition}:test-' . bin2hex(random_bytes(6)) . ':';
        $redis->setex($prefix . 'b', 10, 'value');

        $script = (new ReflectionClass(RedisSessionManager::class))->getConstant('RENEW_DEFINITIONS_SCRIPT');
        $missing = $redis->eval($script, [$prefix . 'a', $prefix . 'b', $prefix . 'c', '100'], 3);
        $ttl = $redis->ttl($prefix . 'b');
        $redis->del($prefix . 'b');

        $this->assertSame([1, 3], $missing);
        $this->assertGreaterThan(90, $ttl);
    }
}
