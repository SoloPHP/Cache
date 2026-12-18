<?php

declare(strict_types=1);

namespace Solo\Cache\Internal;

/** @internal The on-disk header is "<expiry> <payload bytes>\n". An expiry of 0 means none. */
final class FileHeader
{
    /** Two 19-digit numbers, a space and a newline. */
    private const int MAX_BYTES = 40;

    public static function encode(?int $seconds, int $length): string
    {
        $now = time();
        $expires = $seconds === null ? 0 : $now + min($seconds, PHP_INT_MAX - $now);

        return $expires . ' ' . $length . "\n";
    }

    /**
     * Leaves the handle at the payload. Expired, malformed and truncated entries all count as stale.
     *
     * @param resource $handle
     * @return int|null|false Payload size, null for a stale entry or false for a read error.
     */
    public static function read($handle, int $size): int|null|false
    {
        $line = @fgets($handle, self::MAX_BYTES + 1);
        if ($line === false) {
            return $size > 0 ? false : null;
        }

        if (preg_match('/\A(\d{1,19}) (\d{1,19})\n\z/', $line, $match) !== 1) {
            return null;
        }

        $expires = (int) $match[1];
        $length = (int) $match[2];

        if (($expires !== 0 && $expires <= time()) || $length !== $size - strlen($line)) {
            return null;
        }

        return $length;
    }
}
