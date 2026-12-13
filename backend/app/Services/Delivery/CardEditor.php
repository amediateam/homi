<?php

namespace App\Services\Delivery;

use App\Exceptions\ApiException;
use App\Models\BotListingMessage;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Assets\PhotoRegistry;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardRenderer;
use Illuminate\Support\Facades\Lang;

final readonly class CardEditor
{
    private const string PLACEHOLDER = 'withdrawn';

    public function __construct(private PhotoRegistry $photos, private SourceManager $sources, private ListingCardRenderer $renderer) {}

    public function edit(TelegramBot $bot, BotListingMessage $copy, int $chatId, int $messageId, bool $takedown): void
    {
        $locale = BotLocale::for($copy->user, null);
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ];

        $html = $takedown ? BotText::get('card.withdrawn', [], $locale) : $this->sourceNotice($copy->listing_number, $locale);

        if ($copy->is_photo && $takedown) {
            $this->replacePhoto($bot, $params, $html);
        } elseif ($copy->is_photo) {
            $bot->editMessageCaption([...$params, 'caption' => Html::truncate($html, Html::CAPTION_LIMIT), 'parse_mode' => 'HTML']);
        } else {
            $bot->editMessageText([
                ...$params,
                'text' => Html::truncate($html, Html::TEXT_LIMIT),
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
            ]);
        }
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

    /** @param array{chat_id: int, message_id: int, reply_markup: array{inline_keyboard: array{}}} $params */
    private function replacePhoto(TelegramBot $bot, array $params, string $caption): void
    {
        $media = ['type' => 'photo', 'caption' => $caption, 'parse_mode' => 'HTML'];
        $id = $this->photos->fileId(self::PLACEHOLDER);

        if ($id !== null) {
            try {
                $bot->editMessageMedia([...$params, 'media' => [...$media, 'media' => $id]]);

                return;
            } catch (BadRequest $refused) {
                if ($refused::class !== BadRequest::class || preg_match('/file[_ ](?:id|identifier|reference)|wrong remote file/i', $refused->description) !== 1) {
                    throw $refused;
                }

                $this->photos->forget(self::PLACEHOLDER);
            }
        }

        $result = $bot->editMessageMedia(
            [...$params, 'media' => [...$media, 'media' => 'attach://placeholder']],
            ['placeholder' => $this->photos->file(self::PLACEHOLDER)],
        );

        if (is_array($result)) {
            $this->photos->remember(self::PLACEHOLDER, $result);
        }
    }
}
