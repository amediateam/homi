<?php

use App\Enums\RadarMode;
use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\TranscribeVoiceQuery;
use App\Models\Radar;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\Transcript;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

/**
 * WP-58 step 8 (DEC-51, L9): the ten registrations that carry the radar mark, and the bot's behaviour while
 * `radar.creation_enabled` is off.
 */
it('marks exactly the ten radar entries of the application registry', function (): void {
    $marked = TelegramServiceProvider::handlers(new HandlerRegistry)->radarMarked();

    expect($marked)->toHaveCount(10)
        ->toEqualCanonicalizing([
            'command:new',
            'command:subs',
            'callback:nw',
            'callback:wz',
            'callback:sb',
            'callback:tp',
            'input:wizard_new:amount',
            'input:wizard_edit:amount',
            'message:text',
            'message:voice',
        ]);
});

it('answers every one of the ten radar-marked registrations with bot.radar.soon while radars are off', function (string $registration): void {
    Http::preventStrayRequests();
    Bus::fake([ParseUserQuery::class, TranscribeVoiceQuery::class]);
    WizardHarness::install();
    $user = RadarScreens::user();
    $store = ConversationStore::for($user->id);
    $chat = conversation();
    $radarsBefore = 0;
    $keptDraft = null;

    if (in_array($registration, ['callback:sb', 'callback:tp', 'input:wizard_edit:amount'], true)) {
        $radar = RadarScreens::radar($user);
        $radarsBefore = 1;
    } else {
        $radar = null;
    }

    if ($registration === 'callback:wz') {
        $chat->send('/new');
        WizardHarness::skip($chat);
        $keptDraft = $store->current()?->toArray();
    } elseif ($registration === 'input:wizard_new:amount') {
        $conversation = $store->begin(ConversationKind::WizardNew, 1001, ['step' => 'budget']);
        $conversation->awaiting = 'amount';
        $store->update($conversation);
        $keptDraft = $store->current()?->toArray();
    } elseif ($registration === 'input:wizard_edit:amount' && $radar !== null) {
        $conversation = $store->begin(ConversationKind::WizardEdit, 1001, ['step' => 'budget'], $radar->id);
        $conversation->awaiting = 'amount';
        $store->update($conversation);
        $keptDraft = $store->current()?->toArray();
    }

    config(['radar.creation_enabled' => false]);

    match ($registration) {
        'command:new' => $chat->send('/new')->expectNew('bot.radar.soon')->expectNothing(),
        'command:subs' => $chat->send('/subs')->expectNew('bot.radar.soon')->expectNothing(),
        'callback:nw' => $chat->pressData('k1:nw')->expectSilent()->expectNew('bot.radar.soon')->expectNothing(),
        'callback:wz' => $chat->pressData(CallbackCodec::encode('wz', (string) ($keptDraft['sid'] ?? ''), 's1', 'rl'))->expectSilent()->expectNew('bot.radar.soon')->expectNothing(),
        'callback:sb' => $chat
            ->pressData(CallbackCodec::encode('sb', (string) $radar?->id, 'op'))->expectSilent()->expectNew('bot.radar.soon')->expectNothing()
            ->pressData('k1:sb:0:ls')->expectSilent()->expectNew('bot.radar.soon')->expectNothing(),
        'callback:tp' => $chat->pressData(CallbackCodec::encode('tp', (string) $radar?->id, 'dg'))->expectSilent()->expectNew('bot.radar.soon')->expectNothing(),
        'input:wizard_new:amount', 'input:wizard_edit:amount' => $chat->send('650')->expectNew('bot.radar.soon')->expectNothing(),
        'message:text' => $chat->send('двушка в Юнусабаде до 600$')->expectNew('bot.radar.soon')->expectNothing(),
        'message:voice' => $chat->sendVoice(5)->expectNew('bot.radar.soon')->expectNothing(),
    };

    expect(Radar::query()->count())->toBe($radarsBefore)
        ->and(DB::table('llm_calls')->count())->toBe(0)
        ->and($store->current()?->toArray())->toBe($keptDraft);

    if ($radar !== null) {
        expect($radar->fresh()?->mode)->toBe(RadarMode::Instant);
    }

    Bus::assertNotDispatched(ParseUserQuery::class);
    Bus::assertNotDispatched(TranscribeVoiceQuery::class);
})->with([
    'command:new',
    'command:subs',
    'callback:nw',
    'callback:wz',
    'callback:sb',
    'callback:tp',
    'input:wizard_new:amount',
    'input:wizard_edit:amount',
    'message:text',
    'message:voice',
]);

