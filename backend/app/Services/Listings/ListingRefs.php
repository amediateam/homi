<?php

namespace App\Services\Listings;

use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Sources\Data\ListingDetails;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `listing_refs` (WP-42): where each listing number points. The legacy driver writes it — `remember()` for every full
 * card it fetches (a cache miss, so once per listing, language and currency a minute: the card cache's key and
 * `legacy.cache.card`), `markGone()` on a `404`, `markMerged()` when legacy answers another number — and the overlay
 * and the personal tables of WP-44 read it.
 *
 * Every write is one statement (an upsert or an update), so two requests for one listing never collide. A row is
 * created only for a number legacy answered for: `markGone()` updates a row HOMI has and never creates one, since a
 * card number is user input. No phone number is stored: the author is filed under `AuthorKey`.
 *
 * What a later card does not know never clears what an earlier one filed: a card without a source keeps the filed
 * channel and post (the pair is replaced whole or not at all), one without a district code keeps the filed code, and
 * the author key is replaced only by one at least as strong (`AuthorKey::replaces()`): any key replaces none, a key
 * replaces one of its own kind, a `phone:` or `legacy:` key replaces a `source:` one, and no key never replaces one.
 * So a blocked author's listing stays blocked when a later card of it comes without its phone. A `phone:` key is not
 * replaced by a `legacy:` one either: once the operator field (`legacy.fields.author_key`) is switched on, the rows
 * filed under `phone:` keep them, and moving them to the operator's keys needs a migration rule of its own. The
 * condition is decided in the statement, on the stored key, so it holds when two cards of one listing race, and
 * `author_kind` follows the key the row ends with.
 */
final class ListingRefs
{
    /** Numbers per `whereIn`, well below the bound parameters SQLite and PostgreSQL accept. */
    private const int CHUNK = 1000;

    /** The width of `source_channel` and `district_code`. */
    private const int MAX_TEXT = 64;

    /**
     * Files a card legacy answered: its channel and post, its author and district, each kept from the row where the
     * card does not know it (the class's rule); it is neither merged nor gone.
     */
    public function remember(ListingDetails $card, ?AuthorKey $author): void
    {
        $preview = $card->preview;
        $this->rememberChannel($preview->number, $preview->sourceRef?->channel, $preview->sourceRef?->postId, $author, $preview->districtCode);
    }

