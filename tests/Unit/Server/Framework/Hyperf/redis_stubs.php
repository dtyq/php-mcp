<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Hyperf\Redis;

// Hyperf is an optional dependency, so tests use a small in-memory replacement.
if (! class_exists(RedisProxy::class)) {
    /**
     * In-memory replacement with a manual clock.
     */
    class RedisProxy
    {
        public int $now = 0;

        /** @var array<string, array<string, mixed>|string> */
        public array $data = [];

        /** @var array<string, int> */
        public array $expiresAt = [];

        /** @var array<int, string> */
        public array $writtenKeys = [];

        public bool $scriptsAvailable = true;

        /**
         * @param array<string, mixed> $values
         */
        public function hMSet(string $key, array $values): bool
        {
            $current = $this->has($key) ? $this->data[$key] : [];
            $this->data[$key] = array_merge(is_array($current) ? $current : [], $values);
            return true;
        }

        /**
         * @param mixed $value
         */
        public function hSet(string $key, string $field, $value): int
        {
            $this->hMSet($key, [$field => $value]);
            return 1;
        }

        /**
         * @return mixed
         */
        public function hGet(string $key, string $field)
        {
            return $this->has($key) && is_array($this->data[$key]) ? ($this->data[$key][$field] ?? false) : false;
        }

        public function exists(string $key): int
        {
            return $this->has($key) ? 1 : 0;
        }

        public function expire(string $key, int $ttl): bool
        {
            if (! $this->has($key)) {
                return false;
            }
            $this->expiresAt[$key] = $this->now + $ttl;
            return true;
        }

        public function del(string $key): int
        {
            $exists = $this->has($key);
            unset($this->data[$key], $this->expiresAt[$key]);
            return $exists ? 1 : 0;
        }

        public function setex(string $key, int $ttl, string $value): bool
        {
            $this->data[$key] = $value;
            $this->expiresAt[$key] = $this->now + $ttl;
            $this->writtenKeys[] = $key;
            return true;
        }

        /**
         * @param array<int, string> $keys
         * @return array<int, false|string>
         */
        public function mget(array $keys): array
        {
            return array_map(function (string $key) {
                return $this->has($key) && is_string($this->data[$key]) ? $this->data[$key] : false;
            }, $keys);
        }

        /**
         * Emulates the only script in use: renew keys and return the 1-based positions of missing ones.
         *
         * @param array<int, string> $arguments
         * @return array<int, int>|false
         */
        public function eval(string $script, array $arguments, int $keyCount)
        {
            if (! $this->scriptsAvailable) {
                return false;
            }
            $missing = [];
            for ($index = 0; $index < $keyCount; ++$index) {
                if (! $this->expire($arguments[$index], (int) $arguments[$keyCount])) {
                    $missing[] = $index + 1;
                }
            }
            return $missing;
        }

        /**
         * @return array<int, string>
         */
        public function keys(string $pattern): array
        {
            $prefix = rtrim($pattern, '*');
            return array_values(array_filter(array_keys($this->data), function (string $key) use ($prefix) {
                return strpos($key, $prefix) === 0 && $this->has($key);
            }));
        }

        private function has(string $key): bool
        {
            return isset($this->data[$key]) && ($this->expiresAt[$key] ?? PHP_INT_MAX) > $this->now;
        }
    }
}

if (! class_exists(RedisFactory::class)) {
    class RedisFactory
    {
        private RedisProxy $proxy;

        public function __construct(RedisProxy $proxy)
        {
            $this->proxy = $proxy;
        }

        public function get(string $name): RedisProxy
        {
            return $this->proxy;
        }
    }
}
