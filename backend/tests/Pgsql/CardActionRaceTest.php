<?php

use App\Enums\Personal\HiddenReason;
use App\Enums\Personal\ReportReason;
use App\Models\Favorite;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Models\User;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 part B: one user presses the same card button on ten copies at once (ten ledger rows, ten workers). The writes
 * of WP-44 and WP-45 are idempotent under the race: one favourite, one rented vote with one hidden row, one agent vote,
 * one hide rule; no worker fails.
 */

/** @return list<Closure(): string> */
function cardActionRaceTasks(int $id, string $op, ?string $value): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (range(1, 10) as $copy) {
        $tasks[] = static function () use ($id, $op, $value, $copy, $startAt): string {
            config(['radar.creation_enabled' => true]);
            CardFixtures::media();
            FakeBotApi::install();
            $user = User::query()->findOrFail($id);
            $data = CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), $op, ...($value === null ? [] : [$value]));
            $payload = CallbackCodec::decode($data);

            if (! $payload instanceof CallbackPayload) {
                return 'undecodable';
            }

            $row = 9000 + $copy;
            $ctx = new BotContext($user, 'ru', (int) $user->telegram_user_id, 300 + $copy, $row, 'q-'.$row, IncomingUpdate::fromArray((new UpdateFactory)->callback($data, 300 + $copy), 'homi_test_bot'), app(TelegramBot::class), $row);

            if ($startAt > microtime(true)) {
                time_sleep_until($startAt);
            }

            app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));

            return 'done';
        };
    }

    return $tasks;
}

function cardActionRaceUser(int $telegramId): User
{
    return User::factory()->create(['telegram_user_id' => $telegramId]);
}

it('keeps one favourite when ten copies set it at once', function (): void {
    $user = cardActionRaceUser(700000101);

    expect(array_unique(concurrently(cardActionRaceTasks($user->id, 'fv', '1'))))->toBe(['done'])
        ->and(Favorite::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('keeps one rented vote and one hidden row when ten copies mark it rented at once', function (): void {
    $user = cardActionRaceUser(700000102);

    expect(array_unique(concurrently(cardActionRaceTasks($user->id, 'rt', '1'))))->toBe(['done'])
        ->and(ListingVote::query()->where('user_id', $user->id)->where('reason', ReportReason::Rented->value)->count())->toBe(1)
        ->and(HiddenListing::query()->where('user_id', $user->id)->where('reason', HiddenReason::ReportRented->value)->count())->toBe(1);
});

it('keeps one agent vote when ten copies vote at once', function (): void {
    $user = cardActionRaceUser(700000103);
    ListingRef::factory()->ofAuthor('phone:'.str_repeat('b', 32))->create(['listing_number' => 100001]);

    expect(array_unique(concurrently(cardActionRaceTasks($user->id, 'ag', '1'))))->toBe(['done'])
        ->and(ListingVote::query()->where('user_id', $user->id)->where('reason', ReportReason::Agent->value)->whereNull('withdrawn_at')->count())->toBe(1);
});

it('keeps one hide rule when ten copies hide the channel at once', function (): void {
    $user = cardActionRaceUser(700000104);
    ListingRef::factory()->create(['listing_number' => 100001, 'source_channel' => 'stub_channel_a', 'district_code' => 'yunusobod']);
    $radar = Radar::factory()->create(['user_id' => $user->id]);

    expect(array_unique(concurrently(cardActionRaceTasks($user->id, 'hc', null))))->toBe(['done'])
        ->and(RadarHideRule::query()->where('radar_id', $radar->id)->count())->toBe(1);
});
