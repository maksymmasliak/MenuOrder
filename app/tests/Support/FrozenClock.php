<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Clock\Clock;
use DateInterval;
use DateTimeImmutable;

final class FrozenClock implements Clock
{
    public function __construct(
        private DateTimeImmutable $now,
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->add(new DateInterval("PT{$seconds}S"));
    }
}
