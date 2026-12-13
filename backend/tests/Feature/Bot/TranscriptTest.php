<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Identity\BotChatState;
use App\Enums\SourceDriver;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\AccessGrant;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\OwnerPhoneDenial;
use App\Models\Radar;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Identity\UserResolver;
use App\Services\Listings\AuthorKey;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Services\Telegram\PingProbe;
use App\Services\Telegram\WelcomeCounters;
use App\Services\Telegram\WelcomeCounts;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Database\Factories\RadarFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, conversation tests 3–7: the transcripts of `tests/Fixtures/Bot/transcripts/` run through the conversation
 * runner against toy handlers that exist only here — `/hello` (a catalogue text), `/menu` (a message with a radar
 * button and a toast button), `/radar` and the button `nw` (both marked `radar`), and `to` (a toast). A transcript
 * with `locales` runs once per locale. `setup` may block the user or set configuration values.
 *
 * WP-52's transcripts talk to the application's own handlers (`setup.registry: "app"`); `setup.welcome_counts`
 * stores fresh welcome numbers (`{active, new, driver}`), `setup.sticker` configures the welcome sticker with a cached
 * `file_id`, `setup.user_state` stores the user's chat state. The counters' refresh job never runs here. A step's
 * `after` checks the stored state once its calls are consumed: `chat_state` (the user's `bot_chat_state`),
 * `attributions` (how many rows the user has), `attribution` (columns of his latest row, `null` for none), `locale`
 * (his settings locale) and `menu` (the stored locale of his chat's command menu, `null` for the default scopes). A
 * step's `locale` renders its expectations, and those after it, in that locale (the user switched the bot's language;
 * his Telegram client keeps its own); `setup.config` sets configuration values, `setup.postgis` fixes the version
 * `/ping` reports (the database answering), `as` switches the user.
 *
 * WP-53's transcripts add `setup.media` (the listing photos on the test media host, `CardFixtures::media()`),
 * `setup.listing_refs` (rows of `listing_refs`, the targets of hide rules) and `setup.radars` (the user's radars by
 * filters, oldest first); the inputs `favourite` (saves a listing number as the user's favourite), `photos_gone` (flags
 * a listing's photos gone) and `card_source` (`legacy`: cards from a legacy-marked fixture); and the expectations
 * `sendPhoto` (a card with its cover: the caption's first line and the keyboard), `editMessageCaption` (the pressed
 * photo copy re-rendered), `editMessageReplyMarkup` with a keyboard, `sendVenue` and `sendMediaGroup`.
 *
 * WP-54 part A adds `setup.registry: "wizard"`: the radar wizard as `WizardHarness` installs it (its entries, the
 * six-city reference, the test-only end step). Part B adds `setup.registry: "review"` (the review as the end step, the
 * chat required, the starter on, the `radar_saved` sticker cached) and `setup.listings` (`{week, starter, relax?}`: the
 * flow every draft gets, how many stub listings match, their previews from the same items, and the relax options of
 * every flow answer — `{code, label, rate, count, filters}`, the filters normalised for a radar; the review offers an
 * option only while its filters differ from the draft); the three deal branches run from `/new` to the tip's answer.
 *
 * WP-55 part A adds `subs`, `radar-card`, `found-poll` and `radar-edit` over the application's handlers
 * (`setup.radars`); the input `press_on` presses a button of an earlier message of the bot (the card under a poll).
 *
 * WP-56 adds `settings`, `owner-verify` and `owner-remove` over the application's handlers; a `sendMessage` may expect a
 * reply keyboard (`reply_keyboard`: rows of labels, or `remove`), a label may be `{selected: label}`, a keyboard row
 * `@languages_selected` (the panel's language row), a text part `{i: part}` and a parameter `{language: true}`.
 */

final class TranscriptHello implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage(BotText::get('common.unknown_command', [], $ctx->locale))];
    }
}

final class TranscriptMenu implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage('menu', InlineKeyboard::make()
            ->callback(BotText::plain('radar.open_list', [], $ctx->locale), 'k1:nw')
            ->callback('Toast', 'k1:to'))];
    }
}

final class TranscriptRadar implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        throw new LogicException('A radar handler ran while radars are off.');
    }
}

final class TranscriptButtons implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return $p->args === [];
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        if ($p->action === 'nw') {
            throw new LogicException('A radar button ran while radars are off.');
        }

        return [new Toast(BotText::plain('toasts.saved', [], $ctx->locale))];
    }
}

/** The database probe of `/ping` with a fixed PostGIS version (`setup.postgis`), whatever database the run uses. */
final class TranscriptPingProbe extends PingProbe
{
    public function __construct(private readonly ?string $version) {}

