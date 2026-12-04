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
 * dump. An object holds the kind (`user`, or `owner_listing` of WP-84, hashed from the listing's ULID), the subject
 * hash, the mode (`delete`, or an owner listing's `purge`), whether the subject was blocked at its erasure (DEC-116), the time, the id of the subject key
 * (`SubjectKey::keyId()`) and `mac`, the HMAC of those six fields under the subject key (`SubjectKey::sign()`) — never
 * an id, a number or a text.
 *
 * Objects lie under `<ledger_path>/<UTC day>/`, named by their time to the microsecond, kind and a random suffix, so a
 * replay reads only the days from its start on and two erasures of one moment never share a name. Written after the
 * erasure's commit: a write the disk refuses (the disks do not throw) is reported as one critical line with the hash
 * prefix only, and the erasure itself stands.
 *
 * `since()` trusts nothing it reads: an object that does not decode or lacks a field is `unreadable`, one of another
 * key id is `foreign`, and one whose `mac` is missing or wrong is `unsigned` (forged, or written by hand); each is named
 * by its path and left out of the entries, and the replay exits non-zero while any exists.
 */
final class ErasureLedger
{
    public const string KIND_USER = 'user';

    public const string KIND_OWNER_LISTING = 'owner_listing';

    public const string MODE_DELETE = 'delete';

    public const string MODE_PURGE = 'purge';

    /** Whether the object was stored. */
    public function record(string $kind, string $hash, string $mode, bool $blocked = false, ?CarbonImmutable $at = null): bool
    {
        $at = ($at ?? CarbonImmutable::now())->utc();
        $path = sprintf('%s/%s/%s-%s-%s.json', self::root(), $at->format('Y-m-d'), $at->format('Ymd\THis.u\Z'), $kind, bin2hex(random_bytes(4)));
        $object = ['kind' => $kind, 'hash' => $hash, 'mode' => $mode, 'blocked' => $blocked, 'at' => $at->format('Y-m-d\TH:i:s.u\Z'), 'key_id' => (string) SubjectKey::keyId()];
        $object['mac'] = SubjectKey::sign(self::signed($object));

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
     * The objects written at or after the moment, oldest first, and the paths of the objects refused.
     *
     * @return array{entries: list<array{kind: string, hash: string, mode: string, blocked: bool, at: CarbonImmutable}>, unreadable: list<string>, foreign: list<string>, unsigned: list<string>}
     */
    public function since(CarbonImmutable $since): array
    {
        $since = $since->utc();
        $disk = self::disk();
        $keyId = (string) SubjectKey::keyId();
        $read = ['entries' => [], 'unreadable' => [], 'foreign' => [], 'unsigned' => []];

        foreach ($disk->directories(self::root()) as $day) {
            if (strcmp(basename($day), $since->format('Y-m-d')) < 0) {
                continue;
            }

            foreach ($disk->files($day) as $file) {
                $object = self::decode($disk->get($file));

                if ($object === null) {
                    $read['unreadable'][] = $file;
                } elseif ($object['time']->lessThan($since)) {
                    continue;
                } elseif ($object['key_id'] !== $keyId) {
                    $read['foreign'][] = $file;
                } elseif (! is_string($object['mac']) || ! hash_equals(SubjectKey::sign(self::signed($object)), $object['mac'])) {
                    $read['unsigned'][] = $file;
                } else {
                    $read['entries'][] = ['kind' => $object['kind'], 'hash' => $object['hash'], 'mode' => $object['mode'], 'blocked' => $object['blocked'], 'at' => $object['time']];
                }
            }
        }

        usort($read['entries'], fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $read;
    }

    /**
     * The fields the signature covers, in order, as stored.
     *
     * @param  array{kind: string, hash: string, mode: string, blocked: bool, at: string, key_id: string}  $object
     * @return list<string>
     */
    private static function signed(array $object): array
    {
        return [$object['kind'], $object['hash'], $object['mode'], $object['blocked'] ? 'true' : 'false', $object['at'], $object['key_id']];
    }

    /** @return array{kind: string, hash: string, mode: string, blocked: bool, at: string, key_id: string, mac: mixed, time: CarbonImmutable}|null */
    private static function decode(?string $json): ?array
    {
        $object = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($object) || ! is_string($object['kind'] ?? null) || ! is_string($object['mode'] ?? null) || ! is_string($object['at'] ?? null)
            || ! is_bool($object['blocked'] ?? null) || ! is_string($object['key_id'] ?? null)
            || ! is_string($object['hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $object['hash']) !== 1) {
            return null;
        }

        try {
            $time = CarbonImmutable::parse($object['at'])->utc();
        } catch (Throwable) {
            return null;
        }

        return [
            'kind' => $object['kind'], 'hash' => $object['hash'], 'mode' => $object['mode'], 'blocked' => $object['blocked'],
            'at' => $object['at'], 'key_id' => $object['key_id'], 'mac' => $object['mac'] ?? null, 'time' => $time,
        ];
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
