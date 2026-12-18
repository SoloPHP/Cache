<?php

declare(strict_types=1);

namespace Solo\Cache\Adapter;

use DateInterval;
use Redis;
use RedisException;
use Solo\Cache\Exception\CacheException;
use Solo\Cache\Exception\InvalidArgumentException;
use Solo\Cache\Internal\Key;
use Solo\Cache\Internal\PhpSerializer;
use Solo\Cache\Internal\RedisClient;
use Solo\Cache\Internal\Ttl;

class RedisAdapter extends AbstractAdapter
{
    /**
     * About 285,000 years: far below the point where Redis rejects an expiration as overflowing.
     * A 32-bit build cannot express it, and every TTL it can express is already shorter.
     */
    private const int MAX_TTL = PHP_INT_SIZE === 8 ? 9_000_000_000_000 : PHP_INT_MAX;

    private readonly string $prefix;

    private readonly RedisClient $client;

    public function __construct(
        Redis $redis,
        ErrorMode $mode = ErrorMode::Throw,
        string $prefix = 'cache:'
    ) {
        parent::__construct($mode);

        if ($prefix === '') {
            throw new InvalidArgumentException('Redis cache prefix cannot be empty');
        }

        $this->prefix = str_ends_with($prefix, ':') ? $prefix : $prefix . ':';

        $this->client = new RedisClient($redis);
        $this->run('connect', $this->client->checkReady(...));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        Key::validate($key);

        $value = $this->run('get', fn () => $this->client->get($this->prefix . $key));

        return $value === false ? $default : PhpSerializer::decode($value, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        Key::validate($key);
        $seconds = $this->seconds($ttl);

        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        // Check before serialization as well as before sending. Hooks can use the same client.
        if (!$this->run('set', $this->client->checkReady(...))) {
            return false;
        }

        $serialized = $this->encode($value);
        if ($serialized === false) {
            return false;
        }

        return $this->run('set', fn () => $this->client->set($this->prefix . $key, $serialized, $seconds));
    }

    public function delete(string $key): bool
    {
        Key::validate($key);

        return $this->run('delete', fn () => $this->client->delete($this->prefix . $key));
    }

    public function clear(): bool
    {
        return $this->run('clear', function (): bool {
            $pattern = addcslashes($this->prefix, '\\*?[]') . '*';
            foreach ($this->client->scan($pattern) as $keys) {
                $owned = [];
                foreach ($keys as $key) {
                    if (
                        str_starts_with($key, $this->prefix)
                        && Key::isValid(substr($key, strlen($this->prefix)))
                    ) {
                        $owned[] = $key;
                    }
                }

                if ($owned !== []) {
                    $this->client->delete($owned);
                }
            }

            return true;
        });
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = Key::keys($keys);

        if ($keys === []) {
            return [];
        }

        $rawValues = $this->run('getMultiple', fn () => $this->client->mget($this->prefixed($keys)));
        if ($rawValues === false) {
            return array_fill_keys($keys, $default);
        }

        $values = [];
        foreach ($keys as $index => $key) {
            $value = $rawValues[$index];
            $values[$key] = is_string($value) ? PhpSerializer::decode($value, $default) : $default;
        }

        return $values;
    }

    #[\Override]
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $values = Key::values($values);

        if ($values === []) {
            return true;
        }

        $seconds = $this->seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return $this->deleteMultiple(array_map(strval(...), array_keys($values)));
        }

        if (!$this->run('setMultiple', $this->client->checkReady(...))) {
            return false;
        }

        $serialized = [];
        foreach ($values as $key => $value) {
            $payload = $this->encode($value);
            if ($payload === false) {
                return false;
            }
            $serialized[$this->prefix . $key] = $payload;
        }

        return $this->run('setMultiple', fn () => $this->client->mset($serialized, $seconds));
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = Key::keys($keys);

        if ($keys === []) {
            return true;
        }

        return $this->run('deleteMultiple', fn () => $this->client->delete($this->prefixed($keys)));
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function prefixed(array $keys): array
    {
        return array_map(fn(string $key): string => $this->prefix . $key, $keys);
    }

    /** Seconds until expiry, capped below the point where Redis rejects it as overflowing. */
    private function seconds(null|int|DateInterval $ttl): ?int
    {
        $seconds = Ttl::seconds($ttl);

        return $seconds === null ? null : min($seconds, self::MAX_TTL);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T|false
     */
    private function run(string $operation, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (RedisException | CacheException $exception) {
            return $this->fail('Redis ' . $operation . ' operation failed: ' . $exception->getMessage(), $exception);
        }
    }
}