    public function database(): bool
    {
        return true;
    }

    public function postgisVersion(): ?string
    {
        return $this->version;
    }
}

/** @return array<string, array{0: string, 1: string}> every transcript in each of its locales */
function botTranscripts(): array
{
    $cases = [];

    foreach (glob(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/*.json') ?: [] as $path) {
        $transcript = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        foreach ($transcript['locales'] ?? [$transcript['locale']] as $locale) {
            $cases[$transcript['name'].' ('.$locale.')'] = [$path, $locale];
        }
    }

    return $cases;
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'radar.creation_enabled' => true]);
    $this->freezeTime();
    Bus::fake([RefreshWelcomeCounters::class]);
    app()->instance(HandlerRegistry::class, (new HandlerRegistry)
        ->command('hello', TranscriptHello::class)
        ->command('menu', TranscriptMenu::class)
        ->command('radar', TranscriptRadar::class, radar: true)
        ->callback('nw', TranscriptButtons::class, radar: true)
        ->callback('to', TranscriptButtons::class));
});

it('has the transcripts of WP-51 … WP-57 and WP-88 in the format of the specification', function (): void {
    $names = array_map(fn (string $path): string => basename($path, '.json'), glob(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/*.json') ?: []);

    expect($names)->toEqualCanonicalizing([
        'stale-callback', 'first-contact-locale', 'rate-limit', 'blocked-user', 'radar-soon',
        'start', 'start-payloads', 'handoff', 'interim', 'reachability', 'language', 'app', 'help', 'ping',
        'out-of-scope', 'fav', 'card', 'card-phone', 'card-map-photos', 'card-favourite-rented', 'card-realtor',
        'card-hide-similar', 'native-card', 'wizard-area', 'wizard-rent-long', 'wizard-rent-daily', 'wizard-sale',
        'wizard-amount', 'wizard-review', 'wizard-save', 'starter-tip',
        'subs', 'radar-card', 'found-poll', 'radar-edit',
        'settings', 'owner-verify', 'owner-remove', 'privacy', 'privacy-delete',
        'push', 'digest', 'digest-morning', 'card-withdrawn',
        'owner-phone-set', 'owner-phone-not-own', 'owner-phone-not-uz', 'owner-phone-rejected',
        'owner-phone-old-client', 'owner-phone-closed', 'owner-new',
        'request-new', 'request-give', 'request-decline-reason', 'request-undo', 'request-late', 'request-closed',
        'request-given-seeker', 'soft-refusal', 'flat-let', 'request-expired',
        'moderation-hold', 'moderation-held-review', 'moderation-edited',
    ]);

    foreach (botTranscripts() as [$path]) {
        $transcript = json_decode((string) file_get_contents($path), true);
        expect($transcript)->toHaveKeys(['name', 'covers', 'oracle', 'user', 'locale', 'steps'])
            ->and($transcript['covers'])->toHaveKeys(['handlers', 'buttons', 'texts'])
            ->and($transcript['oracle'])->toBeIn(['audit', 'spec']);
    }
});

it('runs the transcript', function (string $path, string $locale): void {
    $transcript = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    config($transcript['setup']['config'] ?? []);

    if (($transcript['setup']['registry'] ?? null) === 'app') {
        app()->forgetInstance(HandlerRegistry::class);
    }

    if (($transcript['setup']['registry'] ?? null) === 'wizard') {
        WizardHarness::install();
    }

    if (($transcript['setup']['registry'] ?? null) === 'review') {
        WizardHarness::installReview();
        CardFixtures::media();
        config(['radar.require_chat' => true, 'radar.starter_enabled' => true, 'telegram.assets.stickers.radar_saved' => ['set' => 'HomiTestSet', 'index' => 1]]);
        Cache::forever('bot:asset:'.app(TelegramBotIdentity::class)->id().':radar_saved', 'radar-sticker-file');
    }

    if (is_array($listings = $transcript['setup']['listings'] ?? null)) {
        $source = FakeListingSource::bind();
        $week = (int) $listings['week'];
        $relax = array_map(static fn (array $option): FlowOption => new FlowOption($option['code'], $option['label'], $option['rate'], $option['count'], app(SearchFiltersNormaliser::class)->normalise($option['filters'], forRadar: true)), $listings['relax'] ?? []);
        $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate($week, 7, $relax);
        $source->withItems($listings['starter'] === 0 ? [] : array_fill_keys(range(100001, 100000 + (int) $listings['starter']), []));
        $source->previewsFromItems = true;
    }

    if (is_array($counts = $transcript['setup']['welcome_counts'] ?? null)) {
        app(WelcomeCounters::class)->put(new WelcomeCounts($counts['active'], $counts['new'], SourceDriver::from($counts['driver']), now()->toImmutable()));
    }

    if (($transcript['setup']['sticker'] ?? false) === true) {
        config(['telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 0]]);
        Cache::forever('bot:asset:'.app(TelegramBotIdentity::class)->id().':welcome', 'welcome-sticker-file');
    }

    if (($transcript['setup']['media'] ?? false) === true) {
        CardFixtures::media();
    }

    if (array_key_exists('postgis', $transcript['setup'] ?? [])) {
        app()->instance(PingProbe::class, new TranscriptPingProbe($transcript['setup']['postgis']));
    }

    if (is_string($state = $transcript['setup']['user_state'] ?? null)) {
        app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $locale, false, false)
            ->forceFill(['bot_chat_state' => BotChatState::from($state)])->save();
    }

    foreach ($transcript['setup']['listing_refs'] ?? [] as $ref) {
        ListingRef::factory()->create($ref);
    }

    if (is_array($radars = $transcript['setup']['radars'] ?? null)) {
        $owner = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $locale, false, false);

        foreach ($radars as $offset => $filters) {
            Radar::factory()->create(['user_id' => $owner->id, 'created_at' => now()->subDays(count($radars) - $offset), ...Radar::filterAttributes(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$filters]))]);
        }
    }

    if (($transcript['setup']['blocked'] ?? false) === true) {
        $user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $locale, false, false);
        AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);
    }

    if (is_string($window = $transcript['setup']['owner_phone_window'] ?? null)) {
        config(['contacts.author_key_secret' => str_repeat('w', 32)]);
        $user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $locale, false, false);
        OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);

        if ($window === 'denied') {
            OwnerPhoneDenial::factory()->create(['phone_author_key' => AuthorKey::forPhone('+998000000081')?->key]);
        }
    }

    $conversation = conversation($transcript['user'], $locale);

    // A press first makes no user since WP-56 (S13): a transcript that opens with one starts from a known user.
    if (in_array(array_key_first($transcript['steps'][0]['in'] ?? []), ['press', 'press_data'], true)) {
        $conversation->known();
    }

    foreach ($transcript['steps'] as $step) {
        foreach (range(1, $step['repeat'] ?? 1) as $ignored) {
            runTranscriptStep($conversation, $step);
        }

        assertTranscriptState(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $step['after'] ?? []);
    }

    $conversation->expectNothing();
})->with(botTranscripts());

/** @param  array{in: array<string, mixed>, out?: list<array<string, mixed>>, locale?: string}  $step */
function runTranscriptStep(Conversation $conversation, array $step): void
{
    expect($step['in'])->toHaveCount(1);
    $method = Str::camel((string) array_key_first($step['in']));
    $argument = $step['in'][array_key_first($step['in'])];
    $arguments = match (true) {
        $argument === null => [],
        is_array($argument) => $argument,
        default => [$argument],
    };

    $conversation->{$method}(...$arguments);

    if (is_string($step['locale'] ?? null)) {
        $conversation->expectLocale($step['locale']);
    }

    foreach ($step['out'] ?? [] as $out) {
        $conversation->expectCall($out);
    }

    $conversation->expectNothing();
}

/** @param  array{chat_state?: string, attributions?: int, attribution?: array<string, mixed>|null, locale?: string, menu?: string|null}  $after */
function assertTranscriptState(int $telegramUserId, array $after): void
{
    if ($after === []) {
        return;
    }

    $user = User::query()->where('telegram_user_id', $telegramUserId)->first();

    if (array_key_exists('chat_state', $after)) {
        expect($user?->bot_chat_state?->value)->toBe($after['chat_state']);
    }

    if (array_key_exists('locale', $after)) {
        expect($user === null ? null : app(SettingsService::class)->get($user)->locale->value)->toBe($after['locale']);
    }

    if (array_key_exists('menu', $after)) {
        expect($user?->bot_commands_locale)->toBe($after['menu']);
    }

    if (array_key_exists('attributions', $after)) {
        expect($user?->attributions()->count() ?? 0)->toBe($after['attributions']);
    }

    if (array_key_exists('attribution', $after)) {
        $latest = $user?->attributions()->orderByDesc('id')->first();
        $expected = $after['attribution'];
        $actual = $latest === null || $expected === null ? null : array_map(fn (string $column): mixed => $latest->getAttributes()[$column] ?? null, array_combine(array_keys($expected), array_keys($expected)));
        expect($latest === null ? null : $actual ?? [])->toBe($expected);
    }
}
