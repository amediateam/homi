<?php

namespace App\Console\Commands\Launch;

use App\Enums\SourceDriver;
use App\Enums\Telegram\TelegramBotKey;
use App\Exceptions\Sources\SourceUnavailable;
use App\Features\LlmQueryParsing;
use App\Features\LlmVoiceQueries;
use App\Models\Source;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\NullRadarSender;
use App\Services\Intake\IntakeSignals;
use App\Services\Owner\BoundaryCoverage;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceRule;
use App\Services\Sources\SourceRuleStore;
use App\Services\Sources\SourceSelector;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Support\Brand;
use App\Support\MapTiles;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Pennant\Feature;
use stdClass;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * The machine-checkable lines of the launch checklist (WP-71, `docs/launch/checklist.md`), one row per check with `ok`
 * or `FAIL`. It exits 1 on any failure. It reads the reference through its source, calls the Bot API and updates the
 * gauges of `telegram:health`. It pings the legacy API only when a reference or listing feature names `legacy` in the
 * default for this environment or a stored rule, or when such a rule cannot be read.
 *
 * | #  | Check                 | Passes when                                                                              |
 * | -- | --------------------- | ---------------------------------------------------------------------------------------- |
 * | 1  | source flags          | no feature answers from a stub, no stored rule names one, stubs are not allowed          |
 * | 2  | driver binding        | `sources:check` passes                                                                   |
 * | 3  | legacy API            | no reference or listing feature needs the legacy API, or `legacy:ping` passes             |
 * | 4  | radar switches        | the four switches are on and a real sender is bound                                      |
 * | 5  | bot interim list      | `bot.interim_commands` is empty; WP-58 removed the key, which is the same                |
 * | 6  | bot profile           | `telegram:profile diff` finds no change, for the support bot too when it is configured   |
 * | 7  | webhook               | `telegram:health` passes and Telegram had no delivery error within the last hour         |
 * | 8  | scheduler and queues  | a heartbeat younger than 5 minutes, no job failed within the last hour, every supervisor |
 * |    |                       | of `config/horizon.php` for this environment runs                                        |
 * | 9  | secrets               | `security:check` passes                                                                  |
 * | 10 | safety switches       | sending is not paused, broadcasts are off, a configured language model has its name for  |
 * |    |                       | the privacy text; the row prints the state, the providers and the models                 |
 * | 11 | bot behaviour flags   | every `bot.devNNN` flag is off and `bot.hide_rules.scope` is `radar`, but for the flags  |
 * |    |                       | the go record approves, named with `--approved`                                          |
 * | 12 | owner cabinet         | OWNER_CABINET_ENABLED and OWNER_LISTINGS_PUBLIC are on, the country and every city of    |
 * |    |                       | the reference have a boundary; the row prints codes only                                 |
 * | 13 | access gate           | ACCESS_MODE is `open`, ACCESS_PAUSED is off, ACCESS_MAX_SEATS is not 0; a limit of seats |
 * |    |                       | is printed as a state                                                                    |
 * | 14 | support contact       | TELEGRAM_SUPPORT_USERNAME is a Telegram username; whether HOMI's own map file is set is  |
 * |    |                       | a state, never a failure (without it the Mini App draws the OpenStreetMap raster)        |
 * | 15 | listing intake        | a collector with a valid token pushed within the last 3 hours, no event failed, photos   |
 * |    |                       | have an allowed host, repeats are joined, the feed has channel listings; the row prints  |
 * |    |                       | how many (WP-111)                                                                        |
 *
 * The output holds names and states only, never a value of a setting, a user id or the text of an exception. The flags
 * of the two frontends are constants of their builds: a person reads them at the deployed commit.
 */
#[Signature('launch:check
    {--approved=* : A bot.devNNN flag that docs/launch/go-record.md approves to be on; repeat it for more}')]
