<?php

namespace Tests\Support\Bot;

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
use LogicException;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\UpdateFactory;

/**
 * The JSON transcript runner of WP-51 … WP-56 (and WP-57, WP-88, WP-89), shared by strict transcript replay
 * (`TranscriptTest`) and the sweeps (`BotLocaleSweepTest`, `RadarSwitchSweepTest`).
 *
 * Transcript format (`tests/Fixtures/Bot/transcripts/*.json`):
 * - `name`: transcript name; `covers`: `{handlers, buttons, texts}` audit ids exercised by the transcript's assertions
 *   (checked by `BotCoverageTest`); `oracle`: `audit` (observed legacy behaviour) or `spec` (closed by specification);
 *   `user`: starting actor (`A`, `B`, …); `locale`: default locale; `locales`: optional list of locales to replay
 *   (defaults to `[locale]`).
 * - `setup`: optional fixture configuration applied before step 1 — `config` (config overrides), `registry` (`app`,
 *   `wizard`, or `review`; omitted uses the minimal WP-51 test registry), `listings` (WP-54 flow estimate and starter
 *   items), `welcome_counts`, `sticker`, `postgis`, `user_state` (WP-52), `media`, `listing_refs` (WP-53), `radars`
 *   (WP-55), `blocked` (WP-56), and `owner_phone_window` (`open` or `denied`, WP-88).
 * - `steps`: ordered list of exchanges:
 *   - `in`: single-key `{<snake_case method>: <arg|args|null>}` dispatched onto `Conversation` (a transcript whose
 *     first step opens with `press` or `press_data` starts from a known user, WP-56 S13);
 *   - `repeat`: optional repeat count; `locale`: optional expected locale change after the input;
 *   - `sweep`: optional `{<locale>: {in?, locale?, ...}}` step overrides applied only by `BotLocaleSweepTest` when an
 *     input (such as a language button) differs in another locale;
 *   - `out`: ordered list of expected Bot API calls consumed by `Conversation::expectCall()` (`call`, `text`,
 *     `text_contains`, `caption_contains`, `caption_excludes`, `keyboard`, `reply_keyboard`, `show_alert`, `sticker`,
 *     `emoji`, `count`). Text matchers accept a catalogue key (`bot.*`), audit id (`TXT-BOT-*`), literal,
 *     `[key, params]`, `{selected: label}`, `{by_locale: {ru, uz, en}}` (a literal per locale for copy composed
 *     outside a single catalogue key, such as a radar title), or `{parts: [...]}` with `{b}`, `{i}`, `{language}`,
 *     `{number}`, `{city_names}`, `{key}`;
 *   - `after`: optional post-step state assertions (`chat_state`, `locale`, `menu`, `attributions`, `attribution`).
 */
final class Transcript
{
    /** @return list<string> */
    public static function paths(): array
    {
        return glob(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/*.json') ?: [];
    }

    /** @return array<string, mixed> */
    public static function read(string $path): array
    {
        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>|null  $locales
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cases(?array $locales = null): array
    {
        $cases = [];

        foreach (self::paths() as $path) {
            $transcript = self::read($path);

            foreach ($locales ?? $transcript['locales'] ?? [$transcript['locale']] as $locale) {
                $cases[$transcript['name'].' ('.$locale.')'] = [$path, $locale];
            }
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $transcript */
    public static function start(array $transcript, string $locale, ?bool $radarEnabled = null): Conversation
    {
        config(['brand.bot_username' => 'homi_test_bot', 'radar.creation_enabled' => true]);
        Bus::fake([RefreshWelcomeCounters::class]);
        app()->instance(HandlerRegistry::class, (new HandlerRegistry)
            ->command('hello', TranscriptHello::class)
            ->command('menu', TranscriptMenu::class)
            ->command('radar', TranscriptRadar::class, radar: true)
            ->callback('nw', TranscriptButtons::class, radar: true)
            ->callback('to', TranscriptButtons::class));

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

        if ($radarEnabled !== null) {
            config(['radar.creation_enabled' => $radarEnabled]);
        }

        $conversation = conversation($transcript['user'], $locale);

        // A press first makes no user since WP-56 (S13): a transcript that opens with one starts from a known user.
        if (in_array(array_key_first($transcript['steps'][0]['in'] ?? []), ['press', 'press_data'], true)) {
            $conversation->known();
        }

        return $conversation;
    }

    /** @param  array<string, mixed>  $transcript */
    public static function replay(Conversation $conversation, array $transcript): void
    {
        foreach ($transcript['steps'] as $step) {
            foreach (range(1, $step['repeat'] ?? 1) as $ignored) {
                self::input($conversation, $step);
                self::expectOutput($conversation, $step);
            }

            self::assertState(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $step['after'] ?? []);
        }

        $conversation->expectNothing();
    }

    /** @param  array{in: array<string, mixed>, out?: list<array<string, mixed>>, locale?: string}  $step */
    public static function input(Conversation $conversation, array $step): void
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

    }

    /** @param  array<string, mixed>  $step */
    private static function expectOutput(Conversation $conversation, array $step): void
    {
        foreach ($step['out'] ?? [] as $out) {
            $conversation->expectCall($out);
        }

        $conversation->expectNothing();
    }

    /** @param  array{chat_state?: string, attributions?: int, attribution?: array<string, mixed>|null, locale?: string, menu?: string|null}  $after */
    private static function assertState(int $telegramUserId, array $after): void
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
}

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
