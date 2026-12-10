<?php

use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Enums\Telegram\ConversationKind;
use App\Enums\Tenant;
use App\Events\Radar\RadarSaved;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\SendStarterList;
use App\Models\Radar;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Conversations\RadarWizard\SaveRadar;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54 step 13, feature test 9: `✅ Сохранить` (BOT-051, BR-BOT-064, SEC-REQ-015). One press: the toast TXT-BOT-075,
 * the review edited into TXT-BOT-034 with `📡 Радар` · `➕ Новый радар`, the sticker, then the starter job; a second
 * press — a retry of the row, a later row, or one that meets the lock — writes nothing more and edits nothing more;
 * `RadarLimit` answers the alert and leaves the review; `existing` answers the toast and `📡 Открыть радар`; any other
 * failure answers `bot.common.error`. Run with the servers' radar settings: the chat required, the starter on.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
    config(['radar.require_chat' => true, 'radar.starter_enabled' => true, 'telegram.assets.stickers.radar_saved' => ['set' => 'HomiTestSet', 'index' => 1]]);
    Cache::forever('bot:asset:123456789:radar_saved', 'radar-sticker-file');
});

/** The listing source of a save: the flow, `$matches` starter candidates, their previews. */
function saveSource(int $matches = 3): FakeListingSource
{
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
    $source->withItems($matches === 0 ? [] : array_fill_keys(range(200001, 200000 + $matches), []));
    $source->previewsFromItems = true;

    return $source;
}

/** A review of rent_long: a flat, any rooms, the whole city, up to $600, all listings, a family, pets any. */
function saveReview(string $user = 'A'): Conversation
{
    return WizardHarness::drive(conversation($user), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно');
}

const SAVE_ROWS = ['🏠 Аренда · квартира', '📍 Ташкент целиком', '💰 до $600/мес', '👤 все объявления', '👥 для семьи'];

/** Runs one update through the router as the job would for the ledger row. */
function saveRow(array $update, int $row): void
{
    app(UpdateRouter::class)->process($update, (new TelegramUpdate)->forceFill(['id' => $row, 'update_id' => $update['update_id']]));
}

it('saves the radar: toast, the saved message with its buttons, the sticker, then the starter list', function (): void {
    saveSource(3);
    $chat = saveReview();
    $messageId = WizardHarness::store()->current()?->messageId;

    $chat->press('bot.review.save')
        ->expectToast('bot.toasts.saved')
        ->expectEdit(['parts' => ['bot.radar.saved', ...SAVE_ROWS, ['bot.radar.saved_matches', ['n' => '3']]]], [['bot.radar.open_list', 'bot.buttons.new_radar']])
        ->expectSticker('radar_saved');
    WizardHarness::skip($chat);

    $radar = Radar::query()->sole();
    $keyboard = collect($chat->api()->calls())->first(fn (array $call): bool => $call[0] === 'editMessageText' && str_contains((string) $call[1]['text'], '✅ Радар включён'))[1]['reply_markup']['inline_keyboard'];

    expect($radar)->active->toBeTrue()->mode->toBe(RadarMode::Instant)->entry->toBe('bot_wizard')
        ->and($radar->user_id)->toBe(User::query()->sole()->id)
        ->and($radar->searchFilters()->toArray())->toMatchArray(['deal' => 'rent_long', 'types' => ['apartment'], 'price_max' => 600, 'tenant' => 'family'])
        ->and(array_column($keyboard[0], 'callback_data'))->toBe(['k1:sb:0:ls', 'k1:nw'])
        ->and(WizardHarness::store()->current())->toBeNull()
        ->and($chat->api()->methods())->toContain('sendSticker');

    $methods = array_column($chat->api()->calls(), 0);
    $sticker = array_search('sendSticker', $methods, true);
    $list = collect($chat->api()->calls())->search(fn (array $call): bool => $call[0] === 'sendMessage' && str_contains((string) $call[1]['text'], '🗂'));

    expect($list)->toBeGreaterThan($sticker)
        ->and($messageId)->not->toBeNull();
});

it('dispatches the starter job after the sticker, through the responder', function (): void {
    Queue::fake([SendStarterList::class]);
    saveSource(2);
    $chat = saveReview();
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    Queue::assertPushedOn('telegram', SendStarterList::class, static fn (SendStarterList $job): bool => $job->numbers === [200001, 200002] && $job->withTip
        && $job->radarId === Radar::query()->sole()->id && $job->userId === User::query()->sole()->id);
    Queue::assertPushed(SendStarterList::class, 1);
});

it('says nothing matches yet when the starter is empty, and sends no list', function (): void {
    Queue::fake([SendStarterList::class]);
    saveSource(0);
    $chat = saveReview();

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved')
        ->expectEdit(['parts' => ['bot.radar.saved', ...SAVE_ROWS, 'bot.radar.saved_none']], [['bot.radar.open_list', 'bot.buttons.new_radar']])
        ->expectSticker('radar_saved');

    Queue::assertPushed(SendStarterList::class, static fn (SendStarterList $job): bool => $job->numbers === [] && $job->withTip);
});

function fillRadarWrites(int $userId): void
{
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit(RadarWriteLimit::key($userId), 60);
    }
}