    /** File a channel post from intake or a legacy card, keeping any stronger author already filed. */
    public function rememberChannel(int $number, ?string $username, ?int $postId, #[\SensitiveParameter] ?AuthorKey $author, ?string $districtCode): void
    {
        $channel = self::fits($username);
        $district = self::fits($districtCode);
        $now = now();
        $update = ['merged_into', 'last_seen_at', 'gone_at'];

        if ($channel !== null) {
            array_push($update, 'source_channel', 'source_post_id');
        }

        if ($district !== null) {
            $update[] = 'district_code';
        }

        if ($author !== null) {
            $update['author_key'] = self::kept('author_key', $author);
            $update['author_kind'] = self::kept('author_kind', $author);
        }

        ListingRef::query()->upsert(
            [[
                'listing_number' => $number,
                'source_channel' => $channel,
                'source_post_id' => $postId,
                'author_key' => $author?->key,
                'author_kind' => $author?->kind,
                'district_code' => $district,
                'merged_into' => null,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'gone_at' => null,
            ]],
            ['listing_number'],
            $update,
        );
    }

    /**
     * Moves the filed author of a native number to the owner's new phone key (WP-86): `PhoneWindow::accept()` calls it
     * after a new number was stored on a listing with a number. Only a row that is filed and not retired changes: a
     * listing never filed (held at its first publish) gets no row from it, and a retired one stays retired.
     */
    public function refreshNativeAuthor(int $number, AuthorKey $author): void
    {
        ListingRef::query()->whereKey($number)->whereNull('gone_at')->update(['author_key' => $author->key, 'author_kind' => $author->kind]);
    }

    /**
     * Retires the row of a number whose listing was erased or purged (WP-86, WP-105): no author key or kind, no pointer to
     * a channel's post, `gone_at` now. A number without a row is left without one.
     */
    public function forgetNative(int $number): void
    {
        ListingRef::query()->whereKey($number)->update([
            'author_key' => null, 'author_kind' => null, 'source_channel' => null, 'source_post_id' => null, 'gone_at' => now(),
        ]);
    }

    /**
     * Files a native number (WP-86, `RememberNativeListingRef`): no channel or post, the owner's phone author key and
     * the district, each kept by the class's rule where this call does not know it; neither merged nor gone.
     */
    public function rememberNative(int $number, ?AuthorKey $author, ?string $districtCode): void
    {
        $district = self::fits($districtCode);
        $now = now();
        $update = ['merged_into', 'last_seen_at', 'gone_at'];

        if ($district !== null) {
            $update[] = 'district_code';
        }

        if ($author !== null) {
            $update['author_key'] = self::kept('author_key', $author);
            $update['author_kind'] = self::kept('author_kind', $author);
        }

        ListingRef::query()->upsert(
            [[
                'listing_number' => $number,
                'source_channel' => null,
                'source_post_id' => null,
                'author_key' => $author?->key,
                'author_kind' => $author?->kind,
                'district_code' => $district,
                'merged_into' => null,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'gone_at' => null,
            ]],
            ['listing_number'],
            $update,
        );
    }

    /** The channel and post of a number, both `null` when HOMI has no row for it. */
    public function pointer(int $number): ListingPointer
    {
        $ref = ListingRef::query()->find($number);

        return new ListingPointer($number, $ref?->source_channel, $ref?->source_post_id);
    }

    /**
     * Every number filed under one of the author keys, ascending.
     *
     * @param  list<string>  $authorKeys
     * @return list<int>
     */
    public function numbersOfAuthors(array $authorKeys): array
    {
        $numbers = [];

        foreach (array_chunk(array_values(array_unique($authorKeys)), self::CHUNK) as $chunk) {
            foreach (ListingRef::query()->whereIn('author_key', $chunk)->pluck('listing_number') as $number) {
                $numbers[] = (int) $number;
            }
        }

        sort($numbers);

        return $numbers;
    }

    /**
     * The newest `$limit` live numbers (`live()`) filed under one author key (WP-44's block answer), ascending: the
     * highest numbers, since legacy and HOMI number listings upwards, in one query.
     *
     * @param  positive-int  $limit
     * @return list<int>
     */
    public function liveNumbersOfAuthor(string $authorKey, int $limit): array
    {
        $numbers = self::live()->where('author_key', $authorKey)
            ->orderByDesc('listing_number')->limit($limit)->pluck('listing_number');

        return array_reverse(array_values(array_map(intval(...), $numbers->all())));
    }

    /** The author filed for a number (WP-44's blocks), `null` when HOMI files none. */
    public function author(int $number): ?AuthorKey
    {
        $ref = ListingRef::query()->find($number, ['listing_number', 'author_key', 'author_kind']);

        if ($ref === null || $ref->author_key === null) {
            return null;
        }

        return new AuthorKey($ref->author_key, $ref->author_kind);
    }

    /**
     * How many live listings (`live()`) HOMI files under each of the author keys (WP-44's «Скрытое»), in one grouped
     * query per chunk; a key without one counts 0.
     *
     * @param  list<string>  $authorKeys
     * @return array<string, int> author key => live listings
     */
    public function liveCountsOfAuthors(array $authorKeys): array
    {
        $counts = array_fill_keys($authorKeys, 0);

        foreach (array_chunk(array_values(array_unique($authorKeys)), self::CHUNK) as $chunk) {
            $rows = self::live()->whereIn('author_key', $chunk)
                ->groupBy('author_key')->selectRaw('author_key, count(*) as listings')->toBase()->get();

            foreach ($rows as $row) {
                if (is_string($row->author_key ?? null) && is_numeric($row->listings ?? null)) {
                    $counts[$row->author_key] = (int) $row->listings;
                }
            }
        }

        return $counts;
    }

    /** Whether a reader may be told of the number (`live()`). */
    public function isLive(int $number): bool
    {
        return self::live()->whereKey($number)->exists();
    }

    /**
     * The rows a reader may be told of: neither gone nor merged, without a takedown mark (of a legacy number too), and a
     * native number only while it answers a card (`OwnerListing::known()`, `owner.public` on). A hold, a withdrawal and a
     * takedown leave `gone_at` empty, and such a number must not differ from an unknown one (WP-86, "Closeout").
     *
     * @return Builder<ListingRef>
     */
    private static function live(): Builder
    {
        return ListingRef::query()->whereNull('gone_at')->whereNull('merged_into')
            ->whereNotIn('listing_number', ListingMark::query()->whereNotNull('taken_down_at')->select('listing_number'))
            ->where(function (Builder $query): void {
                $query->where('listing_number', '<', ListingNumber::floor());

                if (NativeListingSource::public()) {
                    $query->orWhereIn('listing_number', OwnerListing::query()->whereKnown()->select('number'));
                }
            });
    }

    /**
     * The author key of each of the numbers that has one.
     *
     * @param  list<int>  $numbers
     * @return array<int, string> number => author key
     */
    public function authorKeysOf(array $numbers): array
    {
        $keys = [];

        foreach (array_chunk(array_values(array_unique($numbers)), self::CHUNK) as $chunk) {
            $rows = ListingRef::query()->whereIn('listing_number', $chunk)->whereNotNull('author_key')->pluck('author_key', 'listing_number');

            foreach ($rows as $number => $key) {
                if (is_string($key)) {
                    $keys[(int) $number] = $key;
                }
            }
        }

        return $keys;
    }

    /** Legacy no longer knows a number HOMI has a row for; a number without a row is not filed. */
    public function markGone(int $number): void
    {
        ListingRef::query()->whereKey($number)->whereNull('gone_at')->update(['gone_at' => now()]);
    }

    /** Legacy answered `$answered` for `$asked`: the asked number is a merged duplicate of the answered one. */
    public function markMerged(int $asked, int $answered): void
    {
        if ($asked === $answered) {
            return;
        }

        $now = now();

        ListingRef::query()->upsert(
            [['listing_number' => $asked, 'merged_into' => $answered, 'first_seen_at' => $now, 'last_seen_at' => $now, 'gone_at' => null]],
            ['listing_number'],
            ['merged_into', 'last_seen_at', 'gone_at'],
        );
    }

    /**
     * The value of `$column` after the upsert: the new row's when the stored key is none or one `$author` replaces,
     * else the stored one. Only fixed SQL enters the statement: the prefixes of `AuthorKey` as literals, the key itself
     * as a bound value of the insert, read back as `excluded`.
     *
     * @param  'author_key'|'author_kind'  $column
     */
    private static function kept(string $column, AuthorKey $author): Expression
    {
        $when = '"listing_refs"."author_key" is null';

        foreach ($author->replaces() as $prefix) {
            $when .= match ($prefix) {
                AuthorKey::PHONE => ' or "listing_refs"."author_key" like \'phone:%\'',
                AuthorKey::LEGACY => ' or "listing_refs"."author_key" like \'legacy:%\'',
                AuthorKey::SOURCE => ' or "listing_refs"."author_key" like \'source:%\'',
                default => '',
            };
        }

        return DB::raw("case when {$when} then excluded.\"{$column}\" else \"listing_refs\".\"{$column}\" end");
    }

    /** A text that fits the 64-character columns, else `null`. */
    private static function fits(?string $text): ?string
    {
        return $text !== null && mb_strlen($text) <= self::MAX_TEXT ? $text : null;
    }
}
