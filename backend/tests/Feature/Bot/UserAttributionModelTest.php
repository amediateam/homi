<?php

use App\Enums\Identity\BotChatState;
use App\Models\User;
use App\Models\UserAttribution;
use Illuminate\Support\Facades\Schema;

/*
 * WP-52, step 3: the table `user_attributions` (one row per `/start` with a storable payload, removed with its user)
 * and the two columns of the per-chat command menu on `users`.
 */

it('stores an attribution row of a user and drops it with the user', function (): void {
    $attribution = UserAttribution::factory()->create();
    $user = $attribution->user;

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->attributions()->sole()->is($attribution))->toBeTrue()
        ->and($attribution->touched_at)->toBeInstanceOf(DateTimeInterface::class);

    $user->delete();

    expect(UserAttribution::query()->count())->toBe(0);
});

it('has the columns of the specification', function (): void {
    expect(Schema::getColumnListing('user_attributions'))->toEqualCanonicalizing([
        'id', 'user_id', 'kind', 'raw_payload', 'source', 'tag', 'seo_lang', 'seo_slice', 'visit_id',
        'listing_number', 'source_channel', 'source_post_id', 'touched_at',
    ])
        ->and(Schema::hasColumns('users', ['bot_commands_locale', 'bot_commands_version']))->toBeTrue();
});

it('starts a user without a command menu of his own and with a chat the bot never wrote to', function (): void {
    $user = User::factory()->create()->fresh();

    expect($user->bot_commands_locale)->toBeNull()
        ->and($user->bot_commands_version)->toBeNull()
        ->and($user->bot_chat_state)->toBe(BotChatState::Never);
});
