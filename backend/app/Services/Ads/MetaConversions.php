<?php

namespace App\Services\Ads;

use App\Jobs\Ads\SendMetaConversion;
use App\Models\AdClick;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

/**
 * Meta's Conversions API over Laravel's HTTP client (WP-63, DEC-49, DEC-122), from Meta's documentation read on
 * 2026-12-24 (`developers.facebook.com/documentation/ads-commerce/conversions-api`):
 *
 * - `POST https://graph.facebook.com/<version>/<pixel id>/events`, form-encoded as in Meta's example: `data` is a JSON
 *   list of one event, and the token a body field, so it is in no address.
 * - `event_time` is in seconds, the time inside `fbc` (`fb.1.<first seen>.<fbclid>`, never changed or hashed) in
 *   milliseconds. `action_source: chat` needs neither a page address nor a browser.
 * - An event that repeats an `event_id` with the same `event_name` is dropped by Meta, server events of a resent
 *   request included, so a retry counts once.
 *
 * An event says only what the privacy text says: the ad's tag, the address and the browser, with the technical
 * `event_id` — no Telegram id, no hashed identifier, no custom data. No call follows a redirect. Nothing here logs.
 */
final class MetaConversions
{
    /** The host of the Graph API, whose requests Telescope never keeps (`TelescopeServiceProvider`). */
    public const string HOST = 'graph.facebook.com';

    /** Queues the event of a click, after the commit of a surrounding transaction. */
    public function queue(AdClick $click, MetaEvent $event): void
    {
        SendMetaConversion::dispatch($click->id, $event)->afterCommit();
    }

    /** Sends the event that happened at the time; null when Meta could not be reached or did not answer in time. */
    public function send(AdClick $click, MetaEvent $event, CarbonImmutable $at): ?Response
    {
        $data = [[
            'event_name' => $event->value,
            'event_time' => $at->getTimestamp(),
            'event_id' => $click->event_key.'-'.$event->suffix(),
            'action_source' => 'chat',
            'user_data' => array_filter([
                'fbc' => 'fb.1.'.$click->clicked_at->getTimestampMs().'.'.$click->fbclid,
                'client_ip_address' => $click->ip,
                'client_user_agent' => $click->user_agent,
            ], fn (string $value): bool => $value !== ''),
        ]];

        try {
            return Http::asForm()
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(5)
                ->post('https://'.self::HOST.'/'.rawurlencode(self::setting('graph_version')).'/'.rawurlencode(self::setting('pixel_id')).'/events', array_filter([
                    'access_token' => self::setting('access_token'),
                    'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'test_event_code' => self::setting('test_event_code'),
                ], fn (string $value): bool => $value !== ''));
        } catch (ConnectionException) {
            return null;
        }
    }

    private static function setting(string $key): string
    {
        $value = Config::get("meta_ads.{$key}");

        return is_string($value) ? trim($value) : '';
    }
}
