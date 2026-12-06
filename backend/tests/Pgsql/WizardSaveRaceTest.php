<?php

use App\Enums\Identity\BotChatState;
use App\Enums\Telegram\ConversationKind;
use App\Models\Radar;
use App\Models\User;
use App\Services\Search\SearchFiltersNormaliser;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54 step 13: one review, `✅ Сохранить` pressed in eight ledger rows at once (eight workers). The conversation and
 * the save lock live in the shared `database` cache store, as they live in Redis on the servers. One row saves — the
 * toast, the saved message, the sticker, the starter job with the tip — every other answers silently, one radar
 * exists and the conversation is gone. The rows run `Wizard` directly, so the replies are not sent.
 */

/** @return list<Closure(): string> */
function wizardSaveRaceTasks(int $id, string $sid, int $messageId): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (range(1, 8) as $copy) {
        $tasks[] = static function () use ($id, $sid, $messageId, $copy, $startAt): string {
            config(['cache.default' => 'database', 'telegram.conversation.store' => 'database', 'radar.creation_enabled' => true, 'radar.require_chat' => true, 'radar.starter_enabled' => false]);
            FakeBotApi::install();
            $user = User::query()->findOrFail($id);
            $payload = CallbackCodec::decode("k1:wz:{$sid}:sv");

            if (! $payload instanceof CallbackPayload) {
                return 'undecodable';
            }

            $row = 9200 + $copy;
            $ctx = new BotContext($user, 'ru', (int) $user->telegram_user_id, $messageId, $row, 'q-'.$row, IncomingUpdate::fromArray((new UpdateFactory)->callback("k1:wz:{$sid}:sv", $messageId), 'homi_test_bot'), app(TelegramBot::class), $row);
            $wizard = app(Wizard::class);

            if ($startAt > microtime(true)) {
                time_sleep_until($startAt);
            }

            if (! $wizard->accepts($ctx, $payload)) {
                return 'stale';
            }

            return implode(',', array_map(static fn (object $reply): string => class_basename($reply), $wizard->handle($ctx, $payload)));
        };
    }

    return $tasks;
}

it('saves one radar when eight rows press save on one review at once', function (): void {
    config(['cache.default' => 'database', 'telegram.conversation.store' => 'database']);
    $user = User::factory()->create(['telegram_user_id' => 700000201, 'bot_chat_state' => BotChatState::Active]);
    $state = WizardState::begin('create');
    $state->filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long', 'types' => ['apartment'], 'price_max' => 600], forRadar: true);
    $state->answered = ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets'];
    $state->step = StepGraph::END;
    $store = ConversationStore::for($user->id);
    $conversation = $store->begin(ConversationKind::WizardNew, 501, $state->toData());
    $state->writeTo($conversation);
    $store->update($conversation);

    $answers = concurrently(wizardSaveRaceTasks($user->id, $conversation->sid, 501));
    $saved = array_values(array_filter($answers, static fn (string $answer): bool => $answer === 'Toast,EditMessage,SendSticker,QueueJob'));

    expect($saved)->toHaveCount(1)
        ->and(array_values(array_diff($answers, $saved)))->each->toBe('SilentAnswer')
        ->and(Radar::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($store->current())->toBeNull();
});
