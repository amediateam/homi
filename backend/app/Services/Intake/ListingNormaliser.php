<?php

namespace App\Services\Intake;

use App\Enums\Currency;
use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Services\Intake\Data\NormalisedListing;
use App\Services\Sources\Data\GeoPoint;
use Normalizer;

/** A validated full snapshot and HOMI's reference values give either an offer or the reason it cannot be shown. */
final class ListingNormaliser
{
    /**
     * @param  array<string, mixed>  $item
     * @param  array{city: ?string, district_code: ?string, location: ?GeoPoint}  $place
     * @param  array<string, string>  $renovations
     */
    public static function normalise(
        #[\SensitiveParameter] array $item,
        array $place,
        ?float $rate,
        array $renovations,
    ): NormalisedListing|string {
        if (! in_array($item['moderation_status'] ?? 'approved', ['approved', 'auto_approved'], true)) {
            return 'not_approved';
        }

        if (! in_array($item['lifecycle_status'] ?? 'active', ['active', 'published'], true)) {
            return 'withdrawn';
        }

        $deal = match ($item['deal_type']) {
            'sale' => Deal::Sale,
            'rent' => $item['rent_term'] === 'daily' ? Deal::RentDaily : Deal::RentLong,
            default => null,
        };
        if ($deal === null) {
            return 'demand';
        }

        $type = PropertyType::tryFrom($item['property_type']);
        if (! in_array($type, PropertyType::forDeal($deal), true)) {
            return 'type';
        }

        if ($place['city'] === null) {
            return 'no_city';
        }

        $phones = array_values(array_filter(array_column($item['contacts'] ?? [], 'phone')));
        $floor = $item['floor'] ?? null;
        $total = $item['floors_total'] ?? null;
        $media = $item['media'] ?? [];
        $photos = [];
        foreach ($media as $index => $file) {
            if ($file['type'] === 'photo') {
                $key = $file['sha256'] ?? hash('sha256', $file['url']);
                $photos[$key] ??= ['url' => $file['url'], 'order' => $file['order'] ?? $index];
            }
        }
        uasort($photos, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $landmark = ContactScrubber::scrub($item['location']['landmark'] ?? null, $phones);

        return new NormalisedListing($place + [
            'post_id' => $item['post']['message_id'],
            'post_url' => $item['post']['url'] ?? null,
            'segment_index' => $item['post']['segment_index'] ?? 0,
            'duplicate_group' => $item['duplicate']['group'] ?? null,
            'deal' => $deal,
            'type' => $type,
            // A mask can be longer than the number it replaces.
            'landmark' => $landmark === null ? null : mb_substr($landmark, 0, 255),
            // Some collectors write 0 for "not found".
            'rooms' => ($item['rooms'] ?? 0) ?: null,
            'floor' => $total !== null && $floor > $total ? null : $floor,
            'floors_total' => $total,
            'area_m2' => $item['area_total_m2'] ?? null,
            'land_sotka' => $item['area_land_sotka'] ?? null,
            'renovation' => $renovations[mb_strtolower(trim($item['condition'] ?? ''))] ?? null,
            'furniture' => $item['has_furniture'] ?? null,
            'pets' => $item['pets'] ?? null,
            'text' => ContactScrubber::scrub(self::text($item['text']), $phones),
            'language' => $item['language'] ?? null,
            'has_video' => in_array('video', array_column($media, 'type'), true),
        ] + self::price($item['price'] ?? [], $rate) + self::contacts($item['contacts'] ?? []),
            array_map(fn (array $photo): string => $photo['url'], $photos));
    }

    /**
     * @param  array<string, mixed>  $price
     * @return array{price: ?int, currency: ?Currency, price_usd: ?int, negotiable: bool}
     */
    private static function price(array $price, ?float $rate): array
    {
        $currency = Currency::tryFrom($price['currency'] ?? '');
        if (! isset($price['amount_minor']) || in_array($price['type'], ['on_request', 'negotiable_no_price'], true)) {
            $currency = null;
        }

        $amount = $currency === null ? null : (int) round($price['amount_minor'] / 100);
        $usd = match ($currency) {
            Currency::Usd => $amount,
            Currency::Uzs => $rate > 0 ? (int) round($amount / $rate) : null,
            null => null,
        };

        return [
            'price' => $amount, 'currency' => $currency,
            'price_usd' => $usd > 2_147_483_647 ? null : $usd,
            'negotiable' => (bool) ($price['negotiable'] ?? false),
        ];
    }

    /**
     * @param  list<array{phone?: ?string, role?: ?string, telegram_username?: ?string, is_primary?: bool|int|string|null}>  $contacts
     * @return array{phone: ?string, author_role: string, contact_username: ?string}
     */
    private static function contacts(#[\SensitiveParameter] array $contacts): array
    {
        $author = null;
        $username = null;
        foreach ($contacts as $contact) {
            $username ??= $contact['telegram_username'] ?? null;
            if (isset($contact['phone']) && ($author === null || (! ($author['is_primary'] ?? false) && ($contact['is_primary'] ?? false)))) {
                $author = $contact;
            }
        }

        return ['phone' => $author['phone'] ?? null, 'author_role' => $author['role'] ?? 'unknown', 'contact_username' => $username];
    }

    private static function text(#[\SensitiveParameter] ?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        // Not strip_tags(): it takes the rest of «до <500$, торг» for an unclosed tag.
        $clean = (string) preg_replace(['~</?[a-z][^<>]*>~iu', '/(?![\r\n])\p{Cc}/u'], '', $text);

        return Normalizer::normalize($clean, Normalizer::FORM_C) ?: $clean;
    }
}