#[Description('Check the machine-checkable lines of the launch checklist (prints names and states only)')]
class LaunchCheck extends Command
{
    /** How old the scheduler's last heartbeat may be, in seconds. */
    private const int HEARTBEAT_SECONDS = 300;

    /** How far back a failed job or a delivery error of Telegram counts, in seconds. */
    private const int RECENT_SECONDS = 3600;

    /** How long a collector may be silent, in seconds: the threshold of the alert `HomiIntakeSilent`. */
    private const int PUSH_SECONDS = 10_800;

    private const string HIDE_RULES_SCOPE = 'radar';

    public function handle(SourceRuleStore $rules): int
    {
        $approved = $this->approvedFlags();

        if ($approved === null) {
            return self::INVALID;
        }

        $checks = [
            'source flags' => $this->sourceFlags(...),
            'driver binding' => fn (): array => $this->passes('sources:check'),
            'legacy API' => fn (): array => $rules->usesLegacyApi()
                ? $this->passes('legacy:ping')
                : [[], ['no reference or listing feature names legacy']],
            'radar switches' => $this->radarSwitches(...),
            'bot interim list' => $this->interimList(...),
            'bot profile' => $this->botProfile(...),
            'webhook' => $this->webhook(...),
            'scheduler and queues' => $this->schedulerAndQueues(...),
            'secrets' => fn (): array => $this->passes('security:check'),
            'safety switches' => $this->safetySwitches(...),
            'bot behaviour flags' => fn (): array => $this->behaviourFlags($approved),
            'owner cabinet' => $this->ownerCabinet(...),
            'access gate' => $this->accessGate(...),
            'support contact' => $this->supportContact(...),
            'listing intake' => $this->listingIntake(...),
        ];

        $rows = [];
        $failed = 0;

        foreach ($checks as $name => $check) {
            [$problems, $state] = self::outcome($check);
            $failed += $problems === [] ? 0 : 1;
            $rows[] = [count($rows) + 1, $name, $problems === [] ? 'ok' : 'FAIL', implode("\n", [...$problems, ...$state])];
        }

        $this->line('Environment: '.app()->environment().', '.now()->utc()->format('Y-m-d H:i').' UTC');
        $this->table(['#', 'Check', 'Result', 'Detail'], $rows);

        if ($failed > 0) {
            $this->components->error("{$failed} of ".count($rows).' launch checks failed.');

            return self::FAILURE;
        }

        $this->components->info('All '.count($rows).' launch checks passed.');

        return self::SUCCESS;
    }

    /**
     * The flags the go record approves, or null with an error printed for a name that is no flag.
     *
     * @return list<string>|null
     */
    private function approvedFlags(): ?array
    {
        $approved = array_values(array_unique(array_map(strval(...), (array) $this->option('approved'))));

        if (array_diff($approved, array_keys(self::flags())) !== []) {
            $this->components->error('--approved takes the name of a bot.devNNN flag of config/bot.php.');

            return null;
        }

        return $approved;
    }

