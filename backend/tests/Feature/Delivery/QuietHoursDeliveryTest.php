<?php

use App\Models\BotListingMessage;
use App\Models\RadarOutboxItem;
use App\Telegram\Rendering\BotText;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Bot\RadarSending;
use Tests\Support\FakeListingSource;

beforeEach(function (): void {
    $this->bot = RadarSending::bot();
    $this->user = RadarSending::user();
    $this->radar = RadarSending::radar($this->user);
});

it('holds night matches until exactly 08:00 and sends one morning digest', function (array $numbers): void {
    RadarSending::settings($this->user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);
    $match = RadarSending::at('23:30:00');
    $this->travelTo($match);

    foreach ($numbers as $number) {
        RadarSending::plan($this->radar, $number);
    }

    foreach ([$match->addMinute(), $match->addDay()->setTime(3, 0), $match->addDay()->setTime(7, 59)] as $moment) {
        $this->travelTo($moment);
        RadarSending::deliver($this->user);
        $this->bot->assertNothingSent();
    }

    $this->travelTo($match->addDay()->setTime(8, 0));
    RadarSending::deliver($this->user);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and($this->bot->calls()[0][1]['text'])->toContain(BotText::get('digest.header_morning', ['n' => count($numbers)]))
        ->and(BotListingMessage::query()->count())->toBe(count($numbers));
})->with([
    'one held match' => [[100001]],
    'three held matches' => [[100001, 100002, 100003]],
]);

it('orders a morning digest by publication with the newest listing first', function (): void {
    RadarSending::settings($this->user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);
    $match = RadarSending::at('23:30:00');
    $source = FakeListingSource::bind()->withItems([
        100001 => ['posted' => ['label' => '', 'when' => 'today', 'at' => $match->subHour()->toIso8601String()]],
        100002 => ['posted' => ['label' => '', 'when' => 'today', 'at' => $match->toIso8601String()]],
        100003 => ['posted' => ['label' => '', 'when' => 'today', 'at' => $match->subDay()->toIso8601String()]],
    ]);
    $source->previewsFromItems = true;
    $this->travelTo($match);

    foreach ([100001, 100002, 100003] as $number) {
        RadarSending::plan($this->radar, $number);
    }

    $this->travelTo($match->addDay()->setTime(8, 0));
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(BotListingMessage::query()->orderBy('id')->pluck('listing_number')->all())->toBe([100002, 100001, 100003]);
});

it('sends before midnight with a quiet window that starts at midnight', function (): void {
    RadarSending::settings($this->user, ['quiet_hours' => ['from' => 0, 'to' => 9]]);
    $this->travelTo(RadarSending::at('23:59:00'));
    RadarSending::plan($this->radar, 100001);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendPhoto']);
});

it('sends at 21:59 and holds at the inclusive 22:00 boundary', function (): void {
    RadarSending::settings($this->user, ['quiet_hours' => ['from' => 22, 'to' => 8]]);
    $this->travelTo(RadarSending::at('21:59:00'));
    RadarSending::plan($this->radar, 100001);
    RadarSending::deliver($this->user);
    $this->travelTo(RadarSending::at('22:00:00'));
    $held = RadarSending::plan($this->radar, 100002);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendPhoto'])
        ->and($held->fresh()->sent_at)->toBeNull()
        ->and($held->release_at->equalTo(RadarSending::at('08:00:00')->addDay()))->toBeTrue();
});

it('makes no Bot API call for generated match times inside a quiet window', function (): void {
    RadarSending::settings($this->user, ['quiet_hours' => ['from' => 22, 'to' => 8]]);
    $start = RadarSending::at('22:00:00');
    $random = new Randomizer(new Mt19937(57));
    $matches = array_map(fn (): int => $random->getInt(0, 35999), range(100001, 100015));
    sort($matches);

    foreach ($matches as $index => $seconds) {
        $moment = $start->addSeconds($seconds);
        $this->travelTo($moment);
        RadarSending::plan($this->radar, 100001 + $index, $moment);
        RadarSending::deliver($this->user);
        $this->bot->assertNothingSent();
    }

    expect(RadarOutboxItem::query()->whereNull('sent_at')->count())->toBe(15);
});
