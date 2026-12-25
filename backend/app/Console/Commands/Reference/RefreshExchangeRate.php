<?php

namespace App\Console\Commands\Reference;

use App\Models\ExchangeRate;
use App\Services\Sources\Native\NativeReferenceSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads the Central Bank's daily dollar rate and stores it (WP-96), scheduled once a day. Whatever goes wrong, the
 * stored rate stays: no answer, another status, no usable dollar in it, an older day, or a rate further than
 * `reference.rate.max_change` from the stored one. `--force` accepts the last two after a look at the bank's page.
 */
#[Signature('reference:refresh-rate {--force : Accept an older day or a large change of the rate}')]
#[Description('Store the Central Bank\'s dollar rate of the day.')]
final class RefreshExchangeRate extends Command
{
    public function handle(Repository $cache): int
    {
        try {
            $response = Http::timeout(Config::integer('reference.rate.timeout'))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->acceptJson()
                ->get(Config::string('reference.rate.url'));
        } catch (ConnectionException) {
            return $this->keep('the bank did not answer');
        }

        if ($response->status() !== 200) {
            return $this->keep("the bank answered {$response->status()}");
        }

        $found = self::dollar($response->json());

        if ($found === null) {
            return $this->keep('the answer holds no usable dollar rate');
        }

        [$rate, $day] = $found;
        $stored = ExchangeRate::query()->where('currency', ExchangeRate::USD)->first();

        if ($stored !== null && $this->option('force') !== true) {
            if ($day < $stored->rated_on->toDateString()) {
                return $this->keep("the answer is of {$day}, older than the stored rate");
            }

            if (abs($rate - $stored->rate) > $stored->rate * Config::float('reference.rate.max_change')) {
                return $this->keep("{$rate} is too far from the stored {$stored->rate}");
            }
        }

        ExchangeRate::query()->updateOrCreate(['currency' => ExchangeRate::USD], ['rate' => $rate, 'rated_on' => $day]);
        NativeReferenceSource::forget($cache);
        $this->info("1 USD = {$rate} UZS ({$day}).");

        return self::SUCCESS;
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
