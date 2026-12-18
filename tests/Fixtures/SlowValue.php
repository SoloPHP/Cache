<?php

declare(strict_types=1);

namespace Solo\Cache\Tests\Fixtures;

final class SlowValue
{
    public int $serializedAt;

    public function __serialize(): array
    {
        // Headers count whole seconds, so wait until just after the next one starts.
        time_sleep_until(time() + 1.05);
        $this->serializedAt = time();

        return [];
    }
}
