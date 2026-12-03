<?php

declare(strict_types=1);

namespace App\Service;

use App\Clock\Clock;
use DateInterval;
use DateTimeZone;
use PDO;

/**
 * Sliding-window limiter over rate_limit_hits.
 *
 * Known limitation: COUNT and INSERT are not atomic, so two concurrent
 * requests may both see limit-1 hits and both pass. Accepted for a cafe.
 */
final readonly class RateLimiter
{
    public function __construct(
        private PDO $pdo,
        private Clock $clock,
    ) {}

    /**
     * Records a hit and returns true if the bucket is under the limit;
     * returns false without recording anything otherwise.
     */
    public function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $windowStart = $now->sub(new DateInterval("PT{$windowSeconds}S"));

        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rate_limit_hits WHERE bucket = :bucket AND created_at >= :window_start',
        );
        $count->execute([
            'bucket' => $bucket,
            // Inclusive boundary: a hit made exactly $windowSeconds ago still counts.
            'window_start' => $windowStart->format('Y-m-d H:i:s'),
        ]);

        // Rejected attempts are not recorded, so hammering does not extend the block.
        if ((int) $count->fetchColumn() >= $limit) {
            return false;
        }

        $this->pdo->prepare(
            'INSERT INTO rate_limit_hits (bucket, created_at) VALUES (:bucket, :created_at)',
        )->execute([
            'bucket' => $bucket,
            'created_at' => $now->format('Y-m-d H:i:s'),
        ]);

        return true;
    }
}