it('refuses the save of a new radar as the 31st radar write of a minute: the slow-down toast, no radar; the next minute saves', function (): void {
    saveSource(3);
    $chat = saveReview();
    fillRadarWrites(WizardHarness::userId());

    $chat->press('bot.review.save')->expectToast('bot.common.slow_down')->expectNothing();

    expect(Radar::query()->count())->toBe(0)
        ->and(RateLimiter::attempts(RadarWriteLimit::key(WizardHarness::userId())))->toBe(30);

    RateLimiter::clear(RadarWriteLimit::key(WizardHarness::userId()));
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');

    expect(Radar::query()->count())->toBe(1)
        ->and(RateLimiter::attempts(RadarWriteLimit::key(WizardHarness::userId())))->toBe(1);
});

it('creates one radar and edits once for two presses of save', function (): void {
    saveSource(3);
    $chat = saveReview();
    $sid = (string) WizardHarness::store()->current()?->sid;
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);
    $calls = count($chat->api()->calls());

    $chat->pressData(CallbackCodec::encode('wz', $sid, 'sv'))->expectSilent();

    expect(Radar::query()->count())->toBe(1)
        ->and(count($chat->api()->calls()))->toBe($calls + 1);
});

it('answers silently and writes nothing while another press holds the save lock', function (): void {
    saveSource(3);
    $chat = saveReview();
    $sid = (string) WizardHarness::store()->current()?->sid;
    $lock = Cache::lock(SaveRadar::lockKey(WizardHarness::userId(), $sid), 10);
    expect($lock->get())->toBeTrue();

    $chat->press('bot.review.save')->expectSilent();

    expect(Radar::query()->count())->toBe(0)
        ->and(WizardHarness::state()?->step)->toBe('review');
    $lock->release();
});

it('answers a retry of the saving row as its first run did, without a second radar or list', function (): void {
    saveSource(3);
    $chat = saveReview();
    $conversation = WizardHarness::store()->current();
    $update = (new UpdateFactory(900_000_101))->callback("k1:wz:{$conversation?->sid}:sv", $conversation?->messageId);
    $api = $chat->api();
    $before = count($api->calls());

    saveRow($update, 9101);
    $first = array_slice($api->calls(), $before);
    Cache::forget('bot:replies:9101');
    saveRow($update, 9101);
    $second = array_slice($api->calls(), $before + count($first));
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(1)
        ->and(array_column($second, 0))->toBe(['answerCallbackQuery', 'editMessageText', 'sendSticker'])
        ->and($second[1][1])->toBe($first[1][1])
        ->and(collect($first)->filter(fn (array $call): bool => $call[0] === 'sendMessage' && str_contains((string) $call[1]['text'], '🗂'))->count())->toBe(1);
});

it('refuses the radar over the limit with the alert and keeps the review', function (bool $total): void {
    saveSource(0);
    config($total ? ['radar.max' => 10, 'radar.max_total' => 2] : ['radar.max' => 2]);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    foreach (['sale', 'rent_daily'] as $deal) {
        app(RadarService::class)->create($user, app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => $deal], forRadar: true), new RadarCreateContext('filters'));
    }
    $chat = saveReview();
    $review = WizardHarness::lastText($chat);

    $chat->press('bot.review.save')->expectAlert([$total ? 'bot.radar.limit_total' : 'bot.radar.limit_reached', ['n' => '2']]);

    expect(Radar::query()->count())->toBe(2)
        ->and(WizardHarness::state()?->step)->toBe('review')
        ->and(WizardHarness::lastText($chat))->toBe($review);
})->with(['active' => false, 'total' => true]);

it('answers a retry of a row that was refused as its first run did, although the limit has room by then', function (): void {
    saveSource(0);
    config(['radar.max' => 1]);
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    $other = app(RadarService::class)->create($user, app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'sale'], forRadar: true), new RadarCreateContext('filters'));
    $chat = saveReview();
    $conversation = WizardHarness::store()->current();
    $update = (new UpdateFactory(900_000_102))->callback("k1:wz:{$conversation?->sid}:sv", $conversation?->messageId);
    $api = $chat->api();
    $before = count($api->calls());

    saveRow($update, 9102);
    app(RadarService::class)->delete($user, $other->radar);
    Cache::forget('bot:replies:9102');
    saveRow($update, 9102);
    $calls = array_slice($api->calls(), $before);
    WizardHarness::skip($chat);

    expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'answerCallbackQuery'])
        ->and($calls[1][1])->toBe($calls[0][1])
        ->and($calls[0][1]['text'])->toBe(BotText::plain('radar.limit_reached', ['n' => '1'], 'ru'))
        ->and(Radar::query()->count())->toBe(0)
        ->and(WizardHarness::state()?->step)->toBe('review');
});

