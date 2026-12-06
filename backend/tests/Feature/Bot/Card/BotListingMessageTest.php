<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

/*
 * WP-53 step 2: the delivered-card log `bot_listing_messages` — ids only, one row per chat, message and listing, the
 * radar set null when it goes, the rows gone with the user; the erasure and retention registries name the table.
 */

it('has the columns of the specification and no text column', function (): void {
    expect(Schema::getColumnListing('bot_listing_messages'))->toEqualCanonicalizing([
        'id', 'user_id', 'chat_id', 'message_id', 'listing_number', 'source_channel', 'source_post_id', 'radar_id',
        'origin', 'is_photo', 'state', 'sent_at', 'edited_at',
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
        ->and(config('retention.tables.bot_listing_messages'))->toHaveKey('kept');
});
