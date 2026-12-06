<?php

use App\Enums\Telegram\ConversationKind;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\RadarWizard\WizardState;
use Illuminate\Support\Str;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;

/*
 * WP-54 step 12, feature test 8: a step edited from the review (BOT-048, BR-BOT-044, BR-BOT-045). `✏️ <шаг>` opens
 * the step in place with its normal header and the current choice ticked; a choice returns to the review, Back
 * returns to an identical review; a deal change resets the budget, drops what the new branch does not ask and opens the
 * object step when the object is not offered; an `ed` for a step the branch does not show re-renders silently. The
 * `edit_radar` mode of WP-55 runs with a fake return target, its draft seeded from a radar's filters with its tenant.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
    FakeListingSource::bind()->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
});

/** A review of rent_long: the object, any rooms (none for a room), the whole city, `$budget`, all listings, a family, pets any. */
function editableReview(string $object = 'bot.wizard.object.flat', string $budget = 'до $600'): Conversation
{
    $presses = $object === 'bot.wizard.object.flat'
        ? ['bot.wizard.deal.rent_long', $object, '✅ Не важно', 'Готово (0)', $budget, '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно']
        : ['bot.wizard.deal.rent_long', $object, 'Готово (0)', $budget, '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно'];

    $chat = WizardHarness::drive(conversation(), ...$presses);
    expect(WizardHarness::state()?->step)->toBe('review');

    return $chat;
}

/** The text and keyboard of the bot's last edit. */
function lastEdit(Conversation $chat): array
{
    $call = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText');

    return [$call[1]['text'], $call[1]['reply_markup'] ?? null];
}

it('opens the rooms step in place with its header and tick, and a choice returns to the review', function (): void {
    $chat = editableReview();

    $chat->press('bot.review.edit.rooms')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '8']], '🏠 Аренда · квартира', 'bot.wizard.rooms.question']],
        [['1', '2', '3', '4+'], ['1–2', '2–3', '✅ Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );

    expect(WizardHarness::state())->mode->toBe('edit_step')->returnTo->toBe('review');

    $chat->press('3')->expectSilent();

    expect(WizardHarness::lastText($chat))->toContain('🏠 Аренда · квартира · 3 комн.')
        ->toContain('📍 Ташкент целиком')
        ->and(WizardHarness::state())->step->toBe('review')->mode->toBe('create')->returnTo->toBeNull()->snapshot->toBeNull();
});

it('returns to a byte-equal review on Back from the budget step', function (): void {
    $chat = editableReview();
    $review = lastEdit($chat);
    $data = WizardHarness::store()->current()?->data ?? [];
    WizardHarness::then($chat, 'bot.review.edit.budget');
    $chat->press('bot.buttons.back')->expectSilent();

    expect(lastEdit($chat))->toBe($review)
        ->and(array_diff_key(WizardHarness::store()->current()?->data ?? [], ['row' => 0, 'out' => 0]))->toBe(array_diff_key($data, ['row' => 0, 'out' => 0]));
});

it('changes the budget from the review with a preset', function (): void {
    $chat = editableReview();
    WizardHarness::then($chat, 'bot.review.edit.budget', 'до $800');

    expect(WizardHarness::lastText($chat))->toContain('💰 до $800/мес')
        ->and(WizardHarness::state())->step->toBe('review')->mode->toBe('create');
});

it('restores the draft the edit changed when Back leaves the object step a deal change opened', function (): void {
    $chat2 = editableReview('bot.wizard.object.commercial', 'до $300');
    $before = lastEdit($chat2);
    WizardHarness::then($chat2, 'bot.review.edit.deal', 'bot.wizard.deal.rent_daily');

    expect(WizardHarness::state())->step->toBe('object')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_daily', 'price_max' => null]);

    $chat2->press('bot.buttons.back')->expectSilent();

    expect(lastEdit($chat2))->toBe($before)
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_long', 'types' => ['commercial'], 'price_max' => 300])
        ->and(WizardHarness::state())->tenant->toBe('family')->mode->toBe('create');
});

