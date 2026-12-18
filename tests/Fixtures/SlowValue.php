<?php

declare(strict_types=1);

namespace Solo\Cache\Tests\Fixtures;

final class SlowValue
{
    public int $serializedAt;

    public function __serialize(): array
    {
        sleep(1);
        $this->serializedAt = time();

        return [];
    }
}