it('answers the same conditions again with the toast and the button of the existing radar', function (): void {
    saveSource(0);
    $chat = saveReview();
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);
    $radar = Radar::query()->sole();

    $chat->send('/new');
    WizardHarness::skip($chat);
    WizardHarness::then($chat, 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно');
    $calls = count($chat->api()->calls());

    $chat->press('bot.review.save')->expectToast('bot.radar.twin_exists')
        ->expectEdit(['parts' => ['bot.radar.saved', ...SAVE_ROWS]], [['bot.radar.open']]);
    $chat->expectNothing();

    $edit = $chat->api()->calls()[$calls + 1][1];

    expect($edit['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:sb:'.$radar->id.':op')
        ->and(Radar::query()->count())->toBe(1)
        ->and(array_column(array_slice($chat->api()->calls(), $calls), 0))->not->toContain('sendSticker')
        ->and(WizardHarness::store()->current())->toBeNull();
});

it('treats a paused twin as created: switched on, the saved message, the sticker', function (): void {
    saveSource(0);
    $chat = saveReview();
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);
    Radar::query()->update(['active' => false, 'paused_at' => now()]);

    $chat->send('/new');
    WizardHarness::skip($chat);
    WizardHarness::then($chat, 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', 'до $600', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно');

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved')
        ->expectEdit(['parts' => ['bot.radar.saved', ...SAVE_ROWS, 'bot.radar.saved_none']], [['bot.radar.open_list', 'bot.buttons.new_radar']])
        ->expectSticker('radar_saved');
    WizardHarness::skip($chat);

    expect(Radar::query()->sole()->active)->toBeTrue();
});

it('answers any other failure with the error toast, writes nothing and keeps the review', function (): void {
    saveSource(0);
    $chat = saveReview();
    DB::statement('ALTER TABLE radars RENAME TO radars_away');

    $chat->press('bot.review.save')->expectToast('bot.common.error');
    DB::statement('ALTER TABLE radars_away RENAME TO radars');

    expect(Radar::query()->count())->toBe(0)
        ->and(WizardHarness::state()?->step)->toBe('review');
});

it('answers the outdated alert for a save on an older review', function (): void {
    saveSource(0);
    $chat = saveReview();
    $old = (string) WizardHarness::store()->current()?->sid;
    $chat->send('/new');
    WizardHarness::skip($chat);

    $chat->pressData(CallbackCodec::encode('wz', $old, 'sv'))->expectAlert('TXT-BOT-039');
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(0);
});

it('answers a save with an argument as outdated', function (): void {
    saveSource(0);
    $chat = saveReview();
    $sid = (string) WizardHarness::store()->current()?->sid;

    $chat->pressData(CallbackCodec::encode('wz', $sid, 'sv', 'x'))->expectAlert('TXT-BOT-039');
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(0);
});

it('passes the filters through the normaliser and the applied relax code to the service', function (): void {
    saveSource(0);
    $chat = saveReview();
    $state = WizardHarness::state();
    $state->relaxed = 'with_agents';
    $conversation = WizardHarness::store()->current();
    $state->writeTo($conversation);
    WizardHarness::store()->update($conversation);

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect(Radar::query()->sole()->relax_code)->toBe('with_agents');
});

it('passes no relax code the context would refuse', function (): void {
    saveSource(0);
    $chat = saveReview();
    $state = WizardHarness::state();
    $state->relaxed = 'With.Agents';
    $conversation = WizardHarness::store()->current();
    $state->writeTo($conversation);
    WizardHarness::store()->update($conversation);

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect(Radar::query()->sole()->relax_code)->toBeNull();
});

it('shows and stores the tenant of a daily rent (DEC-128, WP-64)', function (): void {
    saveSource(0);
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_daily', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.wizard.tenant.women');

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);
    $saved = collect($chat->api()->calls())->last(fn (array $call): bool => $call[0] === 'editMessageText')[1]['text'];

    expect($saved)->toContain('👥 для девушек')
        ->and(Radar::query()->sole()->searchFilters()->tenant)->toBe(Tenant::Women);
});

it('announces the bot save once and queues one starter list, with the listener of RadarSaved live', function (): void {
    Queue::fake([SendStarterList::class]);
    $announced = 0;
    Event::listen(RadarSaved::class, static function () use (&$announced): void {
        $announced++;
    });
    saveSource(2);
    $chat = saveReview();
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect($announced)->toBe(1);
    Queue::assertPushed(SendStarterList::class, 1);
});

