<?php

namespace App\Services\Listings\Native;

/**
 * The parts of a native card read beside its row (WP-86): the views of WP-84's stats (`opened`), the owner's listings in
 * the feed for `author.count`, and WP-85's response time.
 */
final readonly class NativeCardExtras
{
    public function __construct(
        public int $views,
        public int $authorCount,
        public ?int $responseMinutes,
    ) {}
}
