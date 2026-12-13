<?php

namespace App\Services\Notices;

use App\Enums\ContactRequestStatus as Status;
use App\Enums\NoticeKind;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Listings\Native\NativeRow;
use App\Services\Sources\SourceContext;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingTitleLine;
use App\Telegram\Rendering\RequestMessageRenderer;
use Illuminate\Translation\MessageSelector;

final readonly class NoticeRenderer
{
    public function __construct(private RequestMessageRenderer $messages, private SettingsService $settings) {}

    public function subject(NoticeKind $kind, string $id): ContactRequest|OwnerListing|null
    {
        return match ($kind) {
            NoticeKind::RequestMore => OwnerListing::query()->find($id, NativeRow::COLUMNS),
            NoticeKind::RequestNew, NoticeKind::RequestGiven, NoticeKind::RequestSoftRefusal,
            NoticeKind::RequestFlatLet, NoticeKind::RequestExpired => ContactRequest::query()->with('ownerListing:'.implode(',', NativeRow::COLUMNS))->find($id),
            NoticeKind::OwnerPublished, NoticeKind::OwnerEdited, NoticeKind::OwnerHeld, NoticeKind::OwnerHoldReminder => OwnerListing::query()->find($id, [...NativeRow::COLUMNS, 'hold_reason']),
        };
    }

    /** @return array<string, mixed>|null */
    public function forSend(NoticeKind $kind, ContactRequest|OwnerListing $subject, string $occasion, User $user): ?array
    {
        $locale = BotLocale::for($user, null);
        $currency = $this->settings->get($user)->currency->value;

        if ($subject instanceof OwnerListing) {
            $count = RequestBurst::pending($subject->id, $occasion);
            if ($subject->user_id !== $user->id || $count === 0) {
                return null;
            }

            $title = $this->messages->title($subject, $locale, $currency);
            $form = (new MessageSelector)->getPluralIndex($locale, $count);
            $key = match (true) {
                $locale !== 'uz' && $form === 0 => 'requests.owner.more_one',
                $locale === 'ru' && $form === 1 => 'requests.owner.more_few',
                default => 'requests.owner.more',
            };
            $text = BotText::get($key, ['title' => $title, 'count' => BotFormat::number($count, $locale)], $locale);

            return RequestMessageRenderer::payload($text, self::webApp('requests.open_requests', MiniAppUrl::home(), $locale));
        }

        if ($kind === NoticeKind::RequestNew) {
            return $subject->owner_id === $user->id && $subject->ownerListing !== null && $subject->status === Status::Pending
                ? $this->messages->owner($subject, $subject->ownerListing, $locale, $currency)
                : null;
        }

        if ($subject->seeker_id !== $user->id) {
            return null;
        }

        $valid = match ($kind) {
            NoticeKind::RequestGiven => $subject->status === Status::Given && self::givenOccasion($subject) === $occasion,
            NoticeKind::RequestSoftRefusal => $subject->status->forSeeker() === Status::Declined && $subject->reason !== ContactRequest::REASON_LATE,
            NoticeKind::RequestFlatLet => $subject->status === Status::Cancelled,
            NoticeKind::RequestExpired => $subject->status === Status::Expired,
            default => false,
        };
        if (! $valid) {
            return null;
        }

        return $this->seeker($kind, $subject, new SourceContext($locale, $currency, $user, noWait: true));
    }

    public static function givenOccasion(ContactRequest $request): ?string
    {
        return $request->answered_at === null ? null : (string) $request->answered_at->timestamp;
    }

    public static function sentGiveToRefresh(ContactRequest $request): ?BotNotice
    {
        $sent = BotNotice::query()->where('kind', NoticeKind::RequestGiven)->where('subject', $request->id)
            ->where('user_id', $request->seeker_id)->where('status', 'sent')->orderByDesc('occasion')->get();

        return $sent->firstWhere('occasion', self::givenOccasion($request)) ?? ($sent->count() >= 3 ? $sent->first() : null);
    }

    public function needsFollow(BotNotice $notice): bool
    {
        $request = ContactRequest::query()->find($notice->subject);

        return $request !== null && match ($notice->kind) {
            NoticeKind::RequestNew => $request->status !== Status::Pending || $request->texts_erased_at !== null,
            NoticeKind::RequestGiven => ! self::isCurrentGive($notice, $request),
            default => false,
        };
    }

    /** @return array<string, mixed>|null */
    public function forEdit(BotNotice $notice, User $user): ?array
    {
        $request = $this->subject($notice->kind, $notice->subject);
        if (! $request instanceof ContactRequest) {
            return null;
        }

        $locale = BotLocale::for($user, null);

        if ($notice->kind === NoticeKind::RequestNew && $request->owner_id === $user->id) {
            return $this->messages->owner($request, $request->ownerListing, $locale, $this->settings->get($user)->currency->value);
        }

        if ($notice->kind !== NoticeKind::RequestGiven || $request->seeker_id !== $user->id) {
            return null;
        }

        if (! self::isCurrentGive($notice, $request)) {
            return RequestMessageRenderer::payload(BotText::get('requests.seeker.given_undone', [], $locale));
        }

        return $request->status === Status::Given
            ? $this->seeker(NoticeKind::RequestGiven, $request, new SourceContext($locale, $this->settings->get($user)->currency->value, $user, noWait: true))
            : null;
    }

    private static function isCurrentGive(BotNotice $notice, ContactRequest $request): bool
    {
        return ($request->status === Status::Given || $request->reason === ContactRequest::REASON_LATE)
            && self::sentGiveToRefresh($request)?->id === $notice->id;
    }

    /** @return array<string, mixed> */
    private function seeker(NoticeKind $kind, ContactRequest $request, SourceContext $context): array
    {
        $locale = $context->locale;
        $number = $request->listing_number;
        $title = $this->messages->title($request->ownerListing, $locale, $context->currency);
        $params = ['title' => $title];

        if ($kind === NoticeKind::RequestGiven) {
            $keyboard = InlineKeyboard::make()
                ->callback(BotText::plain('card.show_phone', [], $locale), CallbackCodec::encode('cd', CallbackCodec::toBase36($number), 'ct', $request->id))
                ->row();
            self::webApp('requests.open_listing', MiniAppUrl::listing($number), $locale, $keyboard);

            return RequestMessageRenderer::payload(BotText::get('requests.seeker.given', $params, $locale), $keyboard);
        }

        if ($kind === NoticeKind::RequestExpired) {
            $keyboard = InlineKeyboard::make();
            $url = MiniAppUrl::startApp('c_'.$number);
            if ($url !== null) {
                $keyboard->url(BotText::plain('requests.try_again', [], $locale), $url);
            }

            return RequestMessageRenderer::payload(BotText::get('requests.seeker.expired', $params, $locale), $keyboard);
        }

        $keyboard = InlineKeyboard::make();
        $items = $kind === NoticeKind::RequestSoftRefusal
            ? app(SimilarListings::class)->for($request, $context)
            : [];
        $key = $kind === NoticeKind::RequestFlatLet ? 'flat_let' : ($items === [] ? 'soft_refusal_none' : 'soft_refusal');
        $lines = [BotText::get('requests.seeker.'.$key, $params, $locale)];
        foreach ($items as $item) {
            $lines[] = $item->number.'. '.ListingTitleLine::for($item)->toHtml();
            $keyboard->callback((string) $item->number, CallbackCodec::encode('ln', CallbackCodec::toBase36($item->number), 'n'));
        }

        self::webApp('requests.open_app', MiniAppUrl::home(), $locale, $keyboard->row());

        return RequestMessageRenderer::payload(implode("\n", $lines), $keyboard);
    }

    private static function webApp(string $key, ?string $url, string $locale, ?InlineKeyboard $keyboard = null): InlineKeyboard
    {
        $keyboard ??= InlineKeyboard::make();
        if ($url !== null) {
            $keyboard->webApp(BotText::plain($key, [], $locale), $url);
        }

        return $keyboard;
    }
}
