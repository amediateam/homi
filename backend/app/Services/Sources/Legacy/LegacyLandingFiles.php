<?php

namespace App\Services\Sources\Legacy;

use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use LogicException;
use Throwable;

/**
 * Fetches the three public landing files, using conditional requests and a separate circuit breaker.
 *
 * @phpstan-type LandingFileEntry array{body: string, etag: ?string, last_modified: ?string, fetched_at: int, checked_at: int}
 */
final class LegacyLandingFiles
{
    public const string UNCONFIGURED_HOST = 'legacy-landing.invalid';

    public const array PATHS = [
        'live' => '/data/live.json',
        'pins:rent' => '/data/pins-rent.json',
        'pins:sale' => '/data/pins-sale.json',
    ];

    public function __construct(
        private readonly Factory $http,
        private readonly LegacyFakeServer $fake,
        private readonly LegacyBreaker $breaker,
    ) {}

    public function isConfigured(): bool
    {
        return Config::boolean('legacy.fake')
            || strcasecmp((string) parse_url(Config::string('legacy.landing.base_url'), PHP_URL_HOST), self::UNCONFIGURED_HOST) !== 0;
    }

    public static function refreshSeconds(): int
    {
        return 2 * (Config::integer('legacy.landing.timeout') + Config::integer('legacy.connect_timeout')) + 5;
    }

    /**
     * @param  LandingFileEntry|null  $stored
     * @return LandingFileEntry
     *
     * @throws SourceUnavailable|LegacyContractError
     */
    public function fetch(string $file, #[\SensitiveParameter] ?array $stored = null): array
    {
        $path = self::PATHS[$file] ?? throw new LogicException('Unknown legacy landing file.');

        if (! $this->isConfigured()) {
            throw new SourceUnavailable;
        }

        $headers = [];

        if (($stored['etag'] ?? null) !== null) {
            $headers['If-None-Match'] = $stored['etag'];
        }

        if (($stored['last_modified'] ?? null) !== null) {
            $headers['If-Modified-Since'] = $stored['last_modified'];
        }

        $probe = $this->breaker->admit();

        try {
            $response = $this->attempts($path, $headers);
        } catch (Throwable $error) {
            $probe?->release();

            throw $error;
        }

        if ($response === null || $response->serverError()) {
            $this->breaker->failed($probe);

            throw new SourceUnavailable;
        }

        $this->breaker->succeeded($probe);
        $checkedAt = now()->getTimestamp();

        if ($response->status() === 304) {
            if ($stored === null) {
                throw new LegacyContractError(basename($path), '304 without a stored body');
            }

            $stored['checked_at'] = $checkedAt;
            $stored['etag'] = $response->header('ETag') ?: $stored['etag'];

            return $stored;
        }

        if ($response->status() !== 200) {
            throw new SourceUnavailable;
        }

        if (! json_validate($response->body())) {
            throw new LegacyContractError(basename($path), 'invalid JSON');
        }

        return [
            'body' => $response->body(),
            'etag' => $response->header('ETag') ?: null,
            'last_modified' => $response->header('Last-Modified') ?: null,
            'fetched_at' => $checkedAt,
            'checked_at' => $checkedAt,
        ];
    }

    /** @param array<string, string> $headers */
    private function attempts(string $path, array $headers): ?Response
    {
        $origin = rtrim(Config::string('legacy.landing.base_url'), '/');
        $http = Config::boolean('legacy.fake') ? $this->fake->factory() : $this->http;
        $response = null;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = $http->acceptJson()
                    ->withHeaders($headers)
                    ->timeout(Config::integer('legacy.landing.timeout'))
                    ->connectTimeout(Config::integer('legacy.connect_timeout'))
                    ->withoutRedirecting()
                    ->get($origin.$path);
            } catch (ConnectionException) {
                $response = null;

                continue;
            }

            if (! $response->serverError() && ($response->status() !== 200 || json_validate($response->body()))) {
                break;
            }
        }

        return $response;
    }
}
