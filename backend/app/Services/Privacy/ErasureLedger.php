<?php

namespace App\Services\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The erasure ledger's copy outside the database (WP-47, added by the owner-cabinet plan): one JSON object per erasure
 * on the private disk `config('erasure.ledger_disk')`, which a restore of the database does not roll back, so
 * `privacy:replay-erasures --since=<the dump's time>` can repeat on a restored database every erasure made after its
 * dump. An object holds the kind (`user`; WP-84 adds `owner_listing`), the subject hash, the mode (`delete`; WP-84 adds
 * `purge`), whether the subject was blocked at its erasure (DEC-116) and the time — never an id, a number or a text.
 *
 * Objects lie under `<ledger_path>/<UTC day>/`, named by their time to the microsecond, kind and a random suffix, so a
 * replay reads only the days from its start on and two erasures of one moment never share a name. Written after the
 * erasure's commit: a write the disk refuses (the disks do not throw) is reported as one critical log line with the hash
 * prefix only, and the erasure itself stands.
 */
final class ErasureLedger
{
    public const string KIND_USER = 'user';

    public const string MODE_DELETE = 'delete';

    /** Whether the object was stored. */
    public function record(string $kind, string $hash, string $mode, bool $blocked = false, ?CarbonImmutable $at = null): bool
    {
        $at = ($at ?? CarbonImmutable::now())->utc();
        $path = sprintf('%s/%s/%s-%s-%s.json', self::root(), $at->format('Y-m-d'), $at->format('Ymd\THis.u\Z'), $kind, bin2hex(random_bytes(4)));
        $object = ['kind' => $kind, 'hash' => $hash, 'mode' => $mode, 'blocked' => $blocked, 'at' => $at->format('Y-m-d\TH:i:s.u\Z')];

        try {
            $stored = self::disk()->put($path, json_encode($object, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            $stored = false;
        }

        if (! $stored) {
            Log::critical('The erasure ledger copy could not be written; a restore of an older dump would bring this subject back.', [
                'subject' => substr($hash, 0, 12),
                'kind' => $kind,
                'disk' => Config::string('erasure.ledger_disk'),
            ]);
        }

        return $stored;
    }

    /**
     * The objects written at or after the moment, oldest first; an object that does not read as one is skipped.
     *
     * @return list<array{kind: string, hash: string, mode: string, blocked: bool, at: CarbonImmutable}>
     */
    public function since(CarbonImmutable $since): array
    {
        $since = $since->utc();
        $disk = self::disk();
        $entries = [];

        foreach ($disk->directories(self::root()) as $day) {
            if (strcmp(basename($day), $since->format('Y-m-d')) < 0) {
                continue;
            }

            foreach ($disk->files($day) as $file) {
                $entry = self::decode($disk->get($file));

                if ($entry !== null && $entry['at']->greaterThanOrEqualTo($since)) {
                    $entries[] = $entry;
                }
            }
        }

        usort($entries, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $entries;
    }

    /** @return array{kind: string, hash: string, mode: string, blocked: bool, at: CarbonImmutable}|null */
    private static function decode(?string $json): ?array
    {
        $object = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($object) || ! is_string($object['kind'] ?? null) || ! is_string($object['mode'] ?? null) || ! is_string($object['at'] ?? null)
            || ! is_string($object['hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $object['hash']) !== 1) {
            return null;
        }

        try {
            $at = CarbonImmutable::parse($object['at'])->utc();
        } catch (Throwable) {
            return null;
        }

        return ['kind' => $object['kind'], 'hash' => $object['hash'], 'mode' => $object['mode'], 'blocked' => ($object['blocked'] ?? false) === true, 'at' => $at];
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(Config::string('erasure.ledger_disk'));
    }

    private static function root(): string
    {
        return trim(Config::string('erasure.ledger_path'), '/');
    }
}
