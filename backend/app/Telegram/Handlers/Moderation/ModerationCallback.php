<?php

namespace App\Telegram\Handlers\Moderation;

use App\Enums\OwnerHoldReason;
use App\Models\OwnerListing;
use App\Services\Notices\ModerationNoticeRenderer;
use App\Services\Notices\ModeratorRecipients;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ModerationCallback implements CallbackHandler
{
    public function __construct(private OwnerModeration $moderation, private BotMetrics $metrics) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $ctx->messageId !== null && $payload->action === 'mo' && count($payload->args) === 2
            && Str::isUlid($payload->args[0]) && in_array($payload->args[1], ['hd', 'hdy', 'hdn'], true);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        if (! in_array($ctx->update->fromId(), ModeratorRecipients::ids(), true)) {
            return StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
        }

        [$id, $action] = $payload->args;
        if ($action === 'hdy') {
            $result = $this->hold($id, $ctx->user->id);
            if ($result === 'held') {
                $this->metrics->increment('moderation_hold_total');
            }

            return self::finish($result, $ctx->locale);
        }

        $listing = OwnerListing::query()->find($id);
        $unavailable = self::unavailable($listing);
        if ($listing === null || $unavailable !== null) {
            return self::finish($unavailable ?? 'erased', $ctx->locale);
        }

        $keyboard = $action === 'hdn' ? ModerationNoticeRenderer::keyboard($listing, $ctx->locale) : InlineKeyboard::make()
            ->callback(BotText::plain('moderation.confirm', [], $ctx->locale), CallbackCodec::encode('mo', $id, 'hdy'))->danger()
            ->callback(BotText::plain('moderation.cancel', [], $ctx->locale), CallbackCodec::encode('mo', $id, 'hdn'));

        return [new SilentAnswer, new EditKeyboard($keyboard)];
    }

    private function hold(string $id, int $userId): string
    {
        return PersonalWrites::run(fn (): string => DB::transaction(function () use ($id, $userId): string {
            $listing = OwnerListing::query()->whereKey($id)->lockForUpdate()->first();
            $unavailable = self::unavailable($listing);
            if ($listing === null || $unavailable !== null) {
                return $unavailable ?? 'erased';
            }

            $this->moderation->hold($listing, OwnerHoldReason::Moderator, "user:{$userId}");

            return 'held';
        }));
    }

    private static function unavailable(?OwnerListing $listing): ?string
    {
        if ($listing === null || ModerationNoticeRenderer::removalCause($listing) !== null || $listing->number === null
            || ! in_array($listing->status->value, OwnerListing::COUNTED, true)) {
            return 'erased';
        }

        return $listing->held_at === null ? null : 'already_held';
    }

    /** @return list<Reply> */
    private static function finish(string $result, string $locale): array
    {
        return [new Toast(BotText::plain('moderation.'.$result, [], $locale)), new EditKeyboard];
    }
}
