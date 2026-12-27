<?php

namespace App\Services\Intake;

use App\Models\ChannelPhoneDenial;
use App\Models\IntakeEvent;
use App\Models\SourceChannel;
use App\Services\Listings\AuthorKey;
use Illuminate\Support\Facades\DB;

final class ChannelPrivacy
{
    public const array OPTED_OUT = ['redacted' => 'opted_out'];

    public const array DENIED = ['redacted' => 'denied_author'];

    /**
     * Claim the channel on receipt, before jobs can run out of order.
     *
     * @param  array{tg_id: int|string, username?: ?string, title?: ?string}  $post
     */
    public static function channel(#[\SensitiveParameter] array $post, int $sourceId): SourceChannel
    {
        $channel = SourceChannel::query()->lockForUpdate()->firstOrCreate(['tg_id' => $post['tg_id']]);
        if ($channel->getAttribute('source_id') === null) {
            $channel->setAttribute('source_id', $sourceId);
            if ($channel->wasRecentlyCreated) {
                $channel->username = isset($post['username']) ? strtolower($post['username']) : null;
                $channel->title = $post['title'] ?? null;
            }
            $channel->save();
        }

        return $channel;
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return list<string>
     */
    public static function keys(#[\SensitiveParameter] array $item): array
    {
        $keys = [];
        // A withdrawal can carry extra, unvalidated fields.
        foreach (is_array($item['contacts'] ?? null) ? $item['contacts'] : [] as $contact) {
            $phone = AuthorKey::e164($contact['phone'] ?? null);
            if ($phone !== null && ($author = AuthorKey::forPhone($phone)) !== null) {
                $keys[$author->key] = true;
            }
        }
        ksort($keys);

        return array_keys($keys);
    }

    /** A denial may not have a row to lock yet. */
    public static function lock(#[\SensitiveParameter] string $key): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 105))', [$key]);
        }
    }

    /** @param array<array-key, mixed> $item */
    public static function denied(#[\SensitiveParameter] array $item): bool
    {
        $keys = self::keys($item);
        foreach ($keys as $key) {
            self::lock($key);
        }

        return $keys !== [] && ChannelPhoneDenial::query()->whereKey($keys)->update(['last_hit_at' => now()]) > 0;
    }

    /**
     * Skipped events need not have a channel listing. Their contacts and channel are only in the ciphertext.
     *
     * @param  callable(array<string, mixed>): bool  $matches
     */
    public static function eraseEvents(callable $matches): int
    {
        $count = 0;
        foreach (IntakeEvent::query()->select(['id', 'payload'])->lazyById(100) as $event) {
            if ($matches($event->payload)) {
                $count += IntakeEvent::query()->whereKey($event->id)->delete();
            }
        }

        return $count;
    }
}
