<?php

namespace App\Services\Notices;

use App\Enums\NoticeKind;
use App\Enums\OwnerListingStatus;
use App\Enums\RedactionCause;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Listings\PhoneMasker;
use App\Services\Owner\PublicPhotoWriter;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CaptionLimiter;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\RequestMessageRenderer;
use Illuminate\Support\Facades\Cache;

final readonly class ModerationNoticeRenderer
{
    public const array EDIT_GROUPS = ['photos', 'description'];

    public function __construct(
        private RequestMessageRenderer $messages,
        private SettingsService $settings,
        private PublicPhotoWriter $photos,
    ) {}

    public static function editKey(string $listingId, string $occasion): string
    {
        return "notices:edited:{$listingId}:{$occasion}";
    }

    public static function editLock(string $listingId): string
    {
        return "notices:edited:{$listingId}:lock";
    }

    public static function removalCause(?OwnerListing $listing): ?RedactionCause
    {
        return match (true) {
            $listing === null => RedactionCause::Erased,
            $listing->purged_at !== null => RedactionCause::Pruned,
            $listing->withdrawn_at !== null => RedactionCause::Erased,
            default => null,
        };
    }

    public static function current(NoticeKind $kind, OwnerListing $listing, string $occasion): bool
    {
        if (self::removalCause($listing) !== null || $listing->number === null) {
            return false;
        }

        return match ($kind) {
            NoticeKind::OwnerPublished, NoticeKind::OwnerEdited => $listing->status === OwnerListingStatus::Active && $listing->held_at === null,
            NoticeKind::OwnerHeld => $listing->held_at !== null,
            NoticeKind::OwnerHoldReminder => $listing->held_at?->utc()->format('YmdHis') === $occasion,
            default => false,
        };
    }

    /** @return array{payload: array<string, mixed>, photo: ?string} */
    public function forSend(NoticeKind $kind, OwnerListing $listing, string $occasion, User $user, bool $textOnly): array
    {
        $locale = BotLocale::for($user, null);
        $title = $this->messages->title($listing, $locale, $this->settings->get($user)->currency->value);
        $heading = match ($kind) {
            NoticeKind::OwnerPublished => BotText::get('moderation.published', ['number' => (int) $listing->number, 'title' => $title], $locale),
            NoticeKind::OwnerEdited => $this->editedHeading($listing, $occasion, $locale),
            NoticeKind::OwnerHeld, NoticeKind::OwnerHoldReminder => $this->heldHeading($kind, $listing, $locale),
            default => throw new \LogicException('Expected a moderation notice.'),
        };

        $lines = [$heading];
        if ($kind !== NoticeKind::OwnerPublished) {
            $lines[] = is_string($title) ? Html::escape($title) : $title->toHtml();
        }
        if ($kind === NoticeKind::OwnerHeld) {
            array_push($lines, ...$this->evidence($listing, $locale));
        }

        $tail = [BotText::get('moderation.photos', ['count' => BotFormat::number($listing->photos()->count(), $locale)], $locale)];
        $live = in_array($kind, [NoticeKind::OwnerPublished, NoticeKind::OwnerEdited], true);
        if (! $live) {
            $tail[] = BotText::get('moderation.decision', [], $locale);
        }

        $text = CaptionLimiter::fit(
            static fn (?string $description): string => implode("\n", [...$lines, ...($description === null ? [] : [Html::escape($description)]), ...$tail]),
            $listing->description === null ? null : PhoneMasker::mask($listing->description),
            null,
            Html::CAPTION_LIMIT,
        );

        $photo = $textOnly || $kind === NoticeKind::OwnerHoldReminder ? null : $this->photos->moderationCover($listing);

        return [
            'payload' => RequestMessageRenderer::payload($text, $live ? self::keyboard($listing, $locale) : null),
            'photo' => $photo,
        ];
    }

    public static function keyboard(OwnerListing $listing, string $locale): InlineKeyboard
    {
        return InlineKeyboard::make()
            ->webApp(BotText::plain('moderation.open', [], $locale), MiniAppUrl::listing((int) $listing->number))
            ->row()
            ->callback(BotText::plain('moderation.hold', [], $locale), CallbackCodec::encode('mo', $listing->id, 'hd'));
    }

    private function editedHeading(OwnerListing $listing, string $occasion, string $locale): string
    {
        $fields = Cache::lock(self::editLock($listing->id), 10)->block(5, fn (): array => Cache::array(self::editKey($listing->id, $occasion), []));
        $groups = array_intersect(self::EDIT_GROUPS, $fields);
        $labels = array_map(static fn (string $group): string => BotText::plain('moderation.group_'.$group, [], $locale), $groups);

        return $labels === []
            ? BotText::get('moderation.edited', ['number' => $listing->number ?? 0], $locale)
            : BotText::get('moderation.edited_groups', ['number' => $listing->number ?? 0, 'groups' => implode(' / ', $labels)], $locale);
    }

    private function heldHeading(NoticeKind $kind, OwnerListing $listing, string $locale): string
    {
        $reason = BotText::plain('moderation.reason_'.($listing->hold_reason?->value ?? 'unknown'), [], $locale);

        return $kind === NoticeKind::OwnerHeld
            ? BotText::get('moderation.held_review', ['number' => $listing->number ?? 0, 'reason' => $reason], $locale)
            : BotText::get('moderation.hold_reminder', [
                'number' => $listing->number ?? 0,
                'reason' => $reason,
                'since' => $listing->held_at === null ? '' : BotFormat::dateTime($listing->held_at, 'd.m.Y H:i'),
            ], $locale);
    }

    /** @return list<string> */
    private function evidence(OwnerListing $listing, string $locale): array
    {
        $result = OwnerCheckResult::query()->where('owner_listing_id', $listing->id)->latest('id')->first();
        if ($result === null) {
            return [];
        }

        $lines = [];
        foreach (['legacy_numbers', 'marked', 'voters', 'weight'] as $key) {
            $count = $result->counts[$key] ?? null;
            if (is_int($count) || is_float($count)) {
                $formatted = $key === 'weight' && floor((float) $count) !== (float) $count
                    ? number_format($count, 1, $locale === 'en' ? '.' : ',', '')
                    : BotFormat::number($count, $locale);
                $lines[] = BotText::get('moderation.count_'.$key, ['count' => $formatted], $locale);
            }
        }

        return $lines;
    }
}
