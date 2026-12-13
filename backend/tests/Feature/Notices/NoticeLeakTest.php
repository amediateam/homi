<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EraseBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Listeners\Notices\SendSoftRefusal;
use App\Models\ContactRequest;
use App\Services\Owner\OwnerPhone;
use App\Services\Privacy\ErasureService;
use App\Services\Requests\RequestAnswers;
use App\Services\Telegram\Metrics\MetricLabels;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Queue as QueueDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\ClientRequestWatcher;
use Laravel\Telescope\Watchers\EventWatcher;
use Laravel\Telescope\Watchers\ExceptionWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\LogWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('keeps private values out of logs, queue payloads, failures and Telescope across request notices', function (): void {
    Storage::fake('erasure-ledger');
    config([
        'queue.default' => 'database', 'logging.default' => 'null', 'telescope.record_all' => true,
        'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger',
    ]);
    $this->freezeSecond();
    $log = [];
    $payloads = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $entry) use (&$log): void {
        $log[] = [$entry->message, $entry->context];
    });
    Event::listen(JobQueued::class, static function (JobQueued $event) use (&$payloads): void {
        $payloads[] = $event->payload;
    });
    $bot = FakeBotApi::install();
    FakeListingSource::bind()->withItems([]);
    $request = NoticeFixtures::request(700_031_811);
    $seeker = $request->seeker;
    $seeker->forceFill(['telegram_user_id' => 700_022_391])->save();
    $declined = NoticeFixtures::request(700_031_812);
    $expired = NoticeFixtures::request(700_031_813);
    $let = NoticeFixtures::request(700_031_814);
    $requestIds = [$request->id, $declined->id, $expired->id, $let->id];
    $name = 'WP89TabbyName';
    $message = 'WP89UnexpectedMessage';
    $phone = '+998901771681';
    $privateValues = [$name, $message, '700022391', '700031811', '700031812', '700031813', '700031814', $phone, '998901771681', '+998 90 177-16-81'];
    $answers = app(RequestAnswers::class);
    $work = function (string $queue = 'notifications'): void {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0])->assertSuccessful();
    };

    (new QueryWatcher(['slow' => 0]))->register(app());
    (new ClientRequestWatcher(['ignore_hosts' => []]))->register(app());
    (new EventWatcher)->register(app());
    (new ExceptionWatcher)->register(app());
    (new LogWatcher(['level' => 'debug']))->register(app());
    (new JobWatcher)->register(app());
    Telescope::startRecording(loadMonitoredTags: false);

    try {
        ContactRequest::query()->whereKey($requestIds)->update(['seeker_id' => $seeker->id]);
        $request->update(['seeker_first_name' => $name, 'message' => $message]);
        $request->ownerListing->forceFill(['phone' => OwnerPhone::stored($phone)])->save();
        expect($request->ownerListing->fresh()->hasPhone())->toBeTrue();

        ContactRequested::dispatch($request->id);
        $work();
        $this->travel(1)->seconds();
        $answers->answer($request->owner, $request->id, OwnerRequestAction::Give);
        $work();
        $work();

        $answers->answer($declined->owner, $declined->id, OwnerRequestAction::Decline);
        $this->travel(10)->minutes();
        $work('default');
        $work();
        $work();

        $expired->update(['status' => Status::Expired]);
        RequestExpired::dispatch($expired->id);
        $this->travel(1)->seconds();
        $work();

        $let->update(['status' => Status::Cancelled]);
        RequestsCancelledByRent::dispatch($let->owner_listing_id, [$let->id]);
        $this->travel(1)->seconds();
        $work();

        app(ErasureService::class)->erase($seeker, 'bot');
        $bot->answer('editMessageText', FakeBotApi::error(400, 'Bad Request: '.implode(' ', $privateValues)));
        $this->travel(1)->seconds();
        $work();
        $this->travel(2)->hours();
        $this->artisan('notices:sweep-erasing')->assertSuccessful();
        $work();
        DB::table('users')->where('id', $request->owner_id)->exists();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
        QueueDriver::createPayloadUsing(null);
    }

    $copy = implode("\n", array_column(array_column($bot->calls(), 1), 'text'));
    expect($copy)->toContain($name, $message, 'Хозяин готов поговорить', 'Новые квартиры — в приложении.',
        'не ответил вовремя', 'уже сдали', 'Отклик удалён по просьбе пользователя')->not->toContain($phone);
    $entries = DB::table('telescope_entries')->get(['type', 'content']);
    $recordedJobs = $entries->where('type', EntryType::JOB)->map(static fn (object $entry): string => json_decode($entry->content, true)['name']);
    expect($entries->where('type', EntryType::QUERY)->count())->toBeGreaterThan(0)
        ->and($recordedJobs->filter(fn (string $name): bool => str_starts_with($name, 'App\\Jobs\\Notices\\') || str_starts_with($name, 'App\\Listeners\\Notices\\')))->toBeEmpty()
        ->and($entries->where('type', EntryType::CLIENT_REQUEST))->toHaveCount(0);
    $failed = DB::table('failed_jobs')->sole();
    expect($failed->payload)->toContain('EraseBotNotice');
    expect($log)->not->toBeEmpty();
    $queued = implode("\n", $payloads);
    foreach ([SendBotNotice::class, SendSoftRefusal::class, EraseBotNotice::class] as $type) {
        expect($queued)->toContain(json_encode($type, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
    foreach ([$queued, json_encode($log, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $failed->payload, $failed->exception, $entries->pluck('content')->implode("\n")] as $output) {
        expect($output)->not->toContain(...$privateValues)
            ->and(preg_replace('/\D/', '', $output))->not->toContain('998901771681');
    }
});

it('accepts only enumerated notice metric kinds and results', function (): void {
    expect(MetricLabels::field(['kind' => 'request_new', 'result' => 'unknown']))->toBe('kind=request_new,result=unknown');
    expect(fn () => MetricLabels::field(['kind' => 'invented_kind']))->toThrow(InvalidArgumentException::class);
    expect(fn () => MetricLabels::field(['kind' => 'request_new', 'result' => 'invented_result']))->toThrow(InvalidArgumentException::class);
});
