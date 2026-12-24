<?php

namespace App\Console\Commands\Perf;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Telescope\Telescope;

/**
 * Measures one read method of the v1 API (WP-70, the budgets of `docs/testing/performance.md`): a burst of requests per
 * concurrency, with p50, p95 and maximum of the `2xx` answers and the count of every status. The limiters of the API
 * count these requests like any other, so a burst above the limit of its method also shows `429`; those fast answers
 * are counted and stay out of the times.
 *
 * It never runs against production: not from a production environment, and only at a host that is known not to be one
 * (`allowsHost()`); any other host counts as production, an address of the server included. Redirects are not followed,
 * so the bearer token reaches that host only. The token comes from an environment variable named by `--token-env`, never
 * from an argument, and must be an API token of HOMI, so naming another secret by mistake sends nothing.
 */
#[Signature('perf:burst
    {method : The GET method under /api/v1, for example "me" or "listings/count"}
    {--base-url= : The origin of the API (default: app.url)}
    {--requests=200 : Requests per concurrency, 1 to 1000}
    {--concurrency=1,10 : Concurrencies to measure one after another, comma-separated, each 1 to 50}
    {--token-env= : The name of the environment variable that holds the bearer token}')]
#[Description('Measure the response times of one GET method of the v1 API on a local or staging host')]
class Burst extends Command
{
    /** @var array<string, array<string, string>> the methods that need no token, with their query */
    private const array PUBLIC_METHODS = [
        'cities' => [],
        'landing/live' => [],
        'landing/pins' => [],
        'reference' => [],
    ];

    /**
     * The methods behind a bearer token, with their query. The listing card is left out: each answer counts towards the
     * caller's daily cap on opened cards.
     *
     * @var array<string, array<string, string>>
     */
    private const array BEARER_METHODS = [
        'favorites' => [],
        'hidden' => [],
        'history' => [],
        'listings' => self::SEARCH,
        'listings/count' => self::SEARCH,
        'listings/flow' => self::SEARCH,
        'listings/map' => self::SEARCH,
        'listings/new' => self::SEARCH + ['since' => '0'],
        'me' => [],
        'owner/demand' => ['city' => 'tashkent'],
        'owner/listings' => [],
        'owner/place' => ['lat' => '41.31115', 'lon' => '69.27951'],
        'radars' => [],
        'settings' => [],
    ];

    private const array SEARCH = ['city' => 'tashkent', 'deal' => 'rent_long'];

    /** @var list<string> the hosts that are not production; each stands for its subdomains too */
    private const array HOSTS = ['homi.loc', 'localhost', 'staging.homi.uz'];

    /** @var list<string> */
    private const array LOOPBACK = ['127.0.0.1', '[::1]'];