it('changes the deal from the review to sale: budget reset, the object step, then the review without the tenant', function (): void {
    $chat = editableReview('bot.wizard.object.room', 'до $300');
    WizardHarness::then($chat, 'bot.review.edit.deal');
    $chat->press('bot.wizard.deal.sale')->expectSilent();

    expect(WizardHarness::state()?->step)->toBe('object')
        ->and(WizardHarness::lastText($chat))->toContain(__('bot.wizard.object.question', [], 'ru'));
    WizardHarness::skip($chat);

    $chat->press('bot.wizard.object.flat')->expectSilent();
    $text = WizardHarness::lastText($chat);

    expect($text)->toContain('🏠 Покупка · квартира')
        ->toContain('💰 любой бюджет')
        ->not->toContain('👥')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'types' => ['apartment'], 'rooms_min' => null, 'price_max' => null, 'tenant' => null])
        ->and(WizardHarness::state())->step->toBe('review')->tenant->toBeNull()->mode->toBe('create');
    WizardHarness::skip($chat);
});

it('keeps the object and drops pets for a daily rent, keeping the tenant (DEC-128)', function (): void {
    $chat = editableReview();
    WizardHarness::then($chat, 'bot.review.edit.pets', 'bot.wizard.pets.allowed');

    expect(WizardHarness::lastText($chat))->toContain('🐾 можно с животными');

    WizardHarness::then($chat, 'bot.review.edit.deal');
    $chat->press('bot.wizard.deal.rent_daily')->expectSilent();

    expect(WizardHarness::state())->step->toBe('review')->tenant->toBe('family')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_daily', 'types' => ['apartment'], 'pets' => false, 'pets_only' => false, 'price_max' => null])
        ->and(WizardHarness::lastText($chat))->toContain('🏠 Посуточно · квартира')->toContain('👥 для семьи')->not->toContain('🐾');
});

it('returns from the area step on «Готово» with the ticked districts', function (): void {
    $chat = editableReview();
    WizardHarness::then($chat, 'bot.review.edit.area', 'Юнусабад', 'Чиланзар');

    expect(WizardHarness::state()?->step)->toBe('area');

    $chat->press('Готово (2)')->expectSilent();

    expect(WizardHarness::lastText($chat))->toContain('📍 Ташкент · Чиланзар, Юнусабад')
        ->and(WizardHarness::state()?->step)->toBe('review');
});

it('returns from the budget step on a typed amount with the review as a new message', function (): void {
    $chat = editableReview();
    WizardHarness::then($chat, 'bot.review.edit.budget', 'bot.wizard.budget.own_amount');
    $chat->send('650');
    $sent = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'sendMessage');
    WizardHarness::skip($chat);

    expect($sent[1]['text'])->toContain('💰 до $650/мес')->toContain(__('bot.review.closing', [], 'ru'))
        ->and(WizardHarness::state())->step->toBe('review')->mode->toBe('create');
});

it('re-renders the review silently for an edit of a step the branch does not show', function (string $step): void {
    $chat = editableReview('bot.wizard.object.room');
    $review = lastEdit($chat);
    $sid = (string) WizardHarness::store()->current()?->sid;

    $chat->pressData(CallbackCodec::encode('wz', $sid, 'ed', $step))->expectSilent();

    expect(lastEdit($chat))->toBe($review)
        ->and(WizardHarness::state())->step->toBe('review')->mode->toBe('create')->snapshot->toBeNull();
})->with(['rooms', 'review', 'nothing']);

it('re-renders the review silently for a stale ed:pets after the deal changed to sale', function (): void {
    $chat = editableReview();
    $sid = (string) WizardHarness::store()->current()?->sid;
    WizardHarness::then($chat, 'bot.review.edit.deal', 'bot.wizard.deal.sale');
    $review = lastEdit($chat);

    $chat->pressData(CallbackCodec::encode('wz', $sid, 'ed', 'pets'))->expectSilent();

    expect(lastEdit($chat))->toBe($review)
        ->and(WizardHarness::state())->step->toBe('review')->mode->toBe('create');
});

