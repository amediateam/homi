<?php

use App\Enums\Deal;
use App\Enums\Delivery\CardOrigin;
use App\Enums\Personal\FoundAnswerType;
use App\Enums\Personal\FoundPlace;
use App\Enums\Personal\FoundTrigger;
use App\Enums\RadarMode;
use App\Enums\Telegram\StartPayloadKind;
use App\Services\Telegram\BotCommandList;
use App\Services\Telegram\LanguageSwitcher;
use App\Telegram\Rendering\RequestMessageRenderer;

/*
|--------------------------------------------------------------------------
| Product analytics (WP-40, WP-47)
|--------------------------------------------------------------------------
| - `client` is what `GET /api/v1/me` tells the Mini App's PostHog client under `analytics`, next to the user's own
|   `distinct_id` (`users.analytics_distinct_id`): whether it captures clicks by itself, whether it records the
|   session, and the share of sessions it records. No env keys. The privacy texts name no recording (WP-70): `replay`
|   goes on only together with a sentence on it in the bot's `/privacy` and on the landing's privacy page.
| - `events` is the catalogue of the action log `user_action_log` (WP-47): an event name, then each property it may
|   keep with its type — `int` (a JSON integer), `bool`, `enum` with its `values`, `string` with its `max` length in
|   characters. `App\Services\Analytics\ActionLogger` keeps only these; a name outside the catalogue stores nothing.
|   A dotted key names a property of a nested object (`error.kind` is `kind` of `error`). The 35 names a client may
|   send are the legacy vocabulary of `03` §3.3 that WP-11 took, the noisy radar's `narrow_step_shown` and
|   `narrow_step_skipped` (WP-65, no properties), the three `share_prompt_*` of the strip «Поделиться объявлением»
|   (WP-93) and the nine of the owner cabinet (WP-81 … WP-83, taken in by WP-94); their properties are the ones the Mini App sends
|   (`frontend/app/lib/analytics/events.ts`, `lib/errors/report.ts`, `lib/session/bootstrap.ts`), and the caps the
|   ones it cuts to (`lib/errors/sanitize.ts`, `lib/analytics/buildVersion.ts`). `app_error` never keeps
|   `error.message` or `error.source`: its row stores their fingerprint instead.
| - `server_only` names the events only the server writes: a client posting one gets `204` and nothing is stored,
|   and they are never forwarded to PostHog. `contact_disclosed` is written by `RecordContactDisclosure` for every
|   number HOMI gave out (DEC-52); `no_access` by `NoAccessController` (WP-90, DEC-118): the no-access screen's show
|   and each of its buttons, reported through the public `POST /no-access` by a user the gate refuses.
| - `forward_to_posthog` (`ANALYTICS_FORWARD_TO_POSTHOG`, off by default) also sends every stored client event to
|   the environment's own PostHog project (DEC-47) through `App\Services\Analytics\ServerEvents`.
| - `posthog`: `host` is the ingestion host (`https://eu.i.posthog.com`), `api_host` the private API's
|   (`https://eu.posthog.com`); the project key captures, the personal key (`phx_…`) deletes persons. Capture needs
|   `host` and `project_key`; deletion needs `api_host`, `project_id` and `personal_api_key`. Without them nothing is
|   sent. `forbidden_project_ids` lists, per environment, the project ids that environment must never use: the
|   application refuses to boot with one (`AppServiceProvider`). It is empty until the production track names the
|   production project's id here for `staging`, `local` and `testing`.
| A blank env value is the default, as if the key were absent.
*/

$value = static function (string $key, mixed $default): mixed {
    $raw = env($key);

    return $raw === null || (is_string($raw) && trim($raw) === '') ? $default : (is_string($raw) ? trim($raw) : $raw);
};

$string = static fn (int $max): array => ['type' => 'string', 'max' => $max];
$enum = static fn (string ...$values): array => ['type' => 'enum', 'values' => $values];
$int = ['type' => 'int'];
$bool = ['type' => 'bool'];

$yesNo = $enum('yes', 'no');
$radar = [
    'deal' => $enum(...array_column(Deal::cases(), 'value')),
    'mode' => $enum(...array_column(RadarMode::cases(), 'value')),
    'via' => $enum('wizard', 'query', 'subs', 'tip'),
];
$alert = ['kind' => $enum('instant', 'digest')];
$locale = $enum(...LanguageSwitcher::LOCALES);
$sharePrompt = ['listing_id' => $int, 'src' => $enum('fav', 'contact')];
$support = ['kind' => $enum('text', 'photo', 'document', 'voice', 'other')];
$botEvents = [
    'bot_started' => [
        'source' => $enum('none', ...array_column(StartPayloadKind::cases(), 'value')),
        'has_tag' => $yesNo,
        'has_visit' => $yesNo,
        'has_listing' => $yesNo,
    ],
    'bot_command' => ['command' => $enum(...[...BotCommandList::COMMANDS, 'unknown'])],
    'bot_callback' => [
        'action' => $enum('lg', 'nw', 'wz', 'sb', 'fp', 'tp', 'cd', 'rq', 'mo', 'ln', 'fl', 'st', 'nop', 'ow', 'pv'),
        'outcome' => $enum('ok', 'stale'),
    ],
    'bot_radar_created' => $radar,
    'bot_radar_updated' => $radar,
    'bot_radar_deleted' => $radar,
    'bot_radar_paused' => $radar,
    'bot_radar_resumed' => $radar,
    'bot_card_opened' => ['origin' => $enum(...array_column(CardOrigin::cases(), 'value'))],
    'bot_card_action' => [
        'op' => $enum('fav_on', 'fav_off', 'rented', 'rented_undo', 'agent', 'agent_undo', 'hide_channel', 'hide_district', 'hide_author', 'map', 'photos', 'phone'),
    ],
    'bot_alert_sent' => $alert,
    'bot_alert_blocked' => $alert,
    'bot_language_switched' => ['from' => $locale, 'to' => $locale],
    'bot_owner_verified' => ['outcome' => $enum('verified', 'refused')],
    'bot_owner_removed' => [],
    'bot_found_answered' => [
        'answer' => $enum(...array_column(FoundAnswerType::cases(), 'value')),
        'place' => $enum(...array_column(FoundPlace::cases(), 'value')),
        'trigger' => $enum(...array_column(FoundTrigger::cases(), 'value')),
    ],
    'bot_text_parsed' => ['understood' => $yesNo, 'kind' => $enum('text', 'voice')],
    'bot_request_answered' => ['answer' => $enum(...array_keys(RequestMessageRenderer::ACTIONS))],
    'bot_support_opened' => $support,
    'bot_support_message' => $support,
    'bot_support_answered' => $support,
];

