<?php

namespace App\Telegram\Rendering;

use App\Enums\ContactRequestStatus;
use App\Enums\OwnerRequestAction;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Listings\PhoneMasker;
use App\Services\Requests\OwnerRequestList;
use App\Services\Requests\SeekerFirstName;
use App\Services\Sources\SourceContext;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Support\HtmlString;

final readonly class RequestMessageRenderer
{
    public const array ACTIONS = [
        'gv' => OwnerRequestAction::Give,
        'dc' => OwnerRequestAction::Decline,
        'rf' => OwnerRequestAction::ReasonFound,
        'ra' => OwnerRequestAction::ReasonAgent,
        'ud' => OwnerRequestAction::Undo,
        'lt' => OwnerRequestAction::Late,
    ];

    public function __construct(private NativeListingSource $listings) {}

    /** @return array<string, mixed> */
    public function owner(ContactRequest $request, ?OwnerListing $listing, string $locale, string $currency): array
    {
        if ($request->texts_erased_at !== null) {
            return self::payload(BotText::get('requests.owner.texts_pruned', [], $locale));
        }

        $title = $this->title($listing, $locale, $currency);

        $view = OwnerRequestList::view($request);
        $name = SeekerFirstName::normalise($view->name);
        $details = [
            $name === null
                ? BotText::get('requests.owner.no_name', [], $locale)
                : BotText::get('requests.owner.name', ['name' => self::safe($name)], $locale),
            BotText::get('requests.who.'.$view->who->value, [], $locale),
        ];

        if ($view->people > 1) {
            $details[] = BotText::choice('requests.owner.people', $view->people, [], $locale);
        }

        if ($view->moveIn !== null && $view->moveIn !== '') {
            $details[] = BotText::get('requests.owner.move_in', ['when' => self::safe($view->moveIn)], $locale);
        }

        $lines = [BotText::get('requests.owner.new', ['title' => $title], $locale), implode(' · ', $details)];
        if ($view->message !== null && $view->message !== '') {
            $lines[] = BotText::get('requests.owner.quote', ['message' => self::safe((string) preg_replace('/\R+/u', ' ', $view->message))], $locale);
        }

        $keyboard = InlineKeyboard::make();
        switch ($request->status) {
            case ContactRequestStatus::Pending:
                self::button($keyboard, $request->id, 'gv', $locale);
                self::button($keyboard, $request->id, 'dc', $locale);
                break;
            case ContactRequestStatus::Given:
                $lines[] = BotText::get('requests.owner.given', [], $locale);
                if ($view->canUndo) {
                    self::button($keyboard, $request->id, 'ud', $locale);
                } elseif ($view->canLate) {
                    self::button($keyboard, $request->id, 'lt', $locale);
                }
                break;
            case ContactRequestStatus::Declined:
                $lines[] = BotText::get('requests.owner.declined', [], $locale);
                if ($view->canReason) {
                    $lines[] = BotText::get('requests.owner.why', [], $locale);
                    self::button($keyboard, $request->id, 'rf', $locale);
                    self::button($keyboard, $request->id, 'ra', $locale);
                    $keyboard->row();
                } elseif ($request->reason === ContactRequest::REASON_FOUND) {
                    $lines[] = BotText::get('requests.owner.found', [], $locale);
                }
                if ($view->canUndo) {
                    self::button($keyboard, $request->id, 'ud', $locale);
                }
                break;
            case ContactRequestStatus::Agent:
                $lines[] = BotText::get($request->reason === ContactRequest::REASON_LATE ? 'requests.owner.late' : 'requests.owner.agent', [], $locale);
                break;
            case ContactRequestStatus::Expired:
            case ContactRequestStatus::Cancelled:
                $lines[] = BotText::get('requests.owner.'.$request->status->value, [], $locale);
                break;
        }

        return self::payload(implode("\n", $lines), $keyboard);
    }

    public function title(?OwnerListing $listing, string $locale, string $currency): string|HtmlString
    {
        if ($listing === null || $listing->number === null) {
            return BotText::plain('requests.listing', [], $locale);
        }

        return ListingTitleLine::for($this->listings->noticeSummary($listing, new SourceContext($locale, $currency, noWait: true)));
    }

    /** @return array<string, mixed> */
    public static function payload(string $text, ?InlineKeyboard $keyboard = null): array
    {
        return [
            'text' => Html::truncate($text, Html::TEXT_LIMIT),
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard?->toArray() ?? ['inline_keyboard' => []],
            'link_preview_options' => ['is_disabled' => true],
        ];
    }

    private static function button(InlineKeyboard $keyboard, string $requestId, string $code, string $locale): void
    {
        $keyboard->callback(BotText::plain('requests.action.'.self::ACTIONS[$code]->value, [], $locale), CallbackCodec::encode('rq', $requestId, $code));
    }

    private static function safe(#[\SensitiveParameter] string $text): string
    {
        $clean = (string) preg_replace('/[\p{Cf}\p{Co}\p{Cs}]/u', '', $text);

        return (string) preg_replace('/\p{Nd}{7,}/u', '***', PhoneMasker::mask($clean));
    }
}
