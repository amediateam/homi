<?php

namespace App\Services\Sources\Legacy;

use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils as StreamUtils;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Fetches the three public landing files, using conditional requests and a separate circuit breaker.
 *
 * @phpstan-type LandingFileEntry array{body: string, etag: ?string, last_modified: ?string, fetched_at: int, checked_at: int, projected?: true}
 */
final class LegacyLandingFiles
{
    private const int MAX_BODY_BYTES = 2 * 1024 * 1024;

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
        return self::fetchSeconds() + 5;
    }

    private static function fetchSeconds(): int
    {
        return 2 * (Config::integer('legacy.landing.timeout') + Config::integer('legacy.connect_timeout'));
    }

    /**
     * @param  LandingFileEntry|null  $stored
     * @param  Closure(string): string|null  $project  builds the stored body on a 200
     * @return LandingFileEntry
     *
     * @throws SourceUnavailable|LegacyContractError
     */
    public function fetch(string $file, #[\SensitiveParameter] ?array $stored = null, ?Closure $project = null): array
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
            [$response, $body] = $this->attempts($path, $headers);
        } catch (LegacyContractError $error) {
            $this->breaker->succeeded($probe);

            throw $error;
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

        if ($body === null) {
            throw new LegacyContractError(basename($path), 'invalid JSON');
        }

        $entry = [
            'body' => $project === null ? $body : $project($body),
            'etag' => $response->header('ETag') ?: null,
            'last_modified' => $response->header('Last-Modified') ?: null,
            'fetched_at' => $checkedAt,
            'checked_at' => $checkedAt,
        ];

        return $project === null ? $entry : $entry + ['projected' => true];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{?Response, ?string}
     */
    private function attempts(string $path, array $headers): array
    {
        $origin = rtrim(Config::string('legacy.landing.base_url'), '/');
        $http = Config::boolean('legacy.fake') ? $this->fake->factory() : $this->http;
        $timeout = Config::integer('legacy.landing.timeout');
        $connectTimeout = Config::integer('legacy.connect_timeout');
        $headers['Accept-Encoding'] = 'identity';
        $transfer = new class
        {
            public ?LegacyContractError $sizeError = null;
        };
        $refuseOversize = static function () use ($path, $transfer): never {
            throw $transfer->sizeError = new LegacyContractError(basename($path), 'body exceeds 2 MiB');
        };

        $deadline = hrtime(true) + self::fetchSeconds() * 1_000_000_000;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $started = hrtime(true);
            $remaining = ($deadline - $started) / 1_000_000_000;

            if ($remaining <= 0) {
                break;
            }

            $attemptTimeout = min($timeout, $remaining);
            $attemptDeadline = min($deadline, $started + $timeout * 1_000_000_000);

            try {
                $response = $http->acceptJson()
                    ->withHeaders($headers)
                    ->timeout($attemptTimeout)
                    ->connectTimeout(min($connectTimeout, $remaining))
                    ->withoutRedirecting()
                    ->setHandler(static function (RequestInterface $request, array $options) use ($refuseOversize): PromiseInterface {
                        // Give the real handler a bounded sink so its timeout also covers reading the body.
                        $buffer = StreamUtils::streamFor();
                        $options['sink'] = FnStream::decorate($buffer, [
                            'write' => static function (#[\SensitiveParameter] string $chunk) use ($buffer, $refuseOversize): int {
                                if ($buffer->tell() + strlen($chunk) > self::MAX_BODY_BYTES) {
                                    $refuseOversize();
                                }

                                return $buffer->write($chunk);
                            },
                        ]);

                        return Utils::chooseHandler()($request, $options);
                    })
                    ->withOptions([
                        'read_timeout' => $attemptTimeout,
                        'decode_content' => false,
                        'on_headers' => static function (ResponseInterface $response) use ($refuseOversize): void {
                            if ((float) $response->getHeaderLine('Content-Length') > self::MAX_BODY_BYTES) {
                                $refuseOversize();
                            }
                        },
                        'progress' => static function (int $total, int $downloaded) use ($refuseOversize): void {
                            if ($downloaded > self::MAX_BODY_BYTES) {
                                $refuseOversize();
                            }
                        },
                    ])
                    ->get($origin.$path);
            } catch (ConnectionException|RequestException) {
                // Laravel maps transport failures to HTTP exceptions, sometimes without the original cause.
                if ($transfer->sizeError !== null) {
                    throw $transfer->sizeError;
                }

                continue;
            }

            try {
                $body = self::readBody($response, $path, $attemptDeadline);
            } catch (RuntimeException $error) {
                if ($error instanceof LegacyContractError) {
                    throw $error;
                }

                continue;
            }

            if (! $response->serverError() && ($response->status() !== 200 || json_validate($body))) {
                return [$response, $body];
            }

            if ($attempt === 1) {
                return [$response, null];
            }
        }

        return [null, null];
    }

    private static function readBody(Response $response, string $path, int|float $deadline): string
    {
        $stream = $response->toPsrResponse()->getBody();

        try {
            if ((float) $response->header('Content-Length') > self::MAX_BODY_BYTES) {
                throw new LegacyContractError(basename($path), 'body exceeds 2 MiB');
            }

            if (in_array($response->status(), [204, 304], true)) {
                return '';
            }

            $body = '';

            do {
                $chunk = $stream->read(min(8192, self::MAX_BODY_BYTES + 1 - strlen($body)));
                $body .= $chunk;

                if (strlen($body) > self::MAX_BODY_BYTES) {
                    throw new LegacyContractError(basename($path), 'body exceeds 2 MiB');
                }

                $ended = $stream->eof();

                if (hrtime(true) >= $deadline || ($chunk === '' && ! $ended)) {
                    throw new RuntimeException('Could not finish reading the legacy landing stream.');
                }
            } while (! $ended);

            return $body;
        } finally {
            if ($stream->isSeekable()) {
                $stream->rewind();
            } else {
                $stream->close();
            }
        }
    }
}
