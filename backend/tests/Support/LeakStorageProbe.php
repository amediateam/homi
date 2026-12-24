<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A Redis connection for the `503` of the metrics endpoint (WP-70): `ping()` answers as scripted, `true` or a failure,
 * and the hashes are the ones given. It counts what was asked, so a test can tell a refusal before the reads from one
 * after them.
 */
final class LeakStorageProbe
{
    public int $pinged = 0;

    public int $reads = 0;

    /**
     * @param  list<bool>  $pings  the answers of the pings, in order; the last one repeats
     * @param  array<string, array<string, string>>  $hashes  by key, as `MetricLabels::key()` writes it
     */
    public function __construct(private readonly array $pings, private readonly array $hashes = []) {}

    public function ping(): bool
    {
        $answer = $this->pings[min($this->pinged, count($this->pings) - 1)];
        $this->pinged++;

        return $answer ? true : throw new RuntimeException('Connection refused');
    }

    /** @return array<string, string> */
    public function hgetall(string $key): array
    {
        $this->reads++;

        return $this->hashes[$key] ?? [];
    }
}
