<?php

use App\Console\Commands\Intake\RemovePhone;
use App\Enums\ChannelListingStatus;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\ChannelPhoneDenial;
use App\Models\IntakeEvent;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Models\SourceChannel;
use App\Services\Listings\AuthorKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\IntakeApi;

beforeEach(function (): void {
    Queue::fake();
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    ReferenceCity::factory()->create(['code' => 'tashkent']);
});

/** @param array<string, mixed> $changes */
function privacyPush(Source $source, int $version, #[SensitiveParameter] array $changes = [], bool $run = true): IntakeEvent
{
    $item = IntakeApi::intakeItem(['source_version' => $version] + $changes);
    IntakeApi::pushIntake($source, [$item], 'privacy-'.$version)->assertJsonPath('data.0.status', 'accepted');
    $event = IntakeEvent::query()->whereBelongsTo($source)->where('source_version', $version)->sole();
    if ($run) {
        app()->call([new ProcessIntakeEvent($event->id), 'handle']);
    }

    return $event->refresh();
}

function removeChannelPhone(bool $allow = false, int $exit = 0): void
{
    $stream = fopen('php://memory', 'r+') ?: throw new LogicException('No stream.');
    fwrite($stream, "+998 00 123-45-67\n");
    rewind($stream);
    $command = new RemovePhone;
    $command->setLaravel(app());
    $input = new ArrayInput(['--stdin' => true, '--force' => true, '--allow' => $allow, '--reason' => 'requested', '--by' => 'op'], $command->getDefinition());
    $input->setStream($stream);
    $output = new BufferedOutput;
    expect($command->run($input, $output))->toBe($exit)
        ->and($output->fetch())->not->toContain('998', '123-45', 'phone:');
    fclose($stream);
}

it('erases the main, repeats and skipped contacts, then requires a fresh push after allowing', function (): void {
    $source = Source::factory()->create();
    privacyPush($source, 1);
    $main = ChannelListing::query()->sole();
    privacyPush($source, 2, ['external_id' => 'repeat']);
    ChannelListing::query()->whereKeyNot($main->id)->update(['merged_into_id' => $main->id]);
    privacyPush($source, 3, ['external_id' => 'skipped', 'location' => null,
        'contacts' => [['phone' => '+998001234568'], ['phone' => '+998001234567']]]);
    $kept = privacyPush($source, 4, ['external_id' => 'other', 'contacts' => [], 'text' => null, 'location' => null]);
    Queue::fake();
    removeChannelPhone();

    expect(ChannelListing::query()->where('status', ChannelListingStatus::Withdrawn)->whereNotNull('purged_at')
        ->whereNull('phone')->whereNull('author_key')->whereNull('post_id')->count())->toBe(2)
        ->and(ChannelListingPhoto::query()->count())->toBe(0)
        ->and(IntakeEvent::query()->sole()->id)->toBe($kept->id)
        ->and(OwnerPhoneDenial::query()->count())->toBe(0)
        ->and(OwnerModerationAction::query()->sole()->by)->toBe('op')
        ->and(ChannelPhoneDenial::query()->sole()->last_hit_at)->toBeNull();
    Queue::assertPushed(MatchChannelListing::class, fn (MatchChannelListing $job): bool => $job->listingId === $main->id);

    $denied = privacyPush($source, 5);
    expect($denied->error)->toBe('denied_author')->and($denied->payload)->toBe(['redacted' => 'denied_author'])
        ->and(ChannelPhoneDenial::query()->sole()->last_hit_at)->not->toBeNull()
        ->and($main->refresh()->listed())->toBeFalse();
    expect(privacyPush($source, 6, ['external_id' => 'repost'])->error)->toBe('denied_author')
        ->and(ChannelListing::query()->count())->toBe(2);
    removeChannelPhone(true);
    expect(ChannelPhoneDenial::query()->count())->toBe(0)->and(OwnerModerationAction::query()->count())->toBe(2)
        ->and($main->refresh()->listed())->toBeFalse();
    privacyPush($source, 7);
    expect($main->refresh()->listed())->toBeTrue();
});

it('checks secondary contacts again at processing and purges a previous publication', function (): void {
    $source = Source::factory()->create();
    privacyPush($source, 1, ['contacts' => []]);
    $event = privacyPush($source, 2, ['contacts' => [['phone' => '+998001234568'], ['phone' => '+998001234567']]], false);
    ChannelPhoneDenial::factory()->create(['author_key' => AuthorKey::forPhone('+998001234567')?->key]);
    app()->call([new ProcessIntakeEvent($event->id), 'handle']);

    expect($event->refresh()->error)->toBe('denied_author')->and($event->payload)->toBe(['redacted' => 'denied_author'])
        ->and(ChannelListing::query()->sole()->purged_at)->not->toBeNull()
        ->and(ChannelPhoneDenial::query()->sole()->last_hit_at)->not->toBeNull();
});

it('refuses an unusable secret or a missing operator', function (): void {
    expect(Artisan::call('intake:remove-phone', ['--stdin' => true, '--reason' => 'requested']))->toBe(1);
    config(['contacts.author_key_secret' => 'short']);
    removeChannelPhone(exit: 1);
    expect(ChannelPhoneDenial::query()->count())->toBe(0)->and(OwnerModerationAction::query()->count())->toBe(0);
});

it('erases the channel and redacts before queuing even if it opts in before processing', function (): void {
    $source = Source::factory()->create();
    $post = IntakeApi::intakeItem()['post'];
    $post['channel']['title'] = 'Feed +998001234567';
    privacyPush($source, 1, ['post' => $post]);
    privacyPush($source, 2, ['external_id' => 'queued'], false);
    expect(Artisan::call('intake:channel', ['channel' => '@fake_channel', '--opt-out' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('998001234567')
        ->and(ChannelListing::query()->sole()->purged_at)->not->toBeNull()
        ->and(IntakeEvent::query()->count())->toBe(0);
    $event = privacyPush($source, 3, run: false);
    expect($event->payload)->toBe(['redacted' => 'opted_out']);
    Artisan::call('intake:channel', ['channel' => '@fake_channel', '--opt-in' => true]);
    app()->call([new ProcessIntakeEvent($event->id), 'handle']);
    expect($event->refresh()->error)->toBe('opted_out')->and(ChannelListing::query()->sole()->listed())->toBeFalse();
    privacyPush($source, 4);
    expect(ChannelListing::query()->sole()->listed())->toBeTrue();
});

it('redacts withdrawals with no post when the known channel has opted out', function (): void {
    $source = Source::factory()->create();
    privacyPush($source, 1);
    Artisan::call('intake:channel', ['channel' => '@fake_channel', '--opt-out' => true]);
    $event = privacyPush($source, 2, ['event' => 'withdrawn', 'post' => null]);
    expect($event->payload)->toBe(['redacted' => 'opted_out'])->and($event->error)->toBe('opted_out');
});

it('reserves a channel name for the first source even when its job runs last', function (): void {
    $first = Source::factory()->create();
    $event = privacyPush($first, 1, run: false);
    $post = IntakeApi::intakeItem()['post'];
    $post['channel']['username'] = 'another';
    $post['channel']['title'] = 'Changed';
    privacyPush(Source::factory()->create(), 1, ['post' => $post]);
    app()->call([new ProcessIntakeEvent($event->id), 'handle']);
    $channel = SourceChannel::query()->sole();
    expect($channel->getAttribute('source_id'))->toBe($first->id)
        ->and($channel->username)->toBe('fake_channel')->and($channel->title)->toBe('Fake');
});

it('withdraws silent listings and switched-off sources and purges old posts and denials', function (): void {
    $silent = ChannelListing::factory()->create(['post_url' => 'https://t.me/fake_channel/42']);
    $silent->sourceListing->update(['last_event_at' => now()->subDays(60)]);
    $off = ChannelListing::factory()->create();
    $off->sourceListing->source->update(['is_active' => false]);
    $fresh = ChannelListing::factory()->create();
    Artisan::call('intake:expire');
    expect(Artisan::output())->not->toContain('998001234567')
        ->and($silent->refresh()->left_feed_at)->not->toBeNull()->and($off->refresh()->listed())->toBeFalse()
        ->and($fresh->refresh()->listed())->toBeTrue();

    $silent->update(['left_feed_at' => now()->subDays(91)]);
    ChannelPhoneDenial::factory()->create(['created_at' => now()->subDays(1096)]);
    ChannelPhoneDenial::factory()->create(['created_at' => now()->subDays(2000), 'last_hit_at' => now()->subDays(1096)]);
    $hit = ChannelPhoneDenial::factory()->create(['created_at' => now()->subDays(2000), 'last_hit_at' => now()]);
    Artisan::call('intake:purge');
    expect(Artisan::output())->not->toContain('998001234567')
        ->and($silent->refresh()->post_id)->toBeNull()->and($silent->post_url)->toBeNull()
        ->and(ChannelPhoneDenial::query()->sole()->is($hit))->toBeTrue();
});

it('keeps a landmark within its column when a mask makes it longer', function (): void {
    $location = IntakeApi::intakeItem()['location'];
    $location['landmark'] = str_repeat('a', 240).' 001234567';
    privacyPush(Source::factory()->create(), 1, ['location' => $location]);
    expect(ChannelListing::query()->sole()->landmark)->toHaveLength(255)->not->toContain('1234567');
});

it('leaves a listing in the feed when its event came after the scan', function (): void {
    $listing = ChannelListing::factory()->create();
    $listing->sourceListing->update(['last_event_at' => now()->subDays(61)]);
    $scanned = false;
    DB::listen(function (QueryExecuted $query) use ($listing, &$scanned): void {
        if (! $scanned && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'channel_listings')) {
            $scanned = true;
            $listing->sourceListing->update(['last_event_at' => now()]);
        }
    });
    Artisan::call('intake:expire');
    expect($scanned)->toBeTrue()->and($listing->refresh()->listed())->toBeTrue();
});
