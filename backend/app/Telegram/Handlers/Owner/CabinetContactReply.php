<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class CabinetContactReply
{
    /**
     * @param  array<array-key, mixed>  $marker
     * @return list<SendMessage>
     */
    public function for(BotContext $ctx, array $marker): array
    {
        $listingId = $marker['listing_id'] ?? null;
        $result = $marker['result'] ?? null;
        $store = $ctx->conversation();
        $current = $store->current();

        $hadKeyboard = in_array($current?->kind, [ConversationKind::Owner, ConversationKind::OwnerPhone], true);

        // Responder resumes by message index, even after the first attempt has closed the conversation.
        $removeKeyboard = $ctx->ledgerRowId !== null && in_array($result, ['set', 'rejected'], true)
            ? Cache::remember('bot:owner_phone:keyboard:'.$ctx->ledgerRowId, 3600, fn (): bool => $hadKeyboard)
            : $hadKeyboard;

        if ($hadKeyboard
            && ! ($current->kind === ConversationKind::OwnerPhone && $ctx->ledgerRowId !== null && $current->ledgerRow === $ctx->ledgerRowId)) {
            $store->forget();
        }

        if (! is_string($listingId) || ! Str::isUlid($listingId)) {
            return [self::remove('stale.alert', $ctx->locale)];
        }

        return match ($result) {
            'not_own', 'not_uz' => [self::prompt($ctx, 'owner_phone.'.$result)],
            'set', 'rejected' => self::returnToListing($ctx->locale, $listingId, $result, $removeKeyboard),
            default => [self::remove('stale.alert', $ctx->locale)],
        };
    }

    /** @return list<SendMessage> */
    public function windowClosed(BotContext $ctx): array
    {
        OwnerPhoneCancelInput::end($ctx);
        $replies = [self::remove('owner_phone.no_window', $ctx->locale)];
        $url = MiniAppUrl::home();

        if ($url !== null) {
            $label = BotText::plain('buttons.open_application', [], $ctx->locale);
            $replies[] = new SendMessage($label, InlineKeyboard::make()->webApp($label, $url));
        }

        return $replies;
    }

    public static function prompt(BotContext $ctx, string $key): SendMessage
    {
        $store = $ctx->conversation();
        $conversation = $store->begin(ConversationKind::OwnerPhone, null);
        $conversation->awaiting = 'contact';
        $store->update($conversation);

        return (new SendMessage(OwnerText::text($key, $ctx->locale), OwnerCommand::shareKeyboard($ctx->locale)))
            ->forConversation($conversation);
    }

    /** @return list<SendMessage> */
    private static function returnToListing(string $locale, string $listingId, string $result, bool $removeKeyboard): array
    {
        $url = MiniAppUrl::startApp('o_'.$listingId);
        $key = 'owner_phone.'.$result;

        if ($url === null) {
            return [$removeKeyboard ? self::remove($key, $locale) : new SendMessage(OwnerText::text($key, $locale))];
        }

        $label = BotText::plain('owner_phone.back', [], $locale);
        $keyboard = InlineKeyboard::make()->url($label, $url);

        return $removeKeyboard
            ? [self::remove($key, $locale), new SendMessage($label, $keyboard)]
            : [new SendMessage(OwnerText::text($key, $locale), $keyboard)];
    }

    private static function remove(string $key, string $locale): SendMessage
    {
        return new SendMessage(OwnerText::text($key, $locale), ReplyKeyboard::remove());
    }
}
