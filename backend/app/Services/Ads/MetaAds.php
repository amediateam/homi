<?php

namespace App\Services\Ads;

use App\Models\AdClick;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The switch and the settings of HOMI's Meta ads (`config/meta_ads.php`; WP-63, DEC-122, DEC-123).
 */
final class MetaAds
{
    /** The days the privacy texts promise: the longest a click is ever kept. */
    private const int MAX_RETENTION_DAYS = 7;

    /** The days a click may be linked to an account when the configuration holds no usable value. */
    private const int DEFAULT_LINK_DAYS = 1;

    /**
     * Whether clicks are recorded and events sent: the switch is on and both of Meta's keys are set. The switch on with
     * a key missing is off, with one warning per hour that names no value.
     */
    public function enabled(): bool
    {
        if (Config::get('meta_ads.enabled') !== true) {
            return false;
        }

        if (self::filled('pixel_id') && self::filled('access_token')) {
            return true;
        }

        if (Cache::add('ads:meta:incomplete-logged', true, 3600)) {
            Log::warning('ads.meta.incomplete: META_ADS_ENABLED is on without META_PIXEL_ID or META_CAPI_ACCESS_TOKEN; Meta ads stay off.');
        }

        return false;
    }

    /**
     * Whether the privacy texts name the ads: while they are on, and after the switch is turned off for as long as HOMI
     * holds a click (at most the retention and an hour).
     */
    public function disclosed(): bool
    {
        return $this->enabled() || AdClick::query()->exists();
    }

    /** Whether the code is one of HOMI's campaigns. */
    public function isCampaign(string $code): bool
    {
        return preg_match('/^[a-z0-9_]{1,32}$/D', $code) === 1 && in_array($code, Config::array('meta_ads.campaigns', []), true);
    }

    /** How many days a click is kept: seven, never more than the privacy texts promise. */
    public function retentionDays(): int
    {
        $days = Config::get('meta_ads.retention_days');

        return is_int($days) && $days >= 1 && $days <= self::MAX_RETENTION_DAYS ? $days : self::MAX_RETENTION_DAYS;
    }

    /** How many days after a click a start of the bot may link it to an account: never longer than it is kept. */
    public function linkDays(): int
    {
        $days = Config::get('meta_ads.link_days');

        return is_int($days) && $days >= 1 ? min($days, $this->retentionDays()) : self::DEFAULT_LINK_DAYS;
    }

    private static function filled(string $key): bool
    {
        $value = Config::get("meta_ads.{$key}");

        return is_string($value) && trim($value) !== '';
    }
}
