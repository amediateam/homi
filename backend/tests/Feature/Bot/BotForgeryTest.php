<?php

use App\Enums\Radar\HideRuleKind;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Providers\TelegramServiceProvider;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

it('rejects forged presses without changing the other account', function (string $action): void {
    Http::preventStrayRequests();
    WizardHarness::install();
    CardFixtures::media();
    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $radar = RadarScreens::radar($victim);
    RadarScreens::rule($radar, HideRuleKind::Channel, 'synthetic_channel');
    $listing = OwnerListing::factory()->for($victim)->active()->create();
    $request = ContactRequest::factory()->on($listing)->create();
    $chat = conversation()->send('/new');
    WizardHarness::skip($chat);
    $chat->as('B')->send('/new');
    WizardHarness::skip($chat);
    $chat->as('A');

    $victimStore = ConversationStore::for($victim->id);
    $foreignSid = $victimStore->current()->sid;
    $ownSid = ConversationStore::for($actor->id)->current()->sid;
    $number = CallbackCodec::toBase36(100001);
    $id = $radar->id;
    [$foreign, $valid, $outside] = match ($action) {
        'lg' => [[$foreignSid], ['en'], ['invalid']],
        'nw', 'nop' => [[$foreignSid], [], ['invalid']],
        'wz' => [[$foreignSid, 's1', 'rl'], [$ownSid, 's1', 'rl'], [$ownSid, 's1', 'invalid']],
        'sb' => [[$id, 'ps'], ['0', 'ls'], [$id, 'invalid']],
        'fp' => [['p', $foreignSid], ['p', 'st'], ['p', 'invalid']],
        'tp' => [[$id, 'dg'], [$id, 'dg'], [$id, 'invalid']],
        'cd' => [[$number, 'hc', $id], [$number, 'map'], [$number, 'fv', 'invalid']],
        'rq' => [[$id, 'gv'], [$request->id, 'gv'], [$request->id, 'invalid']],
        'mo' => [[$id, 'hdy'], [$listing->id, 'hdy'], [$listing->id, 'invalid']],
        'ln' => [[$number, 's', $id], [$number, 'n'], [$number, 'invalid']],
        'fl' => [[$id], ['1'], ['0']],
        'st' => [['q', $foreignSid], ['q', '0'], ['q', '99']],
        'ow' => [[$foreignSid], ['rm'], ['invalid']],
        'pv' => [[$foreignSid], ['dl'], ['invalid']],
    };

    $prefix = 'k1:'.$action.':'.str_repeat('x', 26).':'.str_repeat('x', 26).':';
    $oversized = str_pad($prefix, 65, 'x');
    $presses = [
        'foreign identifier' => CallbackCodec::encode($action, ...$foreign),
        '65 bytes' => $oversized,
        'unknown version' => 'k2'.substr(CallbackCodec::encode($action, ...$valid), 2),
        'outside options' => CallbackCodec::encode($action, ...$outside),
    ];

    if ($action === 'rq' || $action === 'mo') {
        $presses['foreign subject'] = CallbackCodec::encode($action, ...$valid);
    }

    $rows = [
        'users' => ['id', $victim->id],
        'user_settings' => ['user_id', $victim->id],
        'radars' => ['user_id', $victim->id],
        'radar_hide_rules' => ['radar_id', $id],
        'owner_listings' => ['user_id', $victim->id],
        'contact_requests' => ['id', $request->id],
        'bot_notices' => ['user_id', $victim->id],
        'bot_listing_messages' => ['user_id', $victim->id],
        'user_action_log' => ['user_id', $victim->id],
    ];
    $snapshot = fn (): array => array_map(fn (string $table, array $where): array => DB::table($table)->where(...$where)->orderBy($table === 'user_settings' ? 'user_id' : 'id')->get()->map(fn (object $row): array => (array) $row)->all(), array_keys($rows), array_values($rows));
    $before = $snapshot();
    $draft = $victimStore->current()->toArray();
    $api = $chat->api();

    foreach ($presses as $case => $data) {
        $offset = count($api->calls());
        $chat->pressData($data);
        $calls = array_slice($api->calls(), $offset);
        $answers = array_values(array_filter($calls, fn (array $call): bool => $call[0] === 'answerCallbackQuery'));
        Assert::assertCount(1, $answers, "{$action}: {$case}");
        $answer = $answers[0][1];
        $feedback = array_intersect_key($answer, array_flip(['text', 'show_alert']));
        Assert::assertTrue($feedback === [] || $feedback === ['text' => BotText::plain('stale.alert', [], 'ru'), 'show_alert' => true], "{$action}: {$case} produced ".json_encode($feedback));
        foreach ($calls as [$method, $params]) {
            if (isset($params['chat_id'])) {
                Assert::assertSame(UpdateFactory::FIRST_USER_ID, (int) $params['chat_id'], "{$action}: {$case} called {$method} on another chat");
            }
        }

        Assert::assertSame($before, $snapshot(), "{$action}: {$case} changed another user's rows");
        Assert::assertSame($draft, $victimStore->current()?->toArray(), "{$action}: {$case} changed another user's draft");
        WizardHarness::skip($chat);
    }
})->with(TelegramServiceProvider::handlers(new HandlerRegistry)->callbackActions());
