<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\CardSender;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 2: the delivered-card log `bot_listing_messages` — ids only, one row per chat, message and listing, the
 * radar set null when it goes, the rows gone with the user; the erasure and retention registries name the table.
 */

it('has the columns of the specification and no text column', function (): void {
    expect(Schema::getColumnListing('bot_listing_messages'))->toEqualCanonicalizing([
        'id', 'user_id', 'chat_id', 'message_id', 'listing_number', 'source_channel', 'source_post_id', 'radar_id',
        'origin', 'is_photo', 'is_rich', 'state', 'sent_at', 'edited_at',
    ]);
});

it('casts origin and state to their enums and defaults the state to sent', function (): void {
    $row = BotListingMessage::factory()->create(['origin' => CardOrigin::Fav]);

    expect($row->refresh()->origin)->toBe(CardOrigin::Fav)
        ->and($row->state)->toBe(CardMessageState::Sent)
        ->and($row->is_photo)->toBeBool()
        ->and($row->user)->toBeInstanceOf(User::class);
});

it('keeps one row per chat, message and listing', function (): void {
    $row = BotListingMessage::factory()->create();

    BotListingMessage::factory()->create(['chat_id' => $row->chat_id, 'message_id' => $row->message_id, 'listing_number' => $row->listing_number]);
})->throws(UniqueConstraintViolationException::class);

it('lets one digest message hold several listings', function (): void {
    $row = BotListingMessage::factory()->create();
    BotListingMessage::factory()->create(['user_id' => $row->user_id, 'chat_id' => $row->chat_id, 'message_id' => $row->message_id, 'listing_number' => $row->listing_number + 1]);

    expect(BotListingMessage::query()->count())->toBe(2);
});

it('sets the radar null when the radar is deleted, and goes with the user', function (): void {
    $radar = Radar::factory()->create();
    $row = BotListingMessage::factory()->create(['user_id' => $radar->user_id, 'radar_id' => $radar->id, 'origin' => CardOrigin::Starter]);

    $radar->delete();
    expect($row->refresh()->radar_id)->toBeNull();

    $row->user->delete();
    expect(BotListingMessage::query()->count())->toBe(0);
});

it('is in the erasure and the retention registries', function (): void {
    expect(config('erasure.tables.bot_listing_messages'))->toBe(['strategy' => 'delete', 'column' => 'user_id'])
        ->and(config('retention.tables.bot_listing_messages'))->toHaveKey('rule');
});

it('forgets the chat and message of a card 30 days old, as radar:prune does for deliveries, and deletes failed rows after three days', function (): void {
    Date::setTestNow('2026-12-01 00:00:00');
    $old = BotListingMessage::factory()->create(['sent_at' => now()->subDays(31)]);
    $recent = BotListingMessage::factory()->create(['sent_at' => now()->subDays(29)]);
    $oldFailed = BotListingMessage::factory()->create(['sent_at' => now()->subDays(4), 'message_id' => null, 'state' => CardMessageState::Failed]);
    $newFailed = BotListingMessage::factory()->create(['sent_at' => now()->subDays(2), 'message_id' => null, 'state' => CardMessageState::Failed]);

    $this->artisan('radar:prune')->assertSuccessful();

    expect($old->refresh()->only(['chat_id', 'message_id', 'listing_number']))->toBe(['chat_id' => null, 'message_id' => null, 'listing_number' => $old->listing_number])
        ->and($recent->refresh()->chat_id)->not->toBeNull()
        ->and($recent->message_id)->not->toBeNull()
        ->and(BotListingMessage::query()->whereKey($oldFailed->id)->exists())->toBeFalse()
        ->and(BotListingMessage::query()->whereKey($newFailed->id)->exists())->toBeTrue();
});

it('names radar:prune and the 30-day window of the deliveries in the retention registry', function (): void {
    $rule = config('retention.tables.bot_listing_messages.rule');
    $deliveries = config('retention.tables.radar_deliveries.rule');

    expect($rule)->toMatchArray(['action' => 'null_columns', 'columns' => ['chat_id', 'message_id'], 'column' => 'sent_at', 'executor' => 'radar:prune'])
        ->and($rule['days'])->toBe($deliveries['days'])
        ->and($rule['days'])->toBe(config('delivery.outbox_retention_days'));
});

it('deletes a failed row the sender wrote once it is older than three days', function (): void {
    CardFixtures::media();
    $api = FakeBotApi::install();
    $api->answer('sendPhoto', FakeBotApi::blocked());
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    Date::setTestNow('2026-12-01 00:00:00');

    app(CardSender::class)->send($user, 100001, CardOrigin::Number, locale: 'ru');
    $row = BotListingMessage::query()->sole();

    Date::setTestNow('2026-12-03 23:00:00');
    $this->artisan('radar:prune')->assertSuccessful();
    expect($row->state)->toBe(CardMessageState::Failed)
        ->and($row->sent_at)->not->toBeNull()
        ->and(BotListingMessage::query()->whereKey($row->id)->exists())->toBeTrue();

    Date::setTestNow('2026-12-04 00:00:01');
    $this->artisan('radar:prune')->assertSuccessful();
    expect(BotListingMessage::query()->whereKey($row->id)->exists())->toBeFalse();
});
