<?php

namespace Tests\Support\Telegram;

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * In-memory cache store whose `get()` returns numeric values as strings, matching Laravel's `RedisStore`
 * serialization behaviour for Y1 tests.
 */
final class StringNumbersArrayStore extends ArrayStore
{
    public static function install(): self
    {
        $store = new self;
        Cache::extend('redis-like', static fn () => Cache::repository($store));
        Config::set('cache.stores.redis-like', ['driver' => 'redis-like']);
        Config::set('cache.default', 'redis-like');
        Cache::forgetDriver('redis-like');

        return $store;
    }

    public function get($key): mixed
    {
        $value = parent::get($key);

        return is_int($value) || is_float($value) ? (string) $value : $value;
    }
}