it('holds the save lock while a save runs past ten seconds, for longer than the update job may live', function (): void {
    $source = saveSource(2);
    $chat = saveReview();
    $sid = (string) WizardHarness::store()->current()?->sid;
    $free = null;
    $source->before = function (string $method) use (&$free, $sid): void {
        if ($method === 'feed' && $free === null) {
            $this->travel(26)->seconds();
            $free = Cache::lock(SaveRadar::lockKey(WizardHarness::userId(), $sid), 1)->get();
        }
    };

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect($free)->toBeFalse()
        ->and((new ReflectionProperty(ProcessTelegramUpdateJob::class, 'timeout'))->getDefaultValue())->toBeLessThan(26);
});

it('answers a retry of the saving row whose run died after its memo with the saved answer, not «existing»', function (): void {
    saveSource(2);
    $chat = saveReview();
    $conversation = WizardHarness::store()->current();
    $key = 'bot:conv:'.app(TelegramBotIdentity::class)->id().':'.User::query()->sole()->id;
    $raw = Cache::get($key);
    $update = (new UpdateFactory(900_000_103))->callback("k1:wz:{$conversation?->sid}:sv", $conversation?->messageId);
    $api = $chat->api();

    saveRow($update, 9103);
    Cache::forget('bot:wz:saved:'.User::query()->sole()->id.':'.$conversation?->sid);
    Cache::put($key, $raw);
    Cache::forget('bot:replies:9103');
    $before = count($api->calls());
    saveRow($update, 9103);
    $second = array_slice($api->calls(), $before);
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(1)
        ->and(array_column($second, 0))->toBe(['answerCallbackQuery', 'editMessageText', 'sendSticker'])
        ->and($second[0][1]['text'])->toBe(BotText::plain('toasts.saved', [], 'ru'))
        ->and(WizardHarness::store()->current())->toBeNull();
});

it('treats the radar a run of this review wrote before it failed as saved by it: the saved message, the list, the tip', function (): void {
    saveSource(2);
    $chat = saveReview();
    $failed = false;
    Event::listen(RadarSaved::class, static function () use (&$failed): void {
        if (! $failed) {
            $failed = true;

            throw new RuntimeException('The worker died after the write.');
        }
    });

    $chat->press('bot.review.save')->expectToast('bot.common.error');
    expect(Radar::query()->count())->toBe(1);

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved')
        ->expectEdit(['parts' => ['bot.radar.saved', ...SAVE_ROWS, ['bot.radar.saved_matches', ['n' => '2']]]], [['bot.radar.open_list', 'bot.buttons.new_radar']])
        ->expectSticker('radar_saved');
    $calls = $chat->api()->calls();
    WizardHarness::skip($chat);
    $texts = array_map(static fn (array $call): string => (string) ($call[1]['text'] ?? ''), array_filter($calls, static fn (array $call): bool => $call[0] === 'sendMessage'));

    expect(Radar::query()->count())->toBe(1)
        ->and(count(array_filter($texts, static fn (string $text): bool => str_starts_with($text, '🗂 Уже есть за последние 3 дня: 2'))))->toBe(1)
        ->and(count(array_filter($texts, static fn (string $text): bool => str_starts_with($text, '💡'))))->toBe(1);
});

it('answers a save pressed on a review seeded to edit a radar as outdated, and creates nothing', function (): void {
    saveSource(0);
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    $messageId = WizardHarness::store()->current()?->messageId;
    $filters = app(SearchFiltersNormaliser::class)->normalise(['city' => 'tashkent', 'deal' => 'rent_long', 'types' => ['apartment'], 'price_max' => 600], forRadar: true);
    $state = WizardState::seeded($filters, 'edit_radar', StepGraph::END, ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets']);
    $state->step = StepGraph::END;
    $conversation = WizardHarness::store()->begin(ConversationKind::WizardEdit, $messageId, $state->toData(), (string) Str::ulid());
    $state->writeTo($conversation);
    WizardHarness::store()->update($conversation);

    $chat->pressData(CallbackCodec::encode('wz', $conversation->sid, 'sv'))->expectAlert('TXT-BOT-039');
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(0);
});

it('turns the saved message into the radar list on its radar button (WP-55)', function (): void {
    saveSource(0);
    $chat = saveReview();
    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    $chat->pressOn(0, 'bot.radar.open_list')->expectSilent()->expectEdit(['parts' => [['bot.subs.list_title', ['k' => '1', 'max' => '10']], 'bot.subs.list_hint']]);
    WizardHarness::skip($chat);
});

it('passes the chat check of the servers\' settings for a user of the bot', function (): void {
    saveSource(0);
    $chat = saveReview();

    expect(User::query()->sole()->bot_chat_state)->toBe(BotChatState::Active);

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect(Radar::query()->count())->toBe(1);
});
