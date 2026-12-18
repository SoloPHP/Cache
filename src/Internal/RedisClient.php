<?php

declare(strict_types=1);

namespace Solo\Cache\Internal;

use Redis;
use Solo\Cache\Exception\CacheException;
use Solo\Cache\Exception\InvalidArgumentException;

/** @internal Sends raw commands and validates phpredis replies. */
final class RedisClient
{
    private bool $established = false;

    public function __construct(private readonly Redis $redis)
    {
    }

    public function checkReady(): true
    {
        // After a timeout only a command can reconnect. A fresh client must never
        // issue a command, as it could reach a server at the default address.
        $this->established = $this->established || $this->redis->isConnected();
        if (!$this->established) {
            throw new CacheException('Redis connection is not established');
        }

        $prefix = $this->redis->getOption(Redis::OPT_PREFIX);
        if ($prefix !== false && $prefix !== null && $prefix !== '') {
            throw new InvalidArgumentException('Use the adapter prefix instead of Redis::OPT_PREFIX');
        }

        if ($this->redis->getOption(Redis::OPT_SERIALIZER) !== Redis::SERIALIZER_NONE) {
            throw new InvalidArgumentException('Redis::OPT_SERIALIZER must be Redis::SERIALIZER_NONE');
        }

        if ($this->redis->getOption(Redis::OPT_COMPRESSION) !== Redis::COMPRESSION_NONE) {
            throw new InvalidArgumentException('Redis::OPT_COMPRESSION must be Redis::COMPRESSION_NONE');
        }

        if ($this->redis->getMode() !== Redis::ATOMIC) {
            throw new InvalidArgumentException('Redis cache requires a client outside transactions and pipelines');
        }

        return true;
    }

    public function get(string $key): string|false
    {
        $value = $this->command(fn () => $this->redis->get($key));
        if ($value !== false && !is_string($value)) {
            throw new CacheException('Unexpected Redis GET response');
        }

        return $value;
    }

    /**
     * @param list<string> $keys
     * @return list<string|false>
     */
    public function mget(array $keys): array
    {
        $values = $this->command(fn () => $this->redis->mGet($keys));
        if (!is_array($values) || count($values) !== count($keys)) {
            throw new CacheException('Unexpected Redis MGET response');
        }

        foreach ($values as $value) {
            if ($value !== false && !is_string($value)) {
                throw new CacheException('Unexpected Redis MGET item');
            }
        }

        /** @var list<string|false> */
        return array_values($values);
    }

    public function set(string $key, string $payload, ?int $seconds): true
    {
        return $this->requireWriteSuccess($this->command(fn () => $seconds === null
            ? $this->redis->set($key, $payload)
            : $this->redis->setex($key, $seconds, $payload)));
    }

    /** @param array<string, string> $values */
    public function mset(array $values, ?int $seconds): true
    {
        if ($seconds === null) {
            return $this->requireWriteSuccess($this->command(fn () => $this->redis->mSet($values)));
        }

        $results = $this->command(fn () => $this->pipelineSetex($values, $seconds));
        if (!is_array($results) || count($results) !== count($values)) {
            throw new CacheException('Unexpected Redis pipeline response');
        }
        foreach ($results as $result) {
            $this->requireWriteSuccess($result);
        }

        return true;
    }

    /** @param string|list<string> $keys */
    public function delete(string|array $keys): true
    {
        $result = $this->command(fn () => $this->redis->del($keys));
        if (!is_int($result) || $result < 0) {
            throw new CacheException('Redis delete returned an unsuccessful response');
        }

        return true;
    }

    /** @return iterable<array<int, string>> Batches of keys that start with the prefix. */
    public function scan(string $prefix): iterable
    {
        $pattern = addcslashes($prefix, '\\*?[]') . '*';
        $this->begin();
        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, $pattern, 1000);
            $this->checkLastError();
            if (!is_int($cursor) && !is_string($cursor)) {
                throw new CacheException('Redis SCAN did not return a cursor');
            }

            if ($keys !== false) {
                yield $keys;
            }
        } while ((string) $cursor !== '0');
    }

    /** @param array<string, string> $values */
    private function pipelineSetex(array $values, int $seconds): mixed
    {
        try {
            if ($this->redis->pipeline() === false) {
                throw new CacheException('Failed to start Redis pipeline');
            }
            foreach ($values as $key => $value) {
                if ($this->redis->setex($key, $seconds, $value) === false) {
                    throw new CacheException('Failed to queue Redis SETEX');
                }
            }

            return $this->redis->exec();
        } finally {
            // Never leave the client queuing commands after a failure.
            if ($this->redis->getMode() === Redis::PIPELINE) {
                $this->redis->discard();
            }
        }
    }

    /**
     * Reports a server error before the caller can reject the reply's format.
     *
     * @param callable(): mixed $send
     */
    private function command(callable $send): mixed
    {
        $this->begin();
        $reply = $send();
        $this->checkLastError();

        return $reply;
    }

    private function begin(): void
    {
        $this->checkReady();
        $this->redis->clearLastError();
    }

    private function requireWriteSuccess(mixed $result): true
    {
        if ($result !== true && $result !== 'OK') {
            throw new CacheException('Redis write returned an unsuccessful response');
        }

        return true;
    }

    private function checkLastError(): void
    {
        $error = $this->redis->getLastError();
        if ($error !== null) {
            throw new CacheException($error);
        }
    }
}
