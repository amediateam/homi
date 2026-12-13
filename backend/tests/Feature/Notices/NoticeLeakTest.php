<?php

use App\Events\Requests\ContactRequested;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Services\Telegram\Metrics\MetricLabels;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\QueryWatcher;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('keeps rendered copy and Telegram chat identifiers out of logs, job payloads and stored Telescope entries', function (): void {
    Queue::fake([SendBotNotice::class]);
    config(['logging.default' => 'null', 'telescope.record_all' => true]);
    $log = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$log): void {
        $log[] = [$entry->message, $entry->context];
    });
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $name = 'WP89TabbyName';
    $message = 'WP89UnexpectedMessage';
    $phone = '+998000000081';
    $request->update(['seeker_first_name' => $name, 'message' => "$message $phone"]);
    $chat = (string) $request->owner->telegram_user_id;

    (new QueryWatcher(['slow' => 0]))->register(app());
    Telescope::startRecording(loadMonitoredTags: false);

    try {
        ContactRequested::dispatch($request->id);
        $job = Queue::pushed(SendBotNotice::class)->sole();
        $payload = serialize($job);
        Telescope::recordJob(IncomingEntry::make(['name' => SendBotNotice::class, 'status' => 'processed', 'data' => ['command' => $payload]]));
        NoticeFixtures::send($request->id, $request->owner_id);
        $notice = BotNotice::query()->sole();
        $bot->answer('editMessageText', FakeBotApi::error(400, "Bad Request: $name $message $phone"));
        $this->travel(1)->seconds();
        NoticeFixtures::edit(new EditBotNotice($notice->id, $notice->user_id));
        DB::table('users')->where('id', $request->owner_id)->exists();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    expect($bot->calls()[0][1]['text'])->toContain($name, $message)->not->toContain($phone);
    $entries = DB::table('telescope_entries')->get(['type', 'content']);
    expect($entries->where('type', EntryType::QUERY)->count())->toBeGreaterThan(0)
        ->and($entries->where('type', EntryType::JOB))->toHaveCount(0);

    expect(json_encode($log))->toContain('bot.notice.edit_refused');
    foreach ([$payload, json_encode($log), $entries->pluck('content')->implode("\n")] as $output) {
        expect($output)->not->toContain($name, $message, $phone, $chat);
    }
});

it('accepts only enumerated notice metric kinds and results', function (): void {
    expect(MetricLabels::field(['kind' => 'request_new', 'result' => 'unknown']))->toBe('kind=request_new,result=unknown');
    expect(fn () => MetricLabels::field(['kind' => 'invented_kind']))->toThrow(InvalidArgumentException::class);
    expect(fn () => MetricLabels::field(['kind' => 'request_new', 'result' => 'invented_result']))->toThrow(InvalidArgumentException::class);
});
