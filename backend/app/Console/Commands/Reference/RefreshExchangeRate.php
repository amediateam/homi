<?php

namespace App\Console\Commands\Reference;

use App\Models\ExchangeRate;
use App\Services\Sources\Native\NativeReferenceSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Reads the Central Bank's dollar rate and stores it (WP-96), scheduled each morning. Whatever goes wrong, the stored
 * rate stays: no answer, another status, an answer over `MAX_BYTES`, no usable dollar in it, a day too far ahead, an
 * older day, or a rate further than `reference.rate.max_change` from the stored one. `--force` accepts the last two
 * after a look at the bank's page. A changed rate is followed by `owner:reprice`, so the stored `price_usd` of the
 * owner listings does not lag a day behind the rate `GET /reference` gives.
 */
#[Signature('reference:refresh-rate {--force : Accept an older day or a large change of the rate}')]
#[Description('Store the Central Bank\'s dollar rate of the day.')]
final class RefreshExchangeRate extends Command
{
    /** The bank's whole list is about 20 KB; the answer is read no further than this, decompressed. */
    private const int MAX_BYTES = 1_048_576;

    public function handle(Repository $cache): int
    {
        try {
            $response = Http::timeout(Config::integer('reference.rate.timeout'))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->acceptJson()
                ->withOptions(['stream' => true, 'read_timeout' => Config::integer('reference.rate.timeout')])
                ->get(Config::string('reference.rate.url'));
        } catch (ConnectionException) {
            return $this->keep('the bank did not answer');
        }

        if ($response->status() !== 200) {
            return $this->keep("the bank answered {$response->status()}");
        }

        $body = self::body($response);

        if ($body === null) {
            return $this->keep('the answer is too long or broke off');
        }

        $found = self::dollar(json_decode($body, true, 16));

        if ($found === null) {
            return $this->keep('the answer holds no usable dollar rate');
        }

        [$rate, $day] = $found;

        // The bank may name the next working day, not a later year. Not even `--force` takes such a day: once stored,
        // every honest answer would be older than it.
        $latest = Date::now('Asia/Tashkent')->addDays(Config::integer('reference.rate.max_days_ahead'))->toDateString();

        if ($day > $latest) {
            return $this->keep("the answer is of {$day}, too far ahead");
        }

        $stored = ExchangeRate::query()->where('currency', ExchangeRate::USD)->first();

        if ($stored !== null && $this->option('force') !== true) {
            // A stored day that far ahead (a slip in the data file) holds nothing back.
            $storedDay = $stored->rated_on->toDateString();

            if ($day < $storedDay && $storedDay <= $latest) {
                return $this->keep("the answer is of {$day}, older than the stored rate");
            }

            if (abs($rate - $stored->rate) > $stored->rate * Config::float('reference.rate.max_change')) {
                return $this->keep("{$rate} is too far from the stored {$stored->rate}");
            }
        }

        ExchangeRate::query()->updateOrCreate(['currency' => ExchangeRate::USD], ['rate' => $rate, 'rated_on' => $day]);
        NativeReferenceSource::forget($cache);
        $this->info("1 USD = {$rate} UZS ({$day}).");

        if ($stored?->rate !== $rate) {
            $this->reprice();
        }

        return self::SUCCESS;
    }

    /** The rate is stored by now, so a failure here is reported as its own; the daily `owner:reprice` tries again. */
    private function reprice(): void
    {
        try {
            $this->call('owner:reprice');
        } catch (Throwable $failure) {
            report($failure);
            $this->error('The rate is stored, but the owner listings were not repriced.');
        }
    }

    /** The answer's body, or null when it is longer than `MAX_BYTES`, takes too long or breaks off. */
    private static function body(Response $response): ?string
    {
        $stream = $response->toPsrResponse()->getBody();
        $until = hrtime(true) + Config::integer('reference.rate.timeout') * 1_000_000_000;
        $bytes = '';

        try {
            while (! $stream->eof()) {
                if (strlen($bytes) > self::MAX_BYTES || hrtime(true) > $until) {
                    return null;
                }

                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $bytes .= $chunk;
            }
        } catch (RuntimeException) {
            return null;
        } finally {
            $stream->close();
        }

        return strlen($bytes) > self::MAX_BYTES ? null : $bytes;
    }

    /**
     * The dollar of the bank's list: `Rate` sums for `Nominal` dollars, of the day `Date` (`dd.mm.yyyy`).
     *
     * @return array{float, string}|null the sums for one dollar and the day as `Y-m-d`
     */
    private static function dollar(mixed $list): ?array
    {
        foreach (is_array($list) ? $list : [] as $item) {
            if (! is_array($item) || ($item['Ccy'] ?? null) !== ExchangeRate::USD) {
                continue;
            }

            $rate = $item['Rate'] ?? null;
            $nominal = $item['Nominal'] ?? null;
            $date = $item['Date'] ?? null;

            if (! is_numeric($rate) || ! is_numeric($nominal) || (float) $nominal <= 0 || ! is_string($date)
                || preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $date, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[1], (int) $part[3])) {
                return null;
            }

            $value = round((float) $rate / (float) $nominal, 2);

            // The column is decimal(12,2): a value outside it is as unusable as none.
            return $value > 0 && $value < 10_000_000_000 ? [$value, Date::create((int) $part[3], (int) $part[2], (int) $part[1])->toDateString()] : null;
        }

        return null;
    }

    private function keep(string $reason): int
    {
        Log::warning('The dollar rate was not updated.', ['reason' => $reason]);
        $this->error("The stored rate stays: {$reason}.");

        return self::FAILURE;
    }
}
