<?php

use App\Enums\OwnerFilter;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Telegram\Callbacks\CallbackCodec;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;

/*
 * WP-54 step 11, feature test 7: the review (BOT-047, TXT-BOT-027 … TXT-BOT-032) and relax (BOT-049). The title, the
 * summary rows, the flow line of the draft (recomputed on every render, LB-BOT-005), «Это много» from ≈20 a day,
 * TXT-BOT-030 when even the base (deal, object, city) is scarce, the relax block and buttons; a relax applies the
 * option's filters, recomputes and the button is gone; the `✏️` buttons follow the branch; a flow source that is down
 * leaves lines 3 … 6 out and the review can still be saved.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
});

/**
 * Answers `flow()`: `$base` for the base filters (no districts, budget, rooms or owner filter), `$week` for anything else,
 * with the options offered for the draft.
 *
 * @param  list<FlowOption>  $options
 */
function reviewFlow(int $week, int $base = 50, array $options = []): FakeListingSource
{
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => $filters->districts === [] && $filters->priceMax === null && $filters->roomsMin === null && $filters->owner === OwnerFilter::Any
        ? new FlowEstimate($base, 7, [])
        : new FlowEstimate($week, 7, $options);

    return $source;
}

/** @param  array<string, mixed>  $raw */
function reviewRelaxOption(string $code, array $raw, ?int $count = 2, string $label = 'Вместе с риелторами'): FlowOption
{
    return new FlowOption($code, $label, '2 в неделю', $count, app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', ...$raw], forRadar: true));
}

/** The sample of `04` §3.7: rent_long, a flat, 2 rooms, Юнусабад and Чиланзар, up to $650, no agents, a family. */
function sampleReview(): Conversation
{
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2', 'Юнусабад', 'Чиланзар', 'Готово (2)', 'bot.wizard.budget.own_amount');
    $chat->send('650');
    WizardHarness::skip($chat);

    return WizardHarness::then($chat, 'Без риелторов', 'bot.wizard.tenant.family');
}

const SAMPLE_ROWS = ['🏠 Аренда · квартира · 2 комн.', '📍 Ташкент · Чиланзар, Юнусабад', '💰 до $650/мес', '👤 без риелторов', '👥 для семьи'];

const RENT_LONG_EDITS = [
    ['bot.review.edit.deal', 'bot.review.edit.object'], ['bot.review.edit.rooms', 'bot.review.edit.area'],
    ['bot.review.edit.budget', 'bot.review.edit.owner'], ['bot.review.edit.tenant', 'bot.review.edit.pets'],
];

it('shows the review of the sample with the flow line, the closing and its keyboard', function (): void {
    reviewFlow(21);
    $chat = sampleReview();

    $chat->press('✅ Не важно')->expectSilent()->expectEdit(
        ['parts' => ['bot.review.title', ...SAMPLE_ROWS, '📡 По последней неделе — ≈3 объявления в день (дубли из разных каналов — одной карточкой).', 'bot.review.closing']],
        [...RENT_LONG_EDITS, ['bot.review.save'], ['bot.wizard.cancel']],
    );

    expect(WizardHarness::state()?->step)->toBe('review');
});

it('marks the save button as the primary one', function (): void {
    reviewFlow(21);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $rows = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['reply_markup']['inline_keyboard'];

    expect($rows[4][0]['style'] ?? null)->toBe('primary')
        ->and($rows[5][0]['callback_data'])->toEndWith(':cx');
});

it('words the flow in its three ways', function (int $week, string $line): void {
    reviewFlow($week);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');

    expect(WizardHarness::lastText($chat))->toContain($line);
})->with([
    'none' => [0, '📡 За последнюю неделю таких объявлений не было'],
    'a week' => [2, '📡 По последней неделе — 2 объявления за неделю'],
    'a day' => [21, '📡 По последней неделе — ≈3 объявления в день'],
]);

it('says «Это много» at 140 a week (20 a day)', function (): void {
    reviewFlow(140);
    $broad = WizardHarness::lastText(WizardHarness::then(sampleReview(), '✅ Не важно'));

    expect($broad)->toContain('Это много: сузьте условия');
});

it('does not say «Это много» at 133 a week', function (): void {
    reviewFlow(133);

    expect(WizardHarness::lastText(WizardHarness::then(sampleReview(), '✅ Не важно')))->not->toContain('Это много');
});

it('says the base is scarce when the deal, object and city alone have at most two a week', function (int $base, bool $shown): void {
    reviewFlow(0, $base);
    $text = WizardHarness::lastText(WizardHarness::then(sampleReview(), '✅ Не важно'));

    expect(str_contains($text, 'Таких объявлений здесь почти нет'))->toBe($shown);
})->with([[2, true], [0, true], [3, false]]);

it('asks the base flow with the deal, object and city only', function (): void {
    $source = reviewFlow(21);
    WizardHarness::then(sampleReview(), '✅ Не важно');
    $asked = array_map(static fn (array $call): array => $call[1]->toArray(), $source->callsOf('flow'));

    expect(collect($asked)->contains(static fn (array $filters): bool => $filters['districts'] === [] && $filters['price_max'] === null && $filters['owner'] === 'any' && $filters['types'] === ['apartment'] && $filters['deal'] === 'rent_long' && $filters['city'] === 'tashkent'))->toBeTrue();
});

it('offers a relax option with its line and button, applies it, recomputes and drops the button', function (): void {
    $source = reviewFlow(1, 50, [reviewRelaxOption('agents', ['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 650, 'tenant' => 'family'])]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');

    expect(WizardHarness::lastText($chat))->toContain('Чтобы приходило больше: • вместе с риелторами — 2 за неделю')
        ->and(WizardHarness::lastKeyboard($chat)[0])->toBe(['✅ Вместе с риелторами']);

    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate($filters->owner === OwnerFilter::Any ? 3 : 1, 7, [reviewRelaxOption('agents', ['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 650, 'tenant' => 'family'])]);
    $chat->press('✅ Вместе с риелторами')->expectSilent();

    expect(WizardHarness::lastText($chat))->toContain('👤 все объявления')
        ->toContain('3 объявления за неделю')
        ->not->toContain('Чтобы приходило больше')
        ->and(WizardHarness::lastKeyboard($chat)[0])->toBe([__('bot.review.edit.deal', [], 'ru'), __('bot.review.edit.object', [], 'ru')])
        ->and(WizardHarness::filters())->toMatchArray(['owner' => 'any', 'tenant' => 'family', 'price_max' => 650])
        ->and(WizardHarness::state()?->relaxed)->toBe('agents');
});

it('labels an option without a catalogue key by its own label, at most three', function (): void {
    $draft = ['deal' => 'rent_long', 'types' => ['apartment']];
    reviewFlow(1, 50, [
        reviewRelaxOption('price', [...$draft, 'price_max' => 900], 4, 'Бюджет до $900'),
        reviewRelaxOption('districts', [...$draft], 9, 'Весь город'),
        reviewRelaxOption('price', [...$draft, 'price_max' => 1000], 5, 'Бюджет до $1 000'),
        reviewRelaxOption('rooms', [...$draft, 'rooms_min' => 1], 6, 'Любые комнаты'),
        reviewRelaxOption('owner', [...$draft, 'owner' => 'owners'], 7, 'Хозяева'),
    ]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');

    expect(array_slice(WizardHarness::lastKeyboard($chat), 0, 3))->toBe([['✅ Бюджет до $900'], ['✅ Весь город'], ['✅ Любые комнаты']])
        ->and(WizardHarness::lastText($chat))->toContain('• Бюджет до $900 — 4 за неделю')
        ->and(WizardHarness::state()?->relaxCodes)->toBe(['price', 'districts', 'rooms']);
});

it('leaves out an option whose filters are the draft itself', function (): void {
    $chat = sampleReview();
    $draft = WizardHarness::filters();
    reviewFlow(1, 50, [new FlowOption('same', 'То же', '1', 1, SearchFilters::fromNormalised([...$draft, 'tenant' => 'family']))]);
    WizardHarness::then($chat, '✅ Не важно');

    expect(WizardHarness::lastText($chat))->not->toContain('Чтобы приходило больше');
});

it('keeps relax codes the conversation store would refuse through the safe encoding', function (): void {
    $code = 'with.agents/'.str_repeat('9', 40);
    reviewFlow(1, 50, [reviewRelaxOption($code, ['deal' => 'rent_long', 'types' => ['apartment']], 3, 'Странный код')]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');

    expect(WizardHarness::state()?->relaxCodes)->toBe([$code])
        ->and(WizardHarness::lastKeyboard($chat)[0])->toBe(['✅ Странный код']);

    $chat->press('✅ Странный код')->expectSilent();

    expect(WizardHarness::filters())->toMatchArray(['districts' => [], 'price_max' => null]);
});

it('re-renders silently for a relax position that was not offered, the draft unchanged', function (string $value): void {
    reviewFlow(1, 50, [reviewRelaxOption('agents', ['deal' => 'rent_long', 'types' => ['apartment']])]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $before = WizardHarness::filters();
    $sid = WizardHarness::store()->current()?->sid;

    $chat->pressData(CallbackCodec::encode('wz', (string) $sid, 'rx', $value))->expectSilent();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->relaxed)->toBeNull();
})->with(['1', '2', 'agents', '0x']);

it('re-renders silently when the source still has the code but no longer offers it', function (string $case): void {
    $draft = ['deal' => 'rent_long', 'types' => ['apartment']];
    $source = reviewFlow(1, 50, [reviewRelaxOption('agents', $draft)]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $before = WizardHarness::filters();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(1, 7, match ($case) {
        'past the three offered' => [
            reviewRelaxOption('price', [...$draft, 'price_max' => 900], 4, 'Бюджет до $900'),
            reviewRelaxOption('rooms', [...$draft, 'rooms_min' => 1], 6, 'Любые комнаты'),
            reviewRelaxOption('owner', [...$draft, 'owner' => 'owners'], 7, 'Хозяева'),
            reviewRelaxOption('agents', $draft),
        ],
        default => [new FlowOption('agents', 'Вместе с риелторами', '1', 1, SearchFilters::fromNormalised([...$filters->toArray(), 'tenant' => 'family']))],
    });
    $this->travel(61)->seconds();

    $chat->pressData(CallbackCodec::encode('wz', (string) WizardHarness::store()->current()?->sid, 'rx', '0'))->expectSilent();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->relaxed)->toBeNull();
})->with(['past the three offered', 'equal to the draft']);

it('re-renders silently when the offered code is no longer an option of the source', function (): void {
    $source = reviewFlow(1, 50, [reviewRelaxOption('agents', ['deal' => 'rent_long', 'types' => ['apartment']])]);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $before = WizardHarness::filters();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(1, 7, []);
    $this->travel(61)->seconds();

    $chat->press('✅ Вместе с риелторами')->expectSilent();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::lastKeyboard($chat)[0])->toBe([__('bot.review.edit.deal', [], 'ru'), __('bot.review.edit.object', [], 'ru')]);
});

it('caches each flow answer for a minute', function (): void {
    $source = reviewFlow(21);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $asked = count($source->callsOf('flow'));
    $chat->press('bot.review.edit.budget');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);

    expect(count($source->callsOf('flow')))->toBe($asked);

    $this->travel(61)->seconds();
    $chat->press('bot.review.edit.budget');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);

    expect(count($source->callsOf('flow')))->toBe($asked + 2);
});

it('shows the edit buttons of each branch, two per row', function (array $presses, array $edits): void {
    reviewFlow(21);
    $chat = WizardHarness::drive(conversation(), ...$presses);

    expect(WizardHarness::state()?->step)->toBe('review')
        ->and(array_slice(WizardHarness::lastKeyboard($chat), 0, -2))->toBe(array_map(
            static fn (array $row): array => array_map(static fn (string $key): string => __('bot.review.edit.'.$key, [], 'ru'), $row),
            $edits,
        ));
})->with([
    'rent_long flat' => [['bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно', '✅ Все объявления', '✅ Не важно', '✅ Не важно'], [['deal', 'object'], ['rooms', 'area'], ['budget', 'owner'], ['tenant', 'pets']]],
    'rent_long room' => [['bot.wizard.deal.rent_long', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', '✅ Не важно', '✅ Не важно'], [['deal', 'object'], ['area', 'budget'], ['owner', 'tenant'], ['pets']]],
    'rent_daily flat' => [['bot.wizard.deal.rent_daily', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно', '✅ Все объявления', '✅ Не важно'], [['deal', 'object'], ['rooms', 'area'], ['budget', 'owner'], ['tenant']]],
    'rent_daily room' => [['bot.wizard.deal.rent_daily', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', '✅ Не важно'], [['deal', 'object'], ['area', 'budget'], ['owner', 'tenant']]],
    'sale flat' => [['bot.wizard.deal.sale', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно', '✅ Все объявления'], [['deal', 'object'], ['rooms', 'area'], ['budget', 'owner']]],
    'sale land' => [['bot.wizard.deal.sale', 'bot.wizard.object.land', 'Готово (0)', '✅ Не важно', '✅ Все объявления'], [['deal', 'object'], ['area', 'budget'], ['owner']]],
]);

it('leaves the flow lines out while the flow source is down and keeps the save button', function (): void {
    $source = reviewFlow(21, 0, [reviewRelaxOption('agents', ['deal' => 'rent_long', 'types' => ['apartment']])]);
    $source->failure = new SourceUnavailable('down');
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');

    expect(WizardHarness::lastText($chat))->toBe(trim((string) preg_replace('/\s+/u', ' ', implode(' ', [__('bot.review.title', [], 'ru'), ...SAMPLE_ROWS, __('bot.review.closing', [], 'ru')]))))
        ->and(WizardHarness::lastKeyboard($chat))->toBe([
            ...array_map(static fn (array $row): array => array_map(static fn (string $key): string => __($key, [], 'ru'), $row), RENT_LONG_EDITS),
            [__('bot.review.save', [], 'ru')], [__('bot.wizard.cancel', [], 'ru')],
        ])
        ->and(WizardHarness::state()?->relaxCodes)->toBe([]);
});

it('shows and keeps the tenant of a daily rent in the draft (DEC-128, WP-64)', function (): void {
    reviewFlow(21);
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_daily', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.wizard.tenant.women');

    expect(WizardHarness::lastText($chat))->toContain('👥 для девушек')
        ->and(WizardHarness::filters()['tenant'])->toBe('women')
        ->and(WizardHarness::state()?->tenant)->toBe('women');
});

it('re-renders the review silently for a second tap on the last step', function (): void {
    reviewFlow(21);
    $chat = WizardHarness::then(sampleReview(), '✅ Не важно');
    $review = WizardHarness::lastText($chat);
    $sid = WizardHarness::store()->current()?->sid;

    $chat->pressData(CallbackCodec::encode('wz', (string) $sid, 's8', 'any'))->expectSilent();

    expect(WizardHarness::lastText($chat))->toBe($review)
        ->and(WizardHarness::state()?->step)->toBe('review');
});

/**
 * A daily-rent review whose flow offers one relax option built from the draft by `$relax` — as legacy's server may
 * build it, without the tenant it keeps for a long rent only (BR-API-029, Q-BOT-027).
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>  $relax
 */
function dailyReviewWithRelax(string $code, string $label, Closure $relax): Conversation
{
    $source = reviewFlow(1);
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(1, 7, [new FlowOption($code, $label, '2 в неделю', 2, SearchFilters::fromNormalised($relax($filters->toArray())))]);

    return WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_daily', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.wizard.tenant.women');
}

it('keeps the tenant of a daily rent when a relax option of the legacy server comes without it (Q-BOT-027)', function (): void {
    $chat = dailyReviewWithRelax('price', 'Бюджет до $100', static fn (array $draft): array => [...$draft, 'price_max' => 100, 'tenant' => null]);

    $chat->press('✅ Бюджет до $100')->expectSilent();

    expect(WizardHarness::filters())->toMatchArray(['price_max' => 100, 'tenant' => 'women'])
        ->and(WizardHarness::state()?->tenant)->toBe('women')
        ->and(WizardHarness::lastText($chat))->toContain('👥 для девушек');
});

it('drops the tenant of a daily rent when the relax option drops the tenant alone', function (): void {
    $chat = dailyReviewWithRelax('tenant', 'Любые жильцы', static fn (array $draft): array => [...$draft, 'tenant' => null]);

    $chat->press('✅ Любые жильцы')->expectSilent();

    expect(WizardHarness::filters()['tenant'])->toBeNull()
        ->and(WizardHarness::state()?->tenant)->toBeNull();
});
