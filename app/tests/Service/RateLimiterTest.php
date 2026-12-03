<?php

declare(strict_types=1);

namespace Tests\Service;

use App\Service\RateLimiter;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\DatabaseTestCase;
use Tests\Support\FrozenClock;

final class RateLimiterTest extends DatabaseTestCase
{
    private const string BUCKET = 'order:table:1';
    private const int LIMIT = 5;
    private const int WINDOW = 600;

    private FrozenClock $clock;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FrozenClock(new DateTimeImmutable(self::FIXTURE_TIME, new DateTimeZone('UTC')));
        $this->limiter = new RateLimiter($this->pdo, $this->clock);
    }

    public function testFirstHitIsAllowed(): void
    {
        self::assertTrue($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));
    }

    public function testHitOverLimitWithinWindowIsRejected(): void
    {
        $this->exhaust(self::BUCKET, self::LIMIT, self::WINDOW);

        self::assertFalse($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));
    }

    public function testHitExactlyAtWindowEdgeIsStillRejected(): void
    {
        $this->exhaust(self::BUCKET, self::LIMIT, self::WINDOW);

        // Boundary is inclusive (created_at >= now - window): a hit made exactly
        // WINDOW seconds ago still counts.
        $this->clock->advance(self::WINDOW);
        self::assertFalse($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));

        $this->clock->advance(1);
        self::assertTrue($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));
    }

    public function testBucketsAreIndependent(): void
    {
        $this->exhaust(self::BUCKET, self::LIMIT, self::WINDOW);

        self::assertTrue($this->limiter->hit('order:table:2', self::LIMIT, self::WINDOW));
        self::assertFalse($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));
    }

    public function testRejectedHitIsNotRecorded(): void
    {
        $this->exhaust(self::BUCKET, self::LIMIT, self::WINDOW);

        self::assertFalse($this->limiter->hit(self::BUCKET, self::LIMIT, self::WINDOW));
        self::assertSame(self::LIMIT, $this->countRows('rate_limit_hits'));
    }

    public function testLimitAndWindowComeFromArguments(): void
    {
        // Values differ from 5/600 on purpose: hardcoded constants inside
        // hit() would fail here.
        $this->exhaust(self::BUCKET, 2, 60);
        self::assertFalse($this->limiter->hit(self::BUCKET, 2, 60));

        $this->clock->advance(61);
        self::assertTrue($this->limiter->hit(self::BUCKET, 2, 60));
    }

    private function exhaust(string $bucket, int $limit, int $windowSeconds): void
    {
        for ($i = 1; $i <= $limit; $i++) {
            self::assertTrue(
                $this->limiter->hit($bucket, $limit, $windowSeconds),
                "Hit #{$i} of {$limit} must be allowed",
            );
        }
    }
}
