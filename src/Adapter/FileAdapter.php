<?php

declare(strict_types=1);

namespace Solo\Cache\Adapter;

use DateInterval;
use DirectoryIterator;
use Random\RandomException;
use Solo\Cache\Exception\CacheException;
use Solo\Cache\Internal\FileHeader;
use Solo\Cache\Internal\Key;
use Solo\Cache\Internal\PhpSerializer;
use Solo\Cache\Internal\Ttl;
use UnexpectedValueException;

class FileAdapter extends AbstractAdapter
{
    private const string ENTRY = 'solo-[a-f0-9]{64}\.cache';

    private const string TEMPORARY = '\.solo-cache-[a-f0-9]{16}\.tmp';

    private readonly string $cacheDirectory;

    public function __construct(string $cacheDirectory, ErrorMode $mode = ErrorMode::Throw)
    {
        parent::__construct($mode);

        if ($cacheDirectory === '' || str_contains($cacheDirectory, "\0")) {
            throw new CacheException('Invalid cache directory');
        }

        if (!is_dir($cacheDirectory) && !@mkdir($cacheDirectory, 0700, true) && !is_dir($cacheDirectory)) {
            throw new CacheException('Failed to create cache directory: ' . $cacheDirectory);
        }

        $directory = realpath($cacheDirectory);
        if ($directory === false || !is_writable($directory)) {
            throw new CacheException('Cache directory is not writable: ' . $cacheDirectory);
        }

        $this->cacheDirectory = $directory;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        Key::validate($key);
        $path = $this->path($key);
        $handle = $this->open($path);
        if (!is_resource($handle)) {
            return $default;
        }

        try {
            $length = $this->liveLength($handle, $path);
            if (!is_int($length)) {
                return $default;
            }

            $payload = @stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if ($payload === false || strlen($payload) !== $length) {
            $this->fail('Failed to read cache file: ' . $path);
            return $default;
        }

        return PhpSerializer::decode($payload, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        Key::validate($key);
        $seconds = Ttl::seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $payload = $this->encode($value);
        if ($payload === false) {
            return false;
        }

        return $this->withLock(fn (): bool => $this->publish($this->path($key), $payload, $seconds));
    }

    public function delete(string $key): bool
    {
        Key::validate($key);

        return $this->withLock(fn (): bool => $this->remove($this->path($key)));
    }

    public function clear(): bool
    {
        return $this->withLock(function (): bool {
            $files = $this->files();
            if ($files === false) {
                return false;
            }

            $success = true;
            foreach ($files as $path => $temporary) {
                $success = $this->remove($path) && $success;
            }

            return $success;
        });
    }

    /** Remove expired or corrupt entries. Schedule this periodically for file caches. */
    public function gc(): int
    {
        $files = $this->files();
        if ($files === false) {
            return 0;
        }

        $deleted = 0;
        foreach ($files as $path => $temporary) {
            if (!$temporary && !$this->stale($path)) {
                continue;
            }

            // A writer may have refreshed the entry or published its temporary file
            // while we waited. Any temporary file still present under the lock is abandoned.
            $removed = $this->withLock(function () use ($path, $temporary): bool {
                $stale = $temporary ? $this->exists($path) : $this->stale($path);
                return $stale && $this->remove($path);
            });
            if ($removed) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function publish(string $path, string $payload, ?int $seconds): bool
    {
        // A temporary file in the pool directory keeps rename() atomic. 'x' never reuses one.
        try {
            $temporary = $this->cacheDirectory . '/.solo-cache-' . bin2hex(random_bytes(8)) . '.tmp';
        } catch (RandomException $exception) {
            return $this->fail('Failed to name a temporary cache file', $exception);
        }
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            return $this->fail('Failed to create a temporary cache file: ' . $temporary);
        }

        $published = false;
        try {
            $header = FileHeader::encode($seconds, strlen($payload));
            if (
                !@chmod($temporary, 0600)
                || @fwrite($handle, $header) !== strlen($header)
                || @fwrite($handle, $payload) !== strlen($payload)
                || !@fclose($handle)
            ) {
                return $this->fail('Failed to write cache file: ' . $temporary);
            }

            $published = @rename($temporary, $path);
            return $published ? true : $this->fail('Failed to replace cache file: ' . $path);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (!$published) {
                @unlink($temporary);
            }
        }
    }

    private function path(string $key): string
    {
        return $this->cacheDirectory . '/solo-' . hash('sha256', $key) . '.cache';
    }

    /** @return resource|false|null The open entry, false after a failure in ErrorMode::Fail, or null if missing. */
    private function open(string $path): mixed
    {
        $handle = @fopen($path, 'rb');
        if ($handle !== false) {
            return $handle;
        }

        if ($this->exists($path)) {
            // A writer may have published the file after the first open missed.
            $handle = @fopen($path, 'rb');
            if ($handle !== false) {
                return $handle;
            }
            if ($this->exists($path)) {
                return $this->fail('Failed to read cache file: ' . $path);
            }
        }

        clearstatcache(true, $this->cacheDirectory);
        if (
            !is_dir($this->cacheDirectory)
            || (PHP_OS_FAMILY !== 'Windows' && !is_executable($this->cacheDirectory))
        ) {
            return $this->fail('Cannot access cache directory: ' . $this->cacheDirectory);
        }

        return null;
    }

    /**
     * @param resource $handle
     * @return int|null|false Payload size, null for a stale entry or false for a read error.
     */
    private function liveLength($handle, string $path): int|null|false
    {
        $stat = @fstat($handle);
        // On Unix fopen() can succeed even when the entry path is a directory.
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return $this->fail('Cache path is not a readable file: ' . $path);
        }

        $line = @fgets($handle, FileHeader::MAX_BYTES + 1);
        if ($line === false && $stat['size'] > 0) {
            return $this->fail('Failed to read cache header: ' . $path);
        }

        return $line === false ? null : FileHeader::liveLength($line, $stat['size']);
    }

    /**
     * Whether an entry is expired or damaged, judged by its header and size alone.
     *
     * @phpstan-impure Another process can replace the entry between checks.
     */
    private function stale(string $path): bool
    {
        $handle = $this->open($path);
        if (!is_resource($handle)) {
            return false;
        }

        try {
            return $this->liveLength($handle, $path) === null;
        } finally {
            fclose($handle);
        }
    }

    private function remove(string $path): bool
    {
        if (@unlink($path) || !$this->exists($path)) {
            return true;
        }

        return $this->fail('Failed to remove cache file: ' . $path);
    }

    /** @phpstan-impure Another process can replace the file between reads. */
    private function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    /** @return iterable<string, bool>|false */
    private function files(): iterable|false
    {
        try {
            $directory = new DirectoryIterator($this->cacheDirectory);
        } catch (UnexpectedValueException $exception) {
            return $this->fail('Failed to list cache directory: ' . $this->cacheDirectory, $exception);
        }

        return $this->ownedFiles($directory);
    }

    /** @return iterable<string, bool> Each path maps to true for temporary files and false for entries. */
    private function ownedFiles(DirectoryIterator $directory): iterable
    {
        $pattern = '/\A(?:' . self::ENTRY . '|' . self::TEMPORARY . ')\z/';
        foreach ($directory as $file) {
            $name = $file->getFilename();
            if (preg_match($pattern, $name) === 1 && $file->isFile()) {
                yield $file->getPathname() => str_starts_with($name, '.');
            }
        }
    }

    /**
     * The lock file is permanent: removing it would allow concurrent processes to
     * lock different inodes. Reads use atomic snapshots and never remove entries.
     *
     * @param callable(): bool $operation
     */
    private function withLock(callable $operation): bool
    {
        $path = $this->cacheDirectory . '/.solo-cache.lock';
        $lock = @fopen($path, 'c+b');
        if ($lock === false) {
            return $this->fail('Failed to open cache lock: ' . $path);
        }

        try {
            $stat = fstat($lock);
            $private = $stat !== false && ($stat['mode'] & 0777) === 0600;
            if (!($private || @chmod($path, 0600)) || !flock($lock, LOCK_EX)) {
                return $this->fail('Failed to acquire cache lock: ' . $path);
            }

            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
