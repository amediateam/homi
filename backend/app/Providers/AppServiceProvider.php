<?php

namespace App\Providers;

use App\Http\Controllers\Pages\CallPageController;
use App\Http\DashboardAccess;
use App\Http\OpenApi\ApiErrorSchema;
use App\Http\OpenApi\RelativeServer;
use App\Models\User;
use App\Services\Access\RateLimits;
use App\Services\Analytics\PostHogClient;
use App\Services\Delivery\Contracts\DeliveredSet;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\TelegramRadarSender;
use App\Services\Identity\TelegramInitDataVerifier;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\PostgisPlaceLookup;
use App\Services\Personal\VoteDetectors;
use App\Services\Privacy\Contracts\PersonEraser;
use App\Services\Privacy\NotConfiguredPersonEraser;
use App\Services\Privacy\PostHogPersonEraser;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\Metrics\ArrayBotMetrics;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\RedisBotMetrics;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Updates\UpdateRedactor;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Laravel\Pennant\Feature;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // GD is the image driver (app.uz convention); Imagick is also installed if ever needed.
        $this->app->singleton(ImageManager::class, fn (): ImageManager => new ImageManager(new GdDriver));

        // One instance, so `RecordSourceFlagChange` sees that `votes:detector` is writing (WP-44).
        $this->app->singleton(VoteDetectors::class);

        // The starter of WP-45 asks the delivered set of WP-46.
        $this->app->bind(DeliveredSet::class, DeliveryLedger::class);

        // The radar outbox (WP-46) and its paced sender (WP-57).
        $this->app->bind(RadarOutbox::class, DatabaseRadarOutbox::class);
        $this->app->bind(RadarSender::class, TelegramRadarSender::class);

        // City and district from HOMI's boundaries in PostGIS (WP-84, DEC-79); the Feature suites bind a fake.
        $this->app->bind(PlaceLookup::class, PostgisPlaceLookup::class);

        // The PostHog person deletion of an erasure (WP-47), chosen on each resolution from the keys of the moment.
        $this->app->bind(PersonEraser::class, fn (Application $app): PersonEraser => $app->make(PostHogClient::class)->canDelete()
            ? $app->make(PostHogPersonEraser::class)
            : new NotConfiguredPersonEraser);

        // The update ledger (WP-50): the contact hash with the pepper of the moment (a blank or short pepper throws, so no
        // update is stored without it). The redactor reads it only when it redacts an update to store, never when it is
        // built, so a malformed body or an ignored type is answered without the pepper. The processor, the bot's router,
        // is bound by `TelegramServiceProvider` (WP-51); `NullUpdateProcessor` stays for the tests.
        $this->app->bind(PhoneHmac::class, fn (): PhoneHmac => PhoneHmac::fromConfig());
        $this->app->bind(UpdateRedactor::class, fn (): UpdateRedactor => new UpdateRedactor);

        // The bot metrics (WP-50): one instance per application, so the array driver of the tests keeps what was counted.
        $this->app->singleton(BotMetrics::class, fn (Application $app): BotMetrics => $app->make(Repository::class)->get('telegram.metrics.driver') === 'array'
            ? new ArrayBotMetrics
            : new RedisBotMetrics);

        // The Bot API methods of the bot (WP-50). It holds no token: the client reads it from the configuration at each call.
        $this->app->singleton(TelegramBot::class, fn (): TelegramBot => TelegramBot::fromConfig());

        // Built on each resolution, so the token and the window are read from the configuration of the moment.
        $this->app->bind(TelegramInitDataVerifier::class, fn (Application $app): TelegramInitDataVerifier => new TelegramInitDataVerifier(
            self::configString($app, 'telegram.bot.token'),
            $app->make(Repository::class)->integer('telegram.initdata.max_age', 3600),
        ));
    }

    /** A string value of the configuration, or `''` when it is missing or not a string (an unset env key is null). */
    private static function configString(Application $app, string $key): string
    {
        $value = $app->make(Repository::class)->get($key);

        return is_string($value) ? $value : '';
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        TelegramBotIdentity::validateSupport();
        $this->configureDefaults();
        $this->refuseForbiddenPostHogProject();
        $this->configureRateLimiting();
        $this->configureApiDocs();
        $this->configureVoteDetectors();
    }

    /**
     * Each environment has its own PostHog project (DEC-47): the application refuses to boot when the configured
     * `analytics.posthog.project_id` is one of `analytics.posthog.forbidden_project_ids.<environment>` (staging, local
     * and testing name the production project's id there), compared as trimmed strings. Fail closed: a list that is
     * not a list of ids also refuses the boot. A blank project id sends nothing and passes.
     *
     * @throws LogicException
     */
    public function refuseForbiddenPostHogProject(): void
    {
        $project = Config::get('analytics.posthog.project_id');
        $project = is_string($project) || is_int($project) ? trim((string) $project) : '';
        $lists = Config::get('analytics.posthog.forbidden_project_ids', []);
        $forbidden = is_array($lists) ? ($lists[$this->app->environment()] ?? []) : null;

        if (! is_array($forbidden) || array_filter($forbidden, fn (mixed $id): bool => ! is_string($id) && ! is_int($id)) !== []) {
            throw new LogicException('analytics.posthog.forbidden_project_ids must list project ids per environment.');
        }

        if ($project !== '' && in_array($project, array_map(fn (string|int $id): string => trim((string) $id), $forbidden), true)) {
            throw new LogicException('POSTHOG_PROJECT_ID names a PostHog project this environment must not use.');
        }
    }

    /**
     * The kill switches of HOMI's vote detectors (WP-44, SEC-REQ-045): on until `votes:detector` stores `false` in
     * Pennant's global scope; while no value is stored — never switched, or purged — the latest value of their audit
     * rows, else on (`VoteDetectors::defaultValue()`), so `pennant:purge` never turns a detector back on.
     */
    protected function configureVoteDetectors(): void
    {
        Feature::define(VoteDetectors::RENTED, fn (): bool => VoteDetectors::defaultValue(VoteDetectors::RENTED));
        Feature::define(VoteDetectors::REALTOR, fn (): bool => VoteDetectors::defaultValue(VoteDetectors::REALTOR));
    }

    /**
     * `/docs/api` (Scramble): open locally; elsewhere behind the same nginx basic auth as Horizon and Telescope.
     * nginx sets the user only in the `/telescope` and `/horizon` locations today, so the docs answer 403 on staging
     * and production until the production track adds `/docs/api` there.
     */
    protected function configureApiDocs(): void
    {
        Gate::define('viewApiDocs', fn (?User $user = null): bool => DashboardAccess::allows(request()));

        Scramble::configure()
            ->withDocumentTransformers([ApiErrorSchema::class, RelativeServer::class])
            ->withOperationTransformers(static function (Operation $operation, RouteInfo $route): void {
                if (! $route->route->named('api.v1.landing.*')) {
                    return;
                }

                foreach ($operation->responses ?? [] as $response) {
                    if ($response instanceof OpenApiResponse && $response->code === 304) {
                        $response->content = [];
                    }
                }
            });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Named limiters (app.uz catalogue A5, adapted), attached per route in routes/api.php: every /api/v1 route carries
     * at least one. The `v1-*` limiters read their counts from `config/rate_limits.php` (WP-40, SEC-REQ-027) on every
     * request. The bearer routes count per actor (`actorKey()`, after authentication), the public ones per client
     * address. The daily cap on opening full cards is not a limiter: `CountListingOpens` counts only answered cards.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('v1-auth', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('auth.per_address'))->by((string) $request->ip()));
        // The no-access screen's report (WP-90): per address here, per user inside `NoAccessController`.
        RateLimiter::for('v1-no-access', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('no_access.per_address'))->by((string) $request->ip()));
        RateLimiter::for('v1-public', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('public.per_minute'))->by((string) $request->ip()));
        RateLimiter::for('v1-me', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('me.per_minute'))->by($this->actorKey($request)));
        RateLimiter::for('v1-reads', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('reads.per_minute'))->by($this->actorKey($request)));
        RateLimiter::for('v1-listing', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('listing.per_minute'))->by($this->actorKey($request)));
        RateLimiter::for('v1-contact', fn (Request $request): Limit => Limit::perHour(RateLimits::value('contact.per_hour'))->by($this->actorKey($request)));
        // `v1-translation` (`rate_limits.translation.per_hour`) is no route limiter: `TranslationService` counts only the
        // cache misses of a user (WP-43), and the route is read under `v1-reads`.
        RateLimiter::for('v1-share', fn (Request $request): Limit => Limit::perHour(RateLimits::value('share.per_hour'))->by($this->actorKey($request)));
        RateLimiter::for('v1-lists', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('lists.per_minute'))->by($this->actorKey($request)));
        RateLimiter::for('v1-reports', fn (Request $request): Limit => Limit::perDay(RateLimits::value('reports.per_day'))->by($this->actorKey($request)));
        // The bot counts its radar writes into the same bucket (`RadarWriteLimit`, WP-55): keep the name and the key.
        RateLimiter::for('v1-radars', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('radars.per_minute'))->by($this->actorKey($request)));
        // The native stubs send nothing, so their taps are not counted (WP-57 G22); erasure clears both buckets (G20).
        RateLimiter::for('v1-card-sample', fn (Request $request): Limit|array => Config::boolean('sources.native_stubs') ? Limit::none() : [
            Limit::perSecond(RateLimits::value('card_sample.per_30_seconds'), 30)->by($this->actorKey($request).'|short'),
            Limit::perDay(RateLimits::value('card_sample.per_day'))->by($this->actorKey($request).'|daily'),
        ]);
        RateLimiter::for('v1-media', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('media.per_minute'))->by($this->actorKey($request)));

        // Analytics events beyond the limit are dropped, not refused (KV-BE-010, API-034): the client never retries them.
        RateLimiter::for('v1-events', fn (Request $request): Limit => Limit::perMinute(RateLimits::value('events.per_minute'))
            ->by($this->actorKey($request))
            ->response(fn (): Response => response()->noContent()));

        RateLimiter::for('uploads', fn (Request $request): Limit => Limit::perMinute(30)->by($this->actorKey($request)));

        // The owner cabinet (WP-80, SEC-REQ-027): every owner write; publish and the phone request each, per route; the
        // place and demand lookups of the form.
        RateLimiter::for('owner-writes', fn (Request $request): Limit => Limit::perMinute(60)->by($this->actorKey($request)));
        RateLimiter::for('owner-publish', fn (Request $request): Limit => Limit::perHour(10)->by($this->actorKey($request).'|'.$request->route()?->getName()));
        RateLimiter::for('owner-place', fn (Request $request): Limit => Limit::perMinute(60)->by($this->actorKey($request)));
        RateLimiter::for('owner-demand', fn (Request $request): Limit => Limit::perMinute(30)->by($this->actorKey($request)));

        // Collector pushes: generous per token, still bounded (ADR-0009 §2).
        RateLimiter::for('intake', fn (Request $request): Limit => Limit::perMinute(600)->by($this->actorKey($request)));

        // HOMI's call page (WP-43): opened from the external browser without a session, so counted per address; the
        // excess gets the page's own `429`, with its headers.
        RateLimiter::for('call-page', fn (Request $request): Limit => Limit::perMinute(30)
            ->by((string) $request->ip())
            ->response(fn (Request $request, array $headers): Response => CallPageController::page('call.unavailable', 429, SourceContext::localeOf($request), headers: $headers)));

        // Telegram delivers from a handful of IPs; the limit only guards against floods. Keyed by bot and address
        // (WP-50, SEC-031), so a second bot of the same address has its own bucket; the bot id is the public part of
        // the token, read at each request.
        RateLimiter::for('telegram-webhook', function (Request $request): Limit {
            $bot = TelegramBotIdentity::forRequest($request);
            $prefix = $bot->isSupport() ? 'support|' : '';

            return Limit::perMinute(Config::integer($bot->webhookKey('rate_limit'), 3000))
                ->by($prefix.$bot->id().'|'.$request->ip());
        });
    }

    /**
     * Rate-limit key: `user:<internal id>` for a HOMI user (never a Telegram id, WP-40), the class and id of any other
     * authenticated model (a collector's `Source`, which is not Authenticatable and has no `getAuthIdentifier()`; users
     * and sources do not collide), else the client address.
     */
    private function actorKey(Request $request): string
    {
        $actor = $this->actor($request);

        return match (true) {
            $actor instanceof User => 'user:'.$actor->getKey(),
            $actor instanceof Model => $actor::class.':'.$actor->getKey(),
            default => (string) $request->ip(),
        };
    }

    /**
     * The authenticated model of the request: Sanctum signs in a HOMI user or a collector's `Source` (the media
     * routes), although the default guard's provider names only users; null for a guest.
     */
    private function actor(Request $request): ?Model
    {
        $actor = $request->user();

        return $actor instanceof Model ? $actor : null;
    }
}