return [
    'client' => [
        'autocapture' => true,
        'replay' => false,
        'replay_rate' => 0.0,
    ],

    'events' => [
        ...$botEvents,
        'app_launch' => [
            'entry' => $enum('link', 'news', 'menu', 'filter'),
            'source' => $enum('web'),
            'ms' => $int,
            'v' => $string(40),
            'sdk' => $enum('ready', 'absent', 'error', 'timeout'),
            'js' => $string(12),
            'platform' => $string(20),
            'tg' => $string(10),
        ],
        'app_opened' => [
            'entry' => $enum('link', 'news', 'menu', 'filter'),
            'listing_id' => $int,
            'ms' => $int,
        ],
        'app_error' => [
            'v' => $string(40),
            'error.kind' => $enum('boot', 'error', 'rejection', 'render'),
            'error.name' => $string(40),
            'error.stage' => $enum('boot', 'app'),
            'error.screen' => $string(40),
            'error.tg' => $string(10),
            'error.platform' => $string(20),
        ],
        'follow_prompt_shown' => [],
        'follow_prompt_expired' => [],
        'follow_prompt_closed' => [],
        'narrow_step_shown' => [],
        'narrow_step_skipped' => [],
        'return_prompt_shown' => ['n' => $int, 'custom' => $bool],
        'return_prompt_expired' => ['custom' => $bool],
        'return_prompt_closed' => ['custom' => $bool],
        'feed_radar_shown' => ['custom' => $bool],
        'feed_radar_closed' => ['custom' => $bool],
        'home_screen_offered' => [],
        'home_screen_added' => [],
        'home_screen_closed' => [],
        'chat_access_declined' => [],
        'chat_access_allowed' => [],
        'listing_shared' => ['listing_id' => $int, 'src' => $enum('header', 'fav', 'contact')],
        'share_prompt_shown' => $sharePrompt,
        'share_prompt_expired' => $sharePrompt,
        'share_prompt_closed' => $sharePrompt,
        'original_copied' => ['listing_id' => $int],
        'contact_write' => ['listing_id' => $int],
        'original_opened' => [
            'listing_id' => $int,
            'src' => $enum('button', 'video', 'sources', 'price_history', 'offers'),
        ],
        'contact_call' => [
            'listing_id' => $int,
            'via' => $enum('tel', 'browser'),
            'src' => $enum('text', 'author'),
        ],
        'owner_place_set' => ['source' => $enum('map', 'locate', 'manual')],
        'owner_place_autofill' => ['result' => $enum('applied', 'reverted')],
        'owner_mascot_tap' => [],
        'owner_attention' => ['what' => $enum('dot', 'coach', 'banner'), 'action' => $enum('shown', 'clicked')],
        'owner_limit_sheet' => ['where' => $enum('settings', 'mine')],
        'owner_hint_opened' => ['field' => $enum('photos', 'area_m2', 'floor', 'renovation', 'description')],
        'owner_entry' => ['src' => $enum('feed_end', 'empty', 'listing', 'greeting', 'news')],
        'landlord_share' => ['src' => $enum('homi', 'elsewhere'), 'to' => $enum('page', 'bot')],
        'owner_info_opened' => ['listing_id' => $int],
        'contact_disclosed' => ['listing_id' => $int],
        'no_access' => [
            'action' => $enum('shown', 'to_bot', 'back', 'post', 'support'),
            'reason' => $enum('private', 'invite', 'full', 'blocked', 'join', 'paused'),
            'source' => $string(64),
        ],
    ],

    'server_only' => ['contact_disclosed', 'no_access', ...array_keys($botEvents)],

    'forward_to_posthog' => filter_var($value('ANALYTICS_FORWARD_TO_POSTHOG', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,

    'posthog' => [
        'host' => $value('POSTHOG_HOST', ''),
        'api_host' => $value('POSTHOG_API_HOST', ''),
        'project_key' => $value('POSTHOG_PROJECT_KEY', ''),
        'project_id' => (string) $value('POSTHOG_PROJECT_ID', ''),
        'personal_api_key' => $value('POSTHOG_PERSONAL_API_KEY', ''),
        'timeout' => 5,
        'forbidden_project_ids' => [
            'staging' => [],
            'local' => [],
            'testing' => [],
        ],
    ],
];
