<?php

namespace App\Services\Personal;

use App\Models\AuthorMark;
use App\Models\BlockedAuthor;
use App\Models\Favorite;
use App\Models\HiddenListing;
use App\Models\ListingMark;
use App\Models\ListingView;
use App\Models\User;
use App\Services\Listings\Contracts\OverlayData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * HOMI's own data for the listing overlay of WP-42 (WP-44, "Overlay data"), in place of `NullOverlayData`:
 *
 * | Method | Query |
 * | ------ | ----- |
 * | `favorites`, `viewed` | the user's rows of `favorites`, `listing_views` among the numbers asked |
 * | `hiddenNumbers` | the user's `hidden_listings` |
 * | `blockedAuthorKeys` | the user's `blocked_authors` |
 * | `rentedByVotes` | `listing_marks` with a takedown mark, or a rented mark while the rented detector is on |
 * | `realtorAuthorKeys` | every `author_marks` key with a `realtor_marked_at`, cached `REALTOR_KEYS_SECONDS`; none while the realtor detector is off |
 *
 * `ListingOverlay` reads the per-user sets once per request's context and the ones that take numbers once per list.
 * A write of the user flushes nothing shared: the listing caches hold no per-user data, and only the realtor keys,
 * the same for everyone, are cached here — as a list of strings, never an object (`serializable_classes => false`),
 * read back only when it still is one. A mark row without its time marks nothing (stage B locks such a row while it
 * recounts). The kill switches of the two detectors (`VoteDetectors`) are asked before any read of a mark, and the
 * realtor detector before the realtor keys' cache, so switching one off takes effect on the next request; a recount
 * that moves an author's mark forgets the cache (`VoteService`).
 */
final class EloquentOverlayData implements OverlayData
{
    /** The cache key of the marked realtor keys; its value holds author keys, so Telescope keeps no entry of it. */
    public const string REALTOR_KEYS = 'personal:realtor-author-keys';

    public const int REALTOR_KEYS_SECONDS = 60;

    /** Numbers per `whereIn`, well below the bound parameters SQLite and PostgreSQL accept. */
    private const int CHUNK = 1000;

    public function __construct(private readonly VoteDetectors $detectors) {}

    public function favorites(User $user, array $numbers): array
    {
        return $this->numbersAmong(Favorite::query()->where('user_id', $user->id), $numbers);
    }

    public function viewed(User $user, array $numbers): array
    {
        return $this->numbersAmong(ListingView::query()->where('user_id', $user->id), $numbers);
    }

    public function hiddenNumbers(User $user): array
    {
        return self::ints(HiddenListing::query()->where('user_id', $user->id)->pluck('listing_number')->all());
    }

    public function blockedAuthorKeys(User $user): array
    {
        return self::strings(BlockedAuthor::query()->where('user_id', $user->id)->pluck('author_key')->all());
    }

    public function rentedByVotes(array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        $rented = $this->detectors->rentedOn();
        $marks = ListingMark::query()->where(function (Builder $marks) use ($rented): void {
            $marks->whereNotNull('taken_down_at');

            if ($rented) {
                $marks->orWhereNotNull('rented_at');
            }
        });

        return $this->numbersAmong($marks, $numbers);
    }

    public function realtorAuthorKeys(): array
    {
        if (! $this->detectors->realtorOn()) {
            return [];
        }

        $cached = Cache::get(self::REALTOR_KEYS);

        if (is_array($cached) && array_is_list($cached)) {
            $strings = self::strings($cached);

            if ($strings === $cached) {
                return $strings;
            }
        }

        $keys = self::strings(AuthorMark::query()->whereNotNull('realtor_marked_at')->pluck('author_key')->all());
        Cache::put(self::REALTOR_KEYS, $keys, self::REALTOR_KEYS_SECONDS);

        return $keys;
    }

    /**
     * The numbers among `$numbers` the query's rows hold, in chunks.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $numbers
     * @return list<int>
     */
    private function numbersAmong(Builder $query, array $numbers): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($numbers)), self::CHUNK) as $chunk) {
            $found = [...$found, ...self::ints((clone $query)->whereIn('listing_number', $chunk)->pluck('listing_number')->all())];
        }

        return $found;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private static function ints(array $values): array
    {
        $ints = [];

        foreach ($values as $value) {
            if (is_numeric($value)) {
                $ints[] = (int) $value;
            }
        }

        return $ints;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }
}