    /**
     * Runs one check. A check that breaks is a failed one: its row names the class of the exception and where it was
     * thrown, never its text, which can hold a query, an address or a token.
     *
     * @param  callable(): array{0: list<string>, 1: list<string>}  $check
     * @return array{0: list<string>, 1: list<string>} problems, state
     */
    private static function outcome(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return [['the check broke: '.class_basename($e).' at '.basename($e->getFile()).':'.$e->getLine()], []];
        }
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function passes(string $command): array
    {
        return [$this->callSilently($command) === self::SUCCESS ? [] : ["{$command} fails, run it for the reason"], []];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function sourceFlags(): array
    {
        $config = app(SourceConfig::class);
        $problems = [];

        if ($config->allowStub()) {
            $problems[] = 'SOURCES_ALLOW_STUB is not false';
        }

        if ($config->nativeStubs()) {
            $problems[] = 'SOURCES_NATIVE_STUBS is on';
        }

        foreach ($config->features() as $feature) {
            foreach (self::stubProblems($feature) as $problem) {
                $problems[] = "{$feature}: {$problem}";
            }
        }

        return [$problems, []];
    }

    /**
     * What makes a feature answer from a stub: its driver for HOMI itself and for a sample user, who stands for every
     * user no rule names, and the parts of its stored rule, which name the others.
     *
     * @return list<string>
     */
    private static function stubProblems(string $feature): array
    {
        $selector = app(SourceSelector::class);
        $sample = (new User)->forceFill(['id' => 1]);
        $problems = [];

        try {
            foreach ([null, $sample] as $user) {
                if ($selector->driverFor($feature, $user) === SourceDriver::Stub) {
                    $problems['driver'] = 'answers from a stub';
                }
            }
        } catch (SourceUnavailable) {
            $problems['driver'] = 'has no usable driver';
        }

        try {
            $rule = SourceRule::fromStored(app(SourceRuleStore::class)->stored($feature));

            if (in_array(SourceDriver::Stub->value, [$rule->everyone, $rule->shareDriver, ...$rule->users], true)) {
                $problems[] = 'its stored rule names a stub';
            }
        } catch (InvalidArgumentException) {
            $problems[] = 'its stored rule is malformed';
        }

        return array_values($problems);
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function radarSwitches(): array
    {
        $switches = [
            'RADAR_CREATION_ENABLED' => 'radar.creation_enabled',
            'RADAR_MATCHING_ENABLED' => 'radar.matching_enabled',
            'RADAR_STARTER_ENABLED' => 'radar.starter_enabled',
            'RADAR_REQUIRE_CHAT' => 'radar.require_chat',
        ];
        $problems = [];

        foreach ($switches as $setting => $config) {
            if (Config::get($config) !== true) {
                $problems[] = "{$setting} is off";
            }
        }

        if (self::sender() instanceof NullRadarSender) {
            $problems[] = 'no radar sender is bound';
        }

        return [$problems, []];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function interimList(): array
    {
        return [in_array(Config::get('bot.interim_commands'), [null, []], true) ? [] : ['bot.interim_commands is not empty'], []];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function botProfile(): array
    {
        $problems = [];

        foreach (self::configuredBots() as $bot) {
            if ($this->callSilently('telegram:profile', ['operation' => 'diff', '--bot' => $bot->value]) !== self::SUCCESS) {
                $problems[] = "telegram:profile diff --bot={$bot->value} fails, run it for the reason";
            }
        }

        return [$problems, []];
    }

    /**
     * `telegram:health` compares the last error with the one its previous run saw, and the scheduler runs it every five
     * minutes, so by itself it would let an error of ten minutes ago through: the age is checked here.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function webhook(): array
    {
        $problems = [];

        foreach (self::configuredBots() as $bot) {
            $output = new BufferedOutput;
            $exit = $this->runCommand('telegram:health', ['--bot' => $bot->value, '--json' => true], $output);
            $health = json_decode(trim($output->fetch()), true);
            $failed = is_array($health) && is_array($health['failed'] ?? null) ? array_filter($health['failed'], is_string(...)) : [];
            $age = is_array($health) ? ($health['last_error_age_seconds'] ?? null) : null;

            if ($exit !== self::SUCCESS) {
                $problems[] = "telegram:health --bot={$bot->value} fails".($failed === [] ? '' : ': '.implode(', ', $failed));
            }

            if (is_int($age) && $age >= 0 && $age < self::RECENT_SECONDS) {
                $problems[] = "the {$bot->value} bot had a delivery error within the last hour";
            }
        }

        return [$problems, []];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function schedulerAndQueues(): array
    {
        $problems = [];
        $beat = app(BotMetrics::class)->read('scheduler_heartbeat_timestamp')['_'] ?? null;

        if ($beat === null) {
            $problems[] = 'the scheduler has left no heartbeat';
        } elseif (now()->getTimestamp() - $beat >= self::HEARTBEAT_SECONDS) {
            $problems[] = 'the last heartbeat of the scheduler is older than 5 minutes';
        }

        $jobs = DB::connection(Config::get('queue.failed.database'))->table(Config::string('queue.failed.table'))
            ->where('failed_at', '>=', now()->subSeconds(self::RECENT_SECONDS))->count();

        if ($jobs > 0) {
            $problems[] = "{$jobs} jobs failed within the last hour";
        }

        $expected = self::expectedSupervisors();
        $missing = array_diff($expected, self::runningSupervisors());

        if ($expected === []) {
            $problems[] = 'config/horizon.php has no supervisor for this environment';
        } elseif ($missing !== []) {
            $problems[] = 'not running: '.implode(', ', $missing);
        }

        return [$problems, []];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function safetySwitches(): array
    {
        $problems = [];

        if (app(DeliveryPause::class)->isOn()) {
            $problems[] = 'delivery:pause is on';
        }

        if (Config::get('telegram.broadcast_enabled') !== false) {
            $problems[] = 'TELEGRAM_BROADCAST_ENABLED is on';
        }

        $text = self::name('ai.default');
        $voice = self::name('ai.default_for_transcription');

        if (($text !== null || $voice !== null) && self::name('brand.llm_vendor') === null) {
            $problems[] = 'a language model is configured and BRAND_LLM_VENDOR is empty';
        }

        return [$problems, [
            'query-parsing '.self::switchState(LlmQueryParsing::class).': '.self::model($text, 'ai.text_model'),
            'voice-queries '.self::switchState(LlmVoiceQueries::class).': '.self::model($voice, 'ai.transcription_model'),
        ]];
    }

    /**
     * @param  list<string>  $approved
     * @return array{0: list<string>, 1: list<string>}
     */
    private function behaviourFlags(array $approved): array
    {
        $on = array_keys(array_filter(self::flags(), static fn (mixed $value): bool => $value !== false));
        $problems = array_map(static fn (string $flag): string => "bot.{$flag} is on without an approval", array_values(array_diff($on, $approved)));

        if (Config::get('bot.hide_rules.scope') !== self::HIDE_RULES_SCOPE) {
            $problems[] = 'bot.hide_rules.scope is not '.self::HIDE_RULES_SCOPE;
        }

        return [$problems, array_map(static fn (string $flag): string => "bot.{$flag} is on, approved", array_values(array_intersect($on, $approved)))];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function ownerCabinet(): array
    {
        $coverage = app(BoundaryCoverage::class);
        $problems = [];

        if (Config::get('owner.enabled') !== true) {
            $problems[] = 'OWNER_CABINET_ENABLED is off';
        }

        if (Config::get('owner.public') !== true) {
            $problems[] = 'OWNER_LISTINGS_PUBLIC is off';
        }

        if (! $coverage->hasCountry()) {
            $problems[] = 'no country boundary is loaded, see geo:load-boundaries';
        }

        try {
            $cities = $coverage->missingCities($coverage->reference());
        } catch (SourceUnavailable) {
            return [[...$problems, 'the reference cannot be read, so its cities were not compared with the boundaries'], []];
        }

        if ($cities !== []) {
            $problems[] = 'cities without a boundary: '.implode(', ', $cities);
        }

        return [$problems, []];
    }

    /**
     * Whether a user nobody named gets in, by the rules of `AccessGate`.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function accessGate(): array
    {
        $gate = app(AccessGate::class);
        $seats = $gate->maxSeats();
        $left = $gate->seatsLeft();
        $problems = [];

        if ($gate->mode() !== 'open') {
            $problems[] = 'ACCESS_MODE is not open';
        }

        if ($gate->isPaused()) {
            $problems[] = 'ACCESS_PAUSED is on';
        }

        if ($seats === 0) {
            $problems[] = 'ACCESS_MAX_SEATS is 0 or not a whole number and admits nobody new';
        } elseif ($left === 0) {
            $problems[] = 'every seat of ACCESS_MAX_SEATS is taken and nobody new gets in';
        }

        return [$problems, $left === null || $left === 0 ? [] : ["ACCESS_MAX_SEATS limits how many users get in, seats left: {$left}"]];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function supportContact(): array
    {
        return [
            Brand::supportUrl() === null ? ['TELEGRAM_SUPPORT_USERNAME is not a Telegram username'] : [],
            [MapTiles::url() === null ? 'the map draws the OpenStreetMap raster, MAP_TILES_URL names no map file' : "the map draws HOMI's own map file"],
        ];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function listingIntake(): array
    {
        $problems = [];
        $sources = Source::query()->where('is_active', true)
            ->whereHas('tokens', fn (Builder $token) => $token->where(fn (Builder $end) => $end->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->orderBy('code')->get();

        if ($sources->isEmpty()) {
            $problems[] = 'no active collector has a valid token, see intake:token';
        }

        foreach ($sources as $source) {
            $last = IntakeSignals::lastPush($source);

            if ($last === null || $last->diffInSeconds(now()) > self::PUSH_SECONDS) {
                $problems[] = "{$source->code} pushed nothing within the last 3 hours";
            }
        }

        $failed = IntakeSignals::eventsFailed();
        $listings = IntakeSignals::listingsActive();

        if ($failed > 0) {
            $problems[] = "{$failed} intake events failed, see intake:status";
        }

        if (Config::array('photos.hosts') === []) {
            $problems[] = 'INTAKE_MEDIA_HOSTS is empty: no photo is copied';
        }

        if (Config::get('matching.enabled') !== true) {
            $problems[] = 'MATCHING_ENABLED is off';
        }

        if ($listings === 0) {
            $problems[] = 'the feed has no channel listing';
        }

        return [$problems, ["channel listings in the feed: {$listings}"]];
    }

    /** @return array<string, mixed> the `devNNN` flags of `config/bot.php` with their values */
    private static function flags(): array
    {
        return array_filter(Config::array('bot'), static fn (int|string $key): bool => preg_match('/^dev\d{3}$/D', (string) $key) === 1, ARRAY_FILTER_USE_KEY);
    }

    private static function sender(): RadarSender
    {
        return app(RadarSender::class);
    }

    /** @return list<TelegramBotKey> the main bot always, the support bot once it is configured */
    private static function configuredBots(): array
    {
        $support = TelegramBotIdentity::for(TelegramBotKey::Support)->isConfigured();

        return $support ? [TelegramBotKey::Main, TelegramBotKey::Support] : [TelegramBotKey::Main];
    }

    /** @return list<string> the supervisors Horizon starts for this environment, as `ProvisioningPlan::deploy()` picks them */
    private static function expectedSupervisors(): array
    {
        $environment = Config::get('horizon.env') ?? Config::get('app.env');
        $expected = [];

        /** @var iterable<string, SupervisorOptions> $supervisors */
        foreach (ProvisioningPlan::get('launch-check')->parsed as $name => $supervisors) {
            if (! Str::is($name, $environment)) {
                continue;
            }

            foreach ($supervisors as $supervisor => $options) {
                if ($options->maxProcesses > 0) {
                    $expected[] = $supervisor;
                }
            }

            break;
        }

        return $expected;
    }

    /** @return list<string> without the name of their master, which holds the host's */
    private static function runningSupervisors(): array
    {
        $running = array_filter(app(SupervisorRepository::class)->all(), static fn (stdClass $supervisor): bool => $supervisor->status === 'running');

        return array_values(array_map(static fn (stdClass $supervisor): string => Str::afterLast($supervisor->name, ':'), $running));
    }

    /** @param  class-string  $feature */
    private static function switchState(string $feature): string
    {
        return Feature::globally()->active($feature) ? 'on' : 'off';
    }

    private static function model(?string $provider, string $modelConfig): string
    {
        return $provider === null ? 'no provider' : $provider.', '.(self::name($modelConfig) ?? 'no model');
    }

    private static function name(string $config): ?string
    {
        $value = Config::get($config);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