it('re-renders the open step silently for a second tap on a review button', function (): void {
    $chat = editableReview();
    $sid = (string) WizardHarness::store()->current()?->sid;
    WizardHarness::then($chat, 'bot.review.edit.rooms');
    $step = lastEdit($chat);

    $chat->pressData(CallbackCodec::encode('wz', $sid, 'ed', 'budget'))->expectSilent();
    expect(lastEdit($chat))->toBe($step);
    WizardHarness::skip($chat);
    $chat->pressData(CallbackCodec::encode('wz', $sid, 'sv'))->expectSilent();

    expect(lastEdit($chat))->toBe($step)
        ->and(WizardHarness::state())->step->toBe('rooms')->mode->toBe('edit_step');
    WizardHarness::skip($chat);
});

it('keeps district codes the store would refuse in the snapshot', function (): void {
    $fixture = WizardHarness::installReview();
    FakeListingSource::bind()->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    $fixture->extra['tashkent'] = [['code' => 'yunus.123456789', 'name' => 'Аа-район']];
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Аа-район', 'Готово (1)', '✅ Не важно', '✅ Все объявления', '✅ Не важно', '✅ Не важно');
    $review = lastEdit($chat);
    WizardHarness::then($chat, 'bot.review.edit.area');

    expect(WizardHarness::state()?->snapshot)->not->toBeNull();

    $chat->press('bot.buttons.back')->expectSilent();

    expect(lastEdit($chat))->toBe($review)
        ->and(WizardHarness::filters()['districts'])->toBe(['yunus.123456789']);
});

it('runs the edit_radar mode with a fake return target and keeps the seeded radar\'s tenant on a change', function (): void {
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    $messageId = WizardHarness::store()->current()?->messageId;
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long', 'types' => ['apartment'], 'price_max' => 600, 'tenant' => 'family', 'owner' => 'no_agents'], forRadar: true);
    $state = WizardState::seeded($filters, 'edit_radar', 'owner', ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets']);
    $state->step = 'budget';
    $conversation = WizardHarness::store()->begin(ConversationKind::WizardEdit, $messageId, $state->toData(), (string) Str::ulid());
    $state->writeTo($conversation);
    WizardHarness::store()->update($conversation);

    $chat->pressData(CallbackCodec::encode('wz', $conversation->sid, 's5', 'any'))->expectSilent();

    expect(WizardHarness::lastText($chat))->toContain(__('bot.radar.edit_step', ['n' => 6, 'm' => 8], 'ru'))
        ->and(WizardHarness::state())->step->toBe('owner')->mode->toBe('edit_radar')->returnTo->toBe('owner')->tenant->toBe('family')
        ->and(WizardHarness::filters())->toMatchArray(['tenant' => 'family', 'price_max' => null, 'owner' => 'no_agents']);
});

it('returns to the fake target unchanged on Back in the edit_radar mode', function (): void {
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    $messageId = WizardHarness::store()->current()?->messageId;
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long', 'types' => ['apartment'], 'price_max' => 600, 'tenant' => 'men'], forRadar: true);
    $state = WizardState::seeded($filters, 'edit_radar', 'owner', ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets']);
    $state->step = 'pets';
    $conversation = WizardHarness::store()->begin(ConversationKind::WizardEdit, $messageId, $state->toData(), (string) Str::ulid());

    $chat->pressData(CallbackCodec::encode('wz', $conversation->sid, 'bk'))->expectSilent();

    expect(WizardHarness::state())->step->toBe('owner')->tenant->toBe('men')
        ->and(WizardHarness::filters())->toMatchArray(['tenant' => 'men', 'price_max' => 600]);
});