    public function handle(): int
    {
        try {
            $method = $this->methodName();
            $url = $this->origin().'/api/v1/'.$method;
            $token = $this->token($method);
            $requests = self::whole($this->option('requests'), 1000, '--requests');
            $concurrencies = array_map(
                static fn (string $part): int => self::whole($part, 50, '--concurrency'),
                explode(',', self::text($this->option('concurrency'))),
            );
        } catch (InvalidArgumentException $refusal) {
            $this->components->error($refusal->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        $measured = true;
        $complete = true;

        foreach ($concurrencies as $concurrency) {
            ['times' => $times, 'statuses' => $statuses] = $this->burst($url, $method, $token, $requests, $concurrency);
            $measured = $measured && $times !== [];
            $complete = $complete && count($times) === $requests;
            $rows[] = [
                $concurrency,
                $requests,
                self::percentile($times, 50),
                self::percentile($times, 95),
                self::percentile($times, 100),
                implode(', ', array_map(static fn (string|int $status, int $count): string => "{$status}: {$count}", array_keys($statuses), $statuses)),
            ];
        }

        $this->line("GET {$url}");
        $this->table(['Concurrency', 'Requests', 'p50, ms', 'p95, ms', 'Max, ms', 'Answers by status'], $rows);

        if (! $measured) {
            $this->components->error('A burst got no 2xx answer, so it measured nothing.');

            return self::FAILURE;
        }

        if (! $complete) {
            $this->components->warn('Not every request got a 2xx answer: the times cover the 2xx answers only. 429 is the limiter of the method.');
        }

        return self::SUCCESS;
    }

    /**
     * One burst: the times of the `2xx` answers in milliseconds, ascending, and the count of every status. Bodies are
     * dropped as they arrive, and Telescope records none of the requests.
     *
     * @param  int<1, max>  $concurrency
     * @return array{times: list<float>, statuses: array<array-key, int>}
     */
    private function burst(string $url, string $method, #[\SensitiveParameter] ?string $token, int $requests, int $concurrency): array
    {
        $query = self::PUBLIC_METHODS[$method] ?? self::BEARER_METHODS[$method];
        $answers = [];

        Telescope::withoutRecording(function () use (&$answers, $url, $query, $token, $requests, $concurrency): void {
            $answers = Http::pool(function (Pool $pool) use ($url, $query, $token, $requests): void {
                for ($sent = 0; $sent < $requests; $sent++) {
                    $request = $pool->as((string) $sent)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(30)->sink('/dev/null');

                    if ($token !== null) {
                        $request->withToken($token);
                    }

                    $request->get($url, $query);
                }
            }, $concurrency);
        });

        $times = [];
        $statuses = [];

        foreach ($answers as $answer) {
            $status = $answer instanceof Response ? $answer->status() : 'no answer';
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;

            if ($answer instanceof Response && $answer->successful()) {
                $times[] = (float) ($answer->handlerStats()['total_time'] ?? 0) * 1000;
            }
        }

        sort($times);
        ksort($statuses);

        return ['times' => $times, 'statuses' => $statuses];
    }

    private function methodName(): string
    {
        $method = trim(self::text($this->argument('method')), '/');
        $methods = [...array_keys(self::PUBLIC_METHODS), ...array_keys(self::BEARER_METHODS)];

        if (! in_array($method, $methods, true)) {
            sort($methods);

            throw new InvalidArgumentException('Unknown method. One of: '.implode(', ', $methods).'.');
        }

        return $method;
    }

    /** The origin to measure; a refusal when this environment or the host is, or may be, production. */
    private function origin(): string
    {
        if (app()->isProduction()) {
            throw new InvalidArgumentException('perf:burst does not run in the production environment.');
        }

        $base = self::text($this->option('base-url'));
        $parts = parse_url($base === '' ? Config::string('app.url') : $base);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower(rtrim($parts['host'] ?? '', '.')) : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('The base URL must be an http(s) origin, for example https://api.homi.loc.');
        }

        if ($scheme === 'http' && ! self::isLocal($host)) {
            throw new InvalidArgumentException('Plain http would send the token in clear text: use https for every host but the local ones.');
        }

        if (! self::allowsHost($host)) {
            throw new InvalidArgumentException('The host is, or may be, a production host. Allowed: '.implode(', ', self::HOSTS).' and their subdomains, and the loopback.');
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function isLocal(string $host): bool
    {
        return in_array($host, [...self::LOOPBACK, 'localhost', 'homi.loc'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.homi.loc');
    }

    private static function allowsHost(string $host): bool
    {
        return in_array($host, self::LOOPBACK, true)
            || preg_match('/^[a-z0-9.-]+$/D', $host) === 1 && array_any(self::HOSTS, static fn (string $allowed): bool => $host === $allowed || str_ends_with($host, '.'.$allowed));
    }

    private function token(string $method): ?string
    {
        if (array_key_exists($method, self::PUBLIC_METHODS)) {
            return null;
        }

        $name = self::text($this->option('token-env'));

        if ($name === '') {
            throw new InvalidArgumentException("The method {$method} needs --token-env, the name of the variable that holds the bearer token.");
        }

        $token = getenv($name);

        if (! is_string($token) || preg_match('/^\d+\|[A-Za-z0-9_]{40,}$/D', $token) !== 1) {
            throw new InvalidArgumentException('The variable named by --token-env is not set or holds no API token of HOMI.');
        }

        return $token;
    }

    /** @return int<1, max> */
    private static function whole(mixed $value, int $max, string $option): int
    {
        $number = filter_var(trim(self::text($value)), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        return $number === false ? throw new InvalidArgumentException("{$option} takes whole numbers from 1 to {$max}.") : $number;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * The nearest-rank percentile of ascending times, in whole milliseconds; `-` without any.
     *
     * @param  list<float>  $times
     */
    private static function percentile(array $times, int $percent): string
    {
        return $times === [] ? '-' : (string) (int) round($times[(int) ceil(count($times) * $percent / 100) - 1]);
    }
}
