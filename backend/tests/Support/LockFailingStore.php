<?php

namespace Tests\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use RuntimeException;

/**
 * An array cache store whose locks cannot be taken, as a store that is down for the part of the cache the limiter
 * needs while the rest of a request still works (WP-85, `RequestLimiter` fails closed).
 */
final class LockFailingStore extends ArrayStore
{
    /** @param  string  $name */
    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        throw new RuntimeException('the store is down');
    }
}
