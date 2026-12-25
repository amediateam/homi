<?php

namespace App\Telegram\Rendering;

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\Deal;
use App\Enums\ListingOrigin;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Services\Listings\LinkGuard;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSourceLink;
use App\Services\Sources\Data\MarketComparison;
use App\Services\Sources\Data\PriceInfo;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * What the bot's card shows of one listing for one viewer (WP-53, "Where a card comes from"): the card answer of the
 * listing source after HOMI's overlay, plus the viewer's own active votes. Display strings (`title`, `price`,
 * `districtName`, `place`, `metroName`, `renovation`, `furniture`, `summary`, `originalText`) are used as the answer gives
 * them; raw values feed the rows the bot composes. It holds no phone number of the author: `summary` and `originalText`
 * arrive masked (`PhoneMasker`, WP-12), and `hasPhone` only says that `📞 Показать номер` can give one (DEC-52).
 *
 * `ownerSelf` (the owner placed the listing himself) is read by the rich card only (WP-66).
 *
 * The answer's contract carries no deposit value, so `deposit` is always `Unknown` from the source (the gap is named in
 * the PR); the renderer prints its row for the two other states.
 */
final readonly class ListingCardData
{
    /**
     * @param  list<ListingSourceLink>  $sources
     * @param  list<string>  $photos  HOMI media addresses, the cover first
     */
    public function __construct(
        public int $number,
        public ?string $sourceChannel,
        public ?int $sourcePostId,
        public SourceDriver $metaSource,
        public ListingOrigin $origin,
        public ?ContactMode $contactMode,
        public ?ContactRequestStatus $requestStatus,
        public bool $withdrawn,
        public string $title,
        public ?Deal $deal,
        public ?PriceInfo $price,
        public ?MarketComparison $market,
        public ?string $districtName,
        public ?string $districtCode,
        public ?string $place,
        public ?string $metroName,
        public ?float $metroKm,
        public ?float $centerKm,
        public ?float $area,
        public ?int $floor,
        public ?int $floorsTotal,
        public ?string $renovation,
        public ?string $furniture,
        public DepositState $deposit,
        public ?string $summary,
        public ?string $originalText,
        public array $sources,
        public int $duplicates,
        public ?CarbonImmutable $publishedAt,
        public array $photos,
        public ?float $lat,
        public ?float $lon,
        public ?string $authorKind,
        public ?bool $isOwner,
        public bool $ownerVerified,
        public bool $ownerSelf,
        public bool $hasPhone,
        public bool $favorite,
        public bool $rentedByViewer,
        public bool $agentVotedByViewer,
        public string $locale,
        public string $currency,
    ) {}

    /** The card of an answer after the overlay, with the viewer's votes and settings. */
    public static function fromDetails(ListingDetails $card, SourceDriver $metaSource, bool $rented, bool $agent, string $locale, string $currency): self
    {
        $preview = $card->preview;
        [$channel, $post] = $preview->sourceRef !== null
            ? [LinkGuard::safeName($preview->sourceRef->channel), $preview->sourceRef->postId]
            : self::postOf($card->sources[0] ?? null);
        $facts = [];

        foreach ($card->facts as $fact) {
            $facts[$fact->key] = $fact->value;
        }

        return new self(
            number: $preview->number,
            sourceChannel: $channel,
            sourcePostId: $channel === null ? null : $post,
            metaSource: $metaSource,
            origin: $preview->origin,
            contactMode: $card->contactMode,
            requestStatus: $card->contactRequest?->status->forSeeker(),
            withdrawn: $preview->statusText !== null,
            title: self::shortTitle($preview->title),
            deal: $preview->deal,
            price: $preview->price,
            market: $card->comparison,
            districtName: $preview->districtName,
            districtCode: $preview->districtCode,
            place: $preview->place ?? $preview->landmark,
            metroName: $preview->metroName,
            metroKm: $preview->metroKm,
            centerKm: $preview->centerKm,
            area: $preview->areaTotal,
            floor: $preview->floor,
            floorsTotal: $preview->floorsTotal,
            renovation: self::filled($facts['renovation'] ?? null),
            furniture: self::filled($facts['furniture'] ?? null),
            deposit: DepositState::Unknown,
            summary: $preview->origin === ListingOrigin::Native ? null : self::filled($card->summary),
            originalText: self::filled($preview->origin === ListingOrigin::Native ? $card->owner->description : $card->originalText),
            sources: array_values(array_filter($card->sources, fn (ListingSourceLink $link): bool => LinkGuard::safeName($link->handle) !== null)),
            duplicates: max(0, count($card->sources) - 1),
            publishedAt: self::moment($preview->postedAt),
            photos: $card->photoItems,
            lat: $preview->location?->lat,
            lon: $preview->location?->lon,
            authorKind: $card->authorKind,
            isOwner: $preview->isOwner,
            ownerVerified: $preview->ownerVerified,
            ownerSelf: $preview->ownerSelf,
            hasPhone: $card->hasPhone,
            favorite: $preview->favorite,
            rentedByViewer: $rented,
            agentVotedByViewer: $agent,
            locale: $locale,
            currency: $currency,
        );
    }

    /**
     * The same card with other values (a test's variant, a re-render after a change of the server state).
     *
     * @param  array<string, mixed>  $changes  property name => value
     */
    public function with(array $changes): self
    {
        return clone ($this, $changes);
    }

    /** The pointer `FavoriteService`, `HiddenService` and `VoteService` take. */
    public function ref(): ListingPointer
    {
        return new ListingPointer($this->number, $this->sourceChannel, $this->sourcePostId);
    }

    /** A valid Telegram channel handle for a `t.me/<handle>/<post>` link. */
    private const string CHANNEL_HANDLE = '/^[A-Za-z][A-Za-z0-9_]{3,31}$/D';

    /** The original post's address on `t.me`, when the channel handle is valid and the post is a positive integer. */
    public function postUrl(): ?string
    {
        if ($this->sourceChannel === null || $this->sourcePostId === null || $this->sourcePostId < 1) {
            return null;
        }

        return preg_match(self::CHANNEL_HANDLE, $this->sourceChannel) === 1
            ? 'https://t.me/'.$this->sourceChannel.'/'.$this->sourcePostId
            : null;
    }

    public function hasPoint(): bool
    {
        return $this->lat !== null && $this->lon !== null;
    }

    /** The title before its first comma (`2-комн. квартира, 54 м²` → `2-комн. квартира`), the way the audit's card shows it. */
    public static function shortTitle(string $title): string
    {
        $short = trim(explode(',', $title, 2)[0]);

        return $short === '' ? trim($title) : $short;
    }

    /** @return array{0: ?string, 1: ?int} the channel and post of a `t.me/<channel>/<post>` link */
    private static function postOf(?ListingSourceLink $link): array
    {
        if ($link === null || preg_match('~^https://t\.me/([A-Za-z0-9_]{1,64})/(\d{1,18})$~D', $link->url, $match) !== 1) {
            return [null, null];
        }

        return [LinkGuard::safeName($match[1]), (int) $match[2]];
    }

    private static function filled(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }

    private static function moment(?string $at): ?CarbonImmutable
    {
        if ($at === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($at);
        } catch (Throwable) {
            return null;
        }
    }
}
