<?php

namespace App\Providers;

use App\Http\Controllers\Pages\AdGoController;
use App\Http\Controllers\Pages\CallPageController;
use App\Http\Controllers\Webhooks\TelegramWebhookController;
use App\Http\DashboardAccess;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\TranscribeVoiceQuery;
use App\Models\AdClick;
use App\Models\User;
use App\Services\Ads\MetaConversions;
use App\Services\Owner\PersonalWrites;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Client\TelegramClient;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * The cache keys whose cache events and Redis commands are never kept (WP-42, WP-43), behind any cache prefix: a
     * translation (`<driver>:translation:…`), the encrypted contact entry and the cached card and preview of a legacy
     * listing (`legacy:v1:listings:{contact,card,preview}:…`), and a user's day of disclosures (`contact:<user
     * id>:<day>`).
     */
    /** The queued jobs and listeners of the owner cabinet and channel listings, by class name. */
    private const string CABINET_QUEUE_HANDLERS = '/^App\\\\(?:Jobs\\\\(?:Owner|Requests|Notices|Intake|Matching|Photos)|Listeners\\\\Notices)\\\\/';

    /** The models whose entries can expose sensitive listing or contact data (`FormatModel`: `<class>:<key>`). */
    private const string CABINET_MODELS = '/^App\\\\Models\\\\(?:OwnerListing|OwnerPhoneDenial|ContactRequest|ChannelListing|ChannelListingPhoto|ChannelPhoneDenial|ListingRef|IntakeEvent):/';

    /** Operator commands that can take or show sensitive listing or user data. */
    private const string OPERATOR_COMMANDS = '/^(?:owner:|requests:|intake:|user:find$|reports:list$)/D';

    /** The controllers of the owner cabinet and of the contact methods (`<class>` or `<class>@<method>`). */
    private const string CABINET_CONTROLLERS = '/^App\\\\Http\\\\Controllers\\\\Api\\\\V1\\\\(?:Owner\\\\|Listings\\\\ListingContact(?:Request)?Controller(?:@|$))/';

    private const string SENSITIVE_KEYS = '/[a-z]:translation:|legacy:v1:listings:(?:contact|card|preview):|legacy:landing:|contact:\d+:\d{4}-\d{2}-\d{2}|personal:realtor-author-keys|requests:(?:\d|response:)|bot:conv:|bot:wz:|bot:sb:|bot:fp:|tg:pace:|tg:pause_until:|tg:breaker:|delivery:paused|radar:deliver:|laravel_unique_job:\S*(?:DeliverRadarItems|SendBotNotice|EraseUserFromBot):|support:|ads-go:/';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        $isLocal = $this->app->environment('local');

        // Static, like the tag callback below: Telescope keeps every callback in a static list, and a closure bound to
        // the provider would keep its whole application alive — in the single-process test run, one per test.
        Telescope::filter(static function (IncomingEntry $entry) use ($isLocal): bool {
            if (self::isLegacyCall($entry) || self::isCallPage($entry) || self::isAdClick($entry) || self::isTelegramWebhook($entry) || self::isIntakePush($entry) || self::isBotApiCall($entry) || self::isPostHogCall($entry) || self::isSensitiveCache($entry) || self::isSensitiveRedisCommand($entry) || self::isCabinetEntry($entry) || self::isSensitiveTelegramJob($entry) || self::isTelegramIdQuery($entry) || self::isBroadcastCommand($entry) || self::containsSupportData($entry)) {
                return false;
            }

            return $isLocal ||
                   (bool) config('telescope.record_all') ||
                   $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * An outgoing request to the legacy API or landing (WP-41, WP-60): never kept. Response bodies can carry
     * phone numbers (the card and the contact of WP-42 and WP-43), and the watcher's `ignore_hosts` option does not
     * cover a failed connection, whose entry keeps the request's payload.
     */
    private static function isLegacyCall(IncomingEntry $entry): bool
    {
        if ($entry->type !== EntryType::CLIENT_REQUEST) {
            return false;
        }

        $uri = $entry->content['uri'] ?? null;
        $host = is_string($uri) ? parse_url($uri, PHP_URL_HOST) : null;

        if (! is_string($host)) {
            return false;
        }

        foreach (['legacy.base_url', 'legacy.landing.base_url'] as $origin) {
            $legacy = parse_url(config()->string($origin), PHP_URL_HOST);

            if (is_string($legacy) && strcasecmp($host, $legacy) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * An outgoing request to the Telegram Bot API (WP-43, `TelegramClient`): never kept, in any environment. Its address
     * holds the bot token (SEC-REQ-013), and its payload a Telegram user id and a listing's text. The host is the
     * client's own (`TelegramClient::host()`: trimmed and lower-cased), so both read the address one way.
     */
    private static function isBotApiCall(IncomingEntry $entry): bool
    {
        if ($entry->type !== EntryType::CLIENT_REQUEST) {
            return false;
        }

        $uri = $entry->content['uri'] ?? null;
        $api = TelegramClient::host();
        $host = is_string($uri) ? parse_url($uri, PHP_URL_HOST) : null;

        return is_string($host) && $api !== null && strtolower($host) === $api;
    }

    /**
     * An outgoing request to a PostHog host (WP-47, `analytics.posthog.host` and `api_host`): never kept, in any
     * environment. A capture or a person deletion carries a distinct id and event properties, and the watcher's
     * `ignore_hosts` (config/telescope.php) does not cover a failed request, whose entry keeps the payload.
     */
    private static function isPostHogCall(IncomingEntry $entry): bool
    {
        if ($entry->type !== EntryType::CLIENT_REQUEST) {
            return false;
        }

        $uri = $entry->content['uri'] ?? null;
        $host = is_string($uri) ? parse_url($uri, PHP_URL_HOST) : null;

        if (! is_string($host)) {
            return false;
        }

        foreach ([config('analytics.posthog.host'), config('analytics.posthog.api_host')] as $configured) {
            $configured = is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
            $posthog = $configured === null ? null : parse_url(str_contains($configured, '://') ? $configured : 'https://'.$configured, PHP_URL_HOST);

            if (is_string($posthog) && strtolower($posthog) === strtolower($host)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cache event on a translation, contact, listing card or day-of-disclosures key (`SENSITIVE_KEYS`): never kept,
     * in any environment, since the cache watcher keeps the key and the value read or written — a translated text, an
     * encrypted number, a card, or the user id and the listings a user asked a number for (SEC-REQ-047) — or on a
     * seeker's request times (`requests:<user id>`) or an owner's response minutes (`requests:response:<id>`, WP-85), or
     * on the bot's conversation of a user (`bot:conv:<bot id>:<user id>`, WP-51), or on a key of the radar wizard
     * (`bot:wz:…`, WP-54: a save's memo with the radar's conditions, the saved and saving marks of a user's review, the
     * flow cache, the tip's sending stamp), or on a key of the radar screens and the poll (`bot:sb:…`, `bot:fp:…`, WP-55:
     * a press's memo, the latest row per user and radar, a user's poll marks and open poll). Matched anywhere in the key: the Redis store joins the cache prefix and the
     * key without a separator (`homi-cache-bot:conv:…`).
     */
    private static function isSensitiveCache(IncomingEntry $entry): bool
    {
        $key = $entry->content['key'] ?? null;

        return $entry->type === EntryType::CACHE && is_string($key) && preg_match(self::SENSITIVE_KEYS, $key) === 1;
    }

    /**
     * A Redis command on a translation, contact or listing card key (`SENSITIVE_KEYS`): never kept, in any
     * environment, since the Redis watcher keeps the whole command, the value written included — a translated text,
     * an encrypted number, a card, the listings a user asked a number for or a bot conversation's Telegram id.
     */
    private static function isSensitiveRedisCommand(IncomingEntry $entry): bool
    {
        $command = $entry->content['command'] ?? null;

        return $entry->type === EntryType::REDIS && is_string($command) && preg_match(self::SENSITIVE_KEYS, $command) === 1;
    }

    /**
     * A request of HOMI's call page (WP-43, `GET /call/{token}`): never kept, in any environment. Its address holds the
     * call token, a credential for the author's number, and its answer shows that number (SEC-REQ-026, SEC-REQ-047).
     * Known by the controller that answered it (whatever spelling of the address reached it: the router decodes
     * `/call%2F<token>` to the page) and, for an address no route took, by its path: decoded once, its leading slashes
     * collapsed (`parse_url()` would read `//call/<token>` as a host), starting with `/call` in any case.
     */
    private static function isCallPage(IncomingEntry $entry): bool
    {
        if ($entry->type !== EntryType::REQUEST) {
            return false;
        }

        $action = $entry->content['controller_action'] ?? null;

        if (is_string($action) && ($action === CallPageController::class || str_starts_with($action, CallPageController::class.'@'))) {
            return true;
        }

        $uri = $entry->content['uri'] ?? null;

        if (! is_string($uri)) {
            return false;
        }

        $path = (string) preg_replace('#^/+#', '/', rawurldecode(explode('?', $uri, 2)[0]));

        return preg_match('#^/+call(/|$)#i', $path) === 1;
    }

    /**
     * An entry of a Meta ad's click (WP-63, DEC-122): never kept, in any environment, failed ones included. A request of
     * `GET /go/{code}`, whose address holds the ad's tag (`fbclid`) and whose answer the click's token, known by its
     * controller or by its path as `isCallPage()` reads it; an outgoing request to Meta, whose payload holds the token
     * of the Conversions API with the tag, the address and the browser; and a model entry of a click. Its queries are
     * dropped by `PersonalWrites::TABLES`, the counter of its address by `SENSITIVE_KEYS`.
     */
    private static function isAdClick(IncomingEntry $entry): bool
    {
        if ($entry->type === EntryType::MODEL) {
            return is_string($model = $entry->content['model'] ?? null) && str_starts_with(ltrim($model, '\\'), AdClick::class.':');
        }

        $uri = $entry->content['uri'] ?? null;

        if ($entry->type === EntryType::CLIENT_REQUEST) {
            $host = is_string($uri) ? parse_url($uri, PHP_URL_HOST) : null;

            return is_string($host) && strtolower($host) === MetaConversions::HOST;
        }

        if ($entry->type !== EntryType::REQUEST) {
            return false;
        }

        $action = $entry->content['controller_action'] ?? null;

        if (is_string($action) && ($action === AdGoController::class || str_starts_with($action, AdGoController::class.'@'))) {
            return true;
        }

        if (! is_string($uri)) {
            return false;
        }

        $path = (string) preg_replace('#^/+#', '/', rawurldecode(explode('?', $uri, 2)[0]));

        return preg_match('#^/+go(/|$)#i', $path) === 1;
    }

    /**
     * A request of the Telegram webhook (WP-50, security review M1): never kept, in any environment, failed ones
     * included. Its payload is the raw update — names, usernames, texts with phone numbers, keyboard addresses — and
     * the hidden parameters mask top-level keys only, so a webhook request answered 5xx (no ledger key, no pepper, a
     * failed insert) would otherwise be kept with all of it. Known by its controller or by its decoded path, as
     * `isCallPage()` reads it.
     */
    private static function isTelegramWebhook(IncomingEntry $entry): bool
    {
        if ($entry->type !== EntryType::REQUEST) {
            return false;
        }

        $action = $entry->content['controller_action'] ?? null;

        if (is_string($action) && ($action === TelegramWebhookController::class || str_starts_with($action, TelegramWebhookController::class.'@'))) {
            return true;
        }

        $uri = $entry->content['uri'] ?? null;

        if (! is_string($uri)) {
            return false;
        }

        $path = (string) preg_replace('#/{2,}#', '/', rawurldecode(explode('?', $uri, 2)[0]));

        return preg_match('#^/+telegram(/|$)#i', $path) === 1;
    }

    /**
     * A push of a collector (WP-102): never kept, in any environment. Its items hold the authors' phone numbers deep in
     * the body, where the hidden parameters do not reach.
     */
    private static function isIntakePush(IncomingEntry $entry): bool
    {
        $uri = $entry->type === EntryType::REQUEST ? ($entry->content['uri'] ?? null) : null;

        return is_string($uri) && preg_match('#^/+api/+v1/+intake(/|\?|$)#i', rawurldecode($uri)) === 1;
    }

    /**
     * An entry of the owner cabinet (WP-84, "Leak protections"; DEC-72, SEC-REQ-051): never kept, in any environment,
     * failed ones included. A request under `api/v1/owner` or `api/v1/listings/<number>/contact…` (the cabinet's
     * answers hold the owner's number and true point, the contact answers a number or a request's text), known by its
     * controller or by its path as `isCallPage()` reads it; a job of `App\Jobs\Owner`, `App\Jobs\Requests`,
     * `App\Jobs\Notices` or `App\Listeners\Notices`; a query whose SQL names a table of `PersonalWrites::TABLES`
     * (the watcher keeps the bindings); a model entry of an
     * owner listing or a contact request; a command of the operators (`owner:*`, `requests:*`), whose
     * `--reason` an operator types by hand, and the two that look up a user or the reports of users (`user:find`,
     * `reports:list`). An exception of the cabinet is still kept, mapped by `PersonalWrites`.
     */
    private static function isCabinetEntry(IncomingEntry $entry): bool
    {
        return match ($entry->type) {
            EntryType::REQUEST => self::isCabinetRequest($entry),
            EntryType::JOB => is_string($name = $entry->content['name'] ?? null) && preg_match(self::CABINET_QUEUE_HANDLERS, ltrim($name, '\\')) === 1,
            EntryType::QUERY => is_string($sql = $entry->content['sql'] ?? null) && PersonalWrites::names($sql),
            EntryType::MODEL => is_string($model = $entry->content['model'] ?? null) && preg_match(self::CABINET_MODELS, ltrim($model, '\\')) === 1,
            EntryType::COMMAND => is_string($command = $entry->content['command'] ?? null) && preg_match(self::OPERATOR_COMMANDS, $command) === 1,
            default => false,
        };
    }

    /**
     * Query jobs, digest edits and bot erasure carry user text or chat ids.
     */
    private static function isSensitiveTelegramJob(IncomingEntry $entry): bool
    {
        return $entry->type === EntryType::JOB && is_string($name = $entry->content['name'] ?? null)
            && in_array(ltrim($name, '\\'), [ParseUserQuery::class, TranscribeVoiceQuery::class, EditDigestWithdrawn::class, EraseUserFromBot::class], true);
    }

    /** The console watcher records options, including broadcast copy and the plaintext confirmation token. */
    private static function isBroadcastCommand(IncomingEntry $entry): bool
    {
        return $entry->type === EntryType::COMMAND && ($entry->content['command'] ?? null) === 'telegram:broadcast';
    }

    /**
     * A query, or an exception, that names `telegram_user_id` (WP-51, security review F6), a `chat_id` column or the
     * delivered-card log `bot_listing_messages` (WP-53, security review F6: a private chat's id is the user's Telegram
     * id): never kept, in any environment. The bot's router looks its actor up by the Telegram id on every update (and the sign-in on every
     * launch); the query watcher keeps the SQL with its bindings filled in, and a `QueryException`'s message holds the
     * same SQL, so either entry would hold the Telegram id. (The update job itself reports only
     * `UpdateProcessingFailed`, which carries a class and a line.) Queries on `radar_hide_rules` and `listing_votes` are
     * dropped too (WP-53 part B, security review F5): their bindings hold author keys (an `author` rule's target, the
     * key of an `agent` vote), which are personal data. So are queries on `owner_verifications` (WP-56, decision L5):
     * their bindings hold the keyed hash of a user's own number, which is kept in that table only. WP-88 also drops
     * statements for author keys, the phone deny list and advisory locks, which can bind a phone author key.
     * WP-57 also drops queries that bind rendered digest or broadcast copy, and the broadcast recipient queries.
     */
    private static function isTelegramIdQuery(IncomingEntry $entry): bool
    {
        $text = match ($entry->type) {
            EntryType::QUERY => $entry->content['sql'] ?? null,
            EntryType::EXCEPTION => $entry->content['message'] ?? null,
            default => null,
        };

        return is_string($text) && preg_match('/(?<![A-Za-z0-9_])(?:telegram_user_id|telegram_chat_id|operator_chat_id|chat_id|bot_listing_messages|bot_digest_snapshots|broadcasts|broadcast_recipients|radar_hide_rules|listing_votes|author_marks|blocked_authors|owner_verifications|author_key|owner_phone_denials|pg_advisory_xact_lock)(?![A-Za-z0-9_])/i', $text) === 1;
    }

    /** Drops entries that contain support credentials or support chat id column names. */
    private static function containsSupportData(IncomingEntry $entry): bool
    {
        $content = json_encode($entry->content, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) ?: '';

        if (preg_match('/(?<![A-Za-z0-9_])(?:telegram_chat_id|operator_chat_id)(?![A-Za-z0-9_])/i', $content) === 1) {
            return true;
        }

        $decoded = rawurldecode(rawurldecode($content));

        foreach (TelegramBotIdentity::SUPPORT_CREDENTIAL_KEYS as $key) {
            $credential = config($key);

            if (is_string($credential) && strlen(trim($credential)) >= 8 && stripos($decoded, trim($credential)) !== false) {
                return true;
            }
        }

        return false;
    }

    /** A request of the owner cabinet or of a contact method, by its controller or its decoded path. */
    private static function isCabinetRequest(IncomingEntry $entry): bool
    {
        $action = $entry->content['controller_action'] ?? null;

        if (is_string($action) && preg_match(self::CABINET_CONTROLLERS, ltrim($action, '\\')) === 1) {
            return true;
        }

        $uri = $entry->content['uri'] ?? null;

        if (! is_string($uri)) {
            return false;
        }

        $path = (string) preg_replace('#/{2,}#', '/', rawurldecode(explode('?', $uri, 2)[0]));

        return preg_match('#^/api/v1/(?:owner(?:/|$)|listings/[^/]*/contact)#i', $path) === 1;
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        // The legacy service key travels in a configurable header of an outgoing request (WP-41); Telescope's client
        // request watcher masks the request headers named here. In every environment, local included.
        Telescope::hideRequestHeaders([strtolower(config()->string('legacy.auth.header'))]);

        // The answer of `POST /listings/{number}/contact` (WP-43) is the one disclosure of an author's number, and its
        // `call_url` carries a call token: none of the three is kept, in every environment, local included.
        Telescope::hideResponseParameters(['data.phone', 'data.phone_display', 'data.call_url']);

        // The answer of `POST /listings/{number}/translation` (WP-43) is a translated text, which never reaches a log:
        // its `data.text` is not kept either, in every environment.
        Telescope::hideResponseParameters(['data.text']);

        if ($this->app->environment('local')) {
            return;
        }

        // The raw Telegram launch data of sign-in and of the request method (WP-80) is never kept, under either
        // spelling, nor the bearer token a sign-in answers (SEC-REQ-047). `authorization` is hidden by Telescope itself.
        Telescope::hideRequestParameters(['_token', 'init_data', 'initData']);

        // The owner's number, the true point and a request's texts (WP-84, WP-85) on every other route: the cabinet's
        // own routes are not kept at all (`isCabinetEntry()`).
        Telescope::hideRequestParameters(['phone', 'lat', 'lon', 'message', 'move_in']);
        Telescope::hideResponseParameters(['data.token']);

        // The parameters above are masked in the payload only, but a request entry also keeps its full address: the
        // same parameters are masked in its query string. A tag callback runs on every entry before the filters
        // decide; it adds no tag.
        Telescope::tag(static function (IncomingEntry $entry): array {
            if (is_string($entry->content['uri'] ?? null)) {
                $entry->content['uri'] = self::maskQuery($entry->content['uri'], Telescope::$hiddenRequestParameters);
            }

            return [];
        });

        Telescope::hideRequestHeaders([
            'cookie',
            'set-cookie',
            'x-csrf-token',
            'x-xsrf-token',
            'x-telegram-bot-api-secret-token',
        ]);
    }

    /**
     * The address with the value of every hidden parameter in its query string replaced by Telescope's mask. A pair
     * matches by the name PHP reads into the payload: decoded, cut before the first `[` (so `init_data[0]=…` is masked
     * too), with `.` and spaces read as `_` (so `init.data=…` is masked, as its payload key `init_data` is). Masking a
     * masked address changes nothing.
     *
     * @param  array<int, string>  $hidden
     */
    private static function maskQuery(string $uri, array $hidden): string
    {
        if (! str_contains($uri, '?')) {
            return $uri;
        }

        [$path, $query] = explode('?', $uri, 2);

        $pairs = array_map(function (string $pair) use ($hidden): string {
            $key = explode('=', $pair, 2)[0];
            $name = str_replace(['.', ' '], '_', explode('[', urldecode($key), 2)[0]);

            return in_array($name, $hidden, true) ? $key.'=********' : $pair;
        }, explode('&', $query));

        return $path.'?'.implode('&', $pairs);
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments. There are no
     * dashboard users in the database: nginx basic auth decides (DashboardAccess).
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', fn (?User $user = null): bool => DashboardAccess::allows(request()));
    }
}