it('answers forged or stale radar callbacks with the outdated alert before radar.soon', function (string $data): void {
    WizardHarness::install();
    config(['radar.creation_enabled' => false]);
    $chat = conversation()->known();

    $chat->pressData($data)->expectAlert('bot.stale.alert')->expectKeyboardRemoved()->expectNothing();

    expect(Radar::query()->count())->toBe(0)
        ->and(DB::table('llm_calls')->count())->toBe(0);
})->with([
    'stale wz sid' => 'k1:wz:dead00:s1:rl',
    'bad nw args' => 'k1:nw:extra',
    'bad sb op' => 'k1:sb:01JD8Y7Q3M2N4P5R6S7T8V9W0X:invalid',
    'bad tp op' => 'k1:tp:01JD8Y7Q3M2N4P5R6S7T8V9W0X:invalid',
]);

it('answers the first step of every wizard and radar-screen transcript with bot.radar.soon while radars are off', function (string $name): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    Bus::fake([ParseUserQuery::class, TranscribeVoiceQuery::class]);
    $path = dirname(__DIR__, 2)."/Fixtures/Bot/transcripts/{$name}.json";
    $transcript = Transcript::read($path);
    $conversation = Transcript::start($transcript, $transcript['locale'], radarEnabled: false);
    $radarsBefore = Radar::query()->count();

    Transcript::input($conversation, $transcript['steps'][0]);

    $conversation->expectNew('bot.radar.soon')->expectNothing();

    $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'))->firstOrFail();

    expect(Radar::query()->count())->toBe($radarsBefore)
        ->and(ConversationStore::for($user->id)->current())->toBeNull()
        ->and(DB::table('llm_calls')->count())->toBe(0);

    Bus::assertNotDispatched(ParseUserQuery::class);
    Bus::assertNotDispatched(TranscribeVoiceQuery::class);
})->with([
    'starter-tip',
    'wizard-amount',
    'wizard-area',
    'wizard-rent-daily',
    'wizard-rent-long',
    'wizard-review',
    'wizard-sale',
    'wizard-save',
    'found-poll',
    'radar-card',
    'radar-edit',
    'subs',
]);

it('replays non-radar transcripts unchanged while radars are off', function (string $name): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    $path = dirname(__DIR__, 2)."/Fixtures/Bot/transcripts/{$name}.json";
    $transcript = Transcript::read($path);
    $conversation = Transcript::start($transcript, $transcript['locale'], radarEnabled: false);

    Transcript::replay($conversation, $transcript);
})->with([
    // /start and WP-52
    'start',
    'start-payloads',
    'handoff',
    'language',
    'app',
    'help',
    'ping',
    'reachability',
    // Cards and /fav (WP-53; `card-hide-similar` writes a radar hide rule, covered separately below)
    'card',
    'card-favourite-rented',
    'card-map-photos',
    'card-phone',
    'card-realtor',
    'native-card',
    'fav',
    // /settings, /owner and /privacy (WP-56)
    'settings',
    'owner-verify',
    'owner-remove',
    'privacy',
    'privacy-delete',
    // Owner cabinet and moderation (WP-88, WP-89)
    'owner-new',
    'owner-phone-closed',
    'owner-phone-not-own',
    'owner-phone-not-uz',
    'owner-phone-old-client',
    'owner-phone-rejected',
    'owner-phone-set',
    'request-new',
    'request-give',
    'request-decline-reason',
    'request-undo',
    'request-late',
    'request-closed',
    'request-given-seeker',
    'soft-refusal',
    'flat-let',
    'request-expired',
    'moderation-hold',
    'moderation-held-review',
    'moderation-edited',
]);

it('opens the card and hide submenu while radars are off, but refuses to save a hide rule', function (): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    $transcript = Transcript::read(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/card-hide-similar.json');
    $conversation = Transcript::start($transcript, $transcript['locale'], radarEnabled: false);

    // Steps 0..3 open the card, open the submenu, cancel it, and reopen the submenu unchanged.
    foreach (array_slice($transcript['steps'], 0, 4) as $step) {
        Transcript::input($conversation, $step);

        foreach ($step['out'] ?? [] as $out) {
            $conversation->expectCall($out);
        }

        $conversation->expectNothing();
    }

    // Step 4 presses «📢 Канал @stub_channel_a»: radars are off, so no hide rule is stored.
    Transcript::input($conversation, $transcript['steps'][4]);
    $conversation->expectToast('bot.card.hide.no_radar')
        ->expectKeyboardEdit($transcript['steps'][2]['out'][1]['keyboard'])
        ->expectNothing();

    expect(DB::table('radar_hide_rules')->count())->toBe(0);
});
