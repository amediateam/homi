<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\CardOrigin;
use App\Exceptions\ApiException;
use App\Models\BotListingMessage;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Assets\PhotoRegistry;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardRenderer;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;

final readonly class CardEditor
{
    private const string PLACEHOLDER = 'withdrawn';

    public function __construct(private PhotoRegistry $photos, private SourceManager $sources, private ListingCardRenderer $renderer) {}

    /**
     * Edits one logged message of the listing (WP-57, B4, B5, G1, G2) and answers whether it now shows what the cause
     * asks for; false when a takedown could not put the placeholder in place and fell back to the notice as caption.
     *
     * - `source`: a card gets the withdrawal notice under its title (caption or text) and loses its keyboard.
     * - `takedown`: a text card and the phone reply become `card.withdrawn`; a photo card becomes the placeholder with
     *   that caption, an album photo the placeholder without one.
     *
     * A refusal other than a plain `BadRequest` is thrown for the caller to judge.
     */
    public function edit(TelegramBot $bot, BotListingMessage $copy, bool $takedown): bool
    {
        $locale = BotLocale::for($copy->user, null);
        $params = [
            'chat_id' => (int) $copy->chat_id,
            'message_id' => (int) $copy->message_id,
            'reply_markup' => ['inline_keyboard' => []],
        ];

        $html = $takedown ? BotText::get('card.withdrawn', [], $locale) : $this->sourceNotice($copy->listing_number, $locale);

        if ($copy->is_photo && $takedown) {
            return $this->replacePhoto($bot, $params, $copy->origin === CardOrigin::Album ? null : $html, $html);
        }

        if ($copy->is_photo) {
            $bot->editMessageCaption([...$params, 'caption' => Html::truncate($html, Html::CAPTION_LIMIT), 'parse_mode' => 'HTML']);

            return true;
        }

        $bot->editMessageText([
            ...$params,
            'text' => Html::truncate($html, Html::TEXT_LIMIT),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ]);

        return true;
    }

    private function sourceNotice(int $number, string $locale): string
    {
        $context = SourceContext::system($locale, noWait: true);

        try {
            $preview = $this->sources->listings('source.listings.card', $context)->source->preview($number, $context);

            if ($preview->number === $number) {
                return $this->renderer->withdrawn(ListingCardData::shortTitle($preview->title), $preview->deal, $locale);
            }
        } catch (ApiException) {
            // A confirmed 404 has no title to render.
        }

        $title = Lang::get('call.listing', ['number' => $number], $locale);

        return $this->renderer->withdrawn(is_string($title) ? $title : (string) $number, null, $locale);
    }

    /**
     * The takedown photo (G2): the cached placeholder `file_id` first; any plain `BadRequest` forgets it and uploads the
     * file once; a refused upload edits the caption to the notice instead (the text and any phone are gone, the photo
     * stays), logs `delivery.takedown_media_refused` with the exception's class and answers false — also when the
     * caption already shows the notice (a repeat of the fan-out), so such a row stays `edit_failed`.
     *
     * @param  array{chat_id: int, message_id: int, reply_markup: array{inline_keyboard: array{}}}  $params
     */
    private function replacePhoto(TelegramBot $bot, array $params, ?string $caption, string $notice): bool
    {
        $media = $caption === null ? ['type' => 'photo'] : ['type' => 'photo', 'caption' => $caption, 'parse_mode' => 'HTML'];
        $id = $this->photos->fileId(self::PLACEHOLDER);

        if ($id !== null) {
            try {
                $bot->editMessageMedia([...$params, 'media' => [...$media, 'media' => $id]]);

                return true;
            } catch (BadRequest $refused) {
                self::rethrowUnlessPlain($refused);
                $this->photos->forget(self::PLACEHOLDER);
            }
        }

        try {
            $result = $bot->editMessageMedia(
                [...$params, 'media' => [...$media, 'media' => 'attach://placeholder']],
                ['placeholder' => $this->photos->file(self::PLACEHOLDER)],
            );
        } catch (BadRequest $refused) {
            self::rethrowUnlessPlain($refused);
            Log::warning('delivery.takedown_media_refused', ['exception_class' => $refused::class]);

            try {
                $bot->editMessageCaption([...$params, 'caption' => Html::truncate($notice, Html::CAPTION_LIMIT), 'parse_mode' => 'HTML']);
            } catch (MessageNotModified) {
                return false;
            }

            return false;
        }

        if (is_array($result)) {
            $this->photos->remember(self::PLACEHOLDER, $result);
        }

        return true;
    }

    /** `MessageNotModified`, `MessageCantBeEdited` and `MessageNotFound` are outcomes of the message, not of the photo. */
    private static function rethrowUnlessPlain(BadRequest $refused): void
    {
        if ($refused::class !== BadRequest::class) {
            throw $refused;
        }
    }
}
