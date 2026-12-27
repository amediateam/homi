<?php

use App\Enums\ChannelPhotoStatus;
use App\Jobs\Matching\MatchChannelListing;
use App\Jobs\Photos\FetchChannelPhoto;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Services\Photos\PhotoDownloader;
use App\Services\Photos\PhotoFingerprint;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

final class FakePhotoDownloader extends PhotoDownloader
{
    /** @var list<string> */
    public array $addresses = ['8.8.8.8'];

    /** @var array<int, mixed> */
    public array $options = [];

    /** @var list<string> */
    public array $chunks = [];

    public int $status = 200;

    public int $error = 0;

    public int $requests = 0;

    public int $chunksRead = 0;

    protected function resolve(string $host): array
    {
        return $this->addresses;
    }

    protected function transfer(#[SensitiveParameter] array $options): array
    {
        $this->requests++;
        $this->options = $options;
        $handle = curl_init();
        if ($handle === false || ! curl_setopt_array($handle, $options)) {
            throw new RuntimeException('Invalid cURL options');
        }
        foreach ($this->chunks as $chunk) {
            $this->chunksRead++;
            if (strlen($chunk) !== $options[CURLOPT_WRITEFUNCTION]($handle, $chunk)) {
                return [$this->status, CURLE_WRITE_ERROR];
            }
        }

        return [$this->status, $this->error];
    }
}

/**
 * @param  positive-int  $width
 * @param  positive-int  $height
 */
function channelPng(int $width = 90, int $height = 80): string
{
    $image = imagecreatetruecolor($width, $height);
    for ($x = 0; $x < $width; $x++) {
        $shade = (int) (255 * (1 - abs(2 * $x / $width - 1)));
        imageline($image, $x, 0, $x, $height - 1, $shade * 0x010101);
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function pendingChannelPhoto(string $url = 'https://media.example.test/file', ?string $key = null): ChannelListingPhoto
{
    return ChannelListingPhoto::factory()->create(['source_url' => $url, 'source_key' => $key ?? hash('sha256', $url)]);
}

function runChannelPhoto(ChannelListingPhoto $photo, int $attempt = 1): FakeJob
{
    $queue = new FakeJob;
    $queue->attempts = $attempt;
    $job = new FetchChannelPhoto($photo->id);
    $job->setJob($queue);
    app()->call([$job, 'handle']);

    return $queue;
}

beforeEach(function (): void {
    config(['photos.hosts' => ['media.example.test'], 'media.disks.public' => 'channel-media']);
    Storage::fake('channel-media');
    app()->singleton(FakePhotoDownloader::class);
    app()->alias(FakePhotoDownloader::class, PhotoDownloader::class);
});

it('pins the request and shares two re-encoded JPEGs with either kind of source key', function (): void {
    $bytes = channelPng(1800, 900);
    $http = app(FakePhotoDownloader::class);
    $http->chunks = [$bytes];
    $first = pendingChannelPhoto(key: hash('sha256', $bytes));
    $second = pendingChannelPhoto();
    runChannelPhoto($first);
    runChannelPhoto($second);
    runChannelPhoto($first);

    $disk = Storage::disk('channel-media');
    $path = (string) $first->refresh()->path;
    $large = (string) $disk->get($path);
    $small = (string) $disk->get(substr($path, 0, -4).'.s.jpg');

    expect($first->status)->toBe(ChannelPhotoStatus::Ready)
        ->and($first->fetched_at)->not->toBeNull()
        ->and($second->refresh()->path)->toBe($path)
        ->and($disk->allFiles())->toHaveCount(2)
        // The form of a media address, from which the Mini App derives the small copy (`images.ts`).
        ->and($path)->toMatch('~^channel/\d{3}/\d{96}\.jpg$~')
        ->and($first->fingerprint)->toMatch('/^[0-9a-f]{16}$/')
        ->and($second->fingerprint)->toBe($first->fingerprint)
        ->and(getimagesizefromstring($large))->toMatchArray([1600, 800, IMAGETYPE_JPEG])
        ->and(getimagesizefromstring($small))->toMatchArray([480, 240, IMAGETYPE_JPEG])
        ->and($http->requests)->toBe(2)
        ->and($http->options)->toMatchArray([
            CURLOPT_RESOLVE => ['media.example.test:443:8.8.8.8'], CURLOPT_USERAGENT => 'HOMI/1.0',
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
        ]);
});

it('pins IPv6 and converts a small image without upscaling or keeping metadata', function (string $format): void {
    $image = app(ImageManager::class)->decodeBinary(channelPng());
    $bytes = (string) $image->encode($format === 'jpeg' ? new JpegEncoder : new WebpEncoder);
    if ($format === 'jpeg') {
        $bytes = substr_replace($bytes, "\xff\xfe".pack('n', 9).'comment', 2, 0);
    }
    $http = app(FakePhotoDownloader::class);
    $http->addresses = ['2606:4700:4700::1111'];
    $http->chunks = [$bytes];
    $photo = pendingChannelPhoto('https://media.example.test:443/file');
    runChannelPhoto($photo);

    expect($photo->refresh()->status)->toBe(ChannelPhotoStatus::Ready)
        ->and($http->options[CURLOPT_RESOLVE])->toBe(['media.example.test:443:[2606:4700:4700::1111]']);
    foreach (Storage::disk('channel-media')->allFiles() as $path) {
        $stored = (string) Storage::disk('channel-media')->get($path);
        expect(getimagesizefromstring($stored))->toMatchArray([90, 80, IMAGETYPE_JPEG])
            ->and($stored)->not->toContain('comment');
    }
})->with(['jpeg', 'webp']);

it('computes a 64-bit horizontal dHash without changing the source', function (): void {
    $image = app(ImageManager::class)->decodeBinary(channelPng());
    expect(app(PhotoFingerprint::class)->hash($image))->toBe('f0f0f0f0f0f0f0f0')
        ->and($image->width())->toBe(90);
});

it('gives a picture without detail no fingerprint', function (): void {
    $plain = imagecreatetruecolor(90, 80);
    imagefill($plain, 0, 0, 0xEEEEEE);
    ob_start();
    imagepng($plain);

    expect(app(PhotoFingerprint::class)->hash(app(ImageManager::class)->decodeBinary((string) ob_get_clean())))->toBeNull();
});

it('rejects an unsafe origin before sending a request', function (string $url, string $address): void {
    $http = app(FakePhotoDownloader::class);
    $http->addresses[] = $address;
    $photo = pendingChannelPhoto($url);
    runChannelPhoto($photo);

    expect($photo->refresh()->status)->toBe(ChannelPhotoStatus::Failed)->and($http->requests)->toBe(0);
})->with([
    ['http://media.example.test/a', '8.8.4.4'],
    ['https://other.example.test/a', '8.8.4.4'],
    ['https://user@media.example.test/a', '8.8.4.4'],
    ['https://media.example.test:444/a', '8.8.4.4'],
    ...array_map(fn (string $ip): array => ['https://media.example.test/a', $ip], [
        '10.0.0.1', '127.0.0.1', '169.254.169.254', '224.0.0.1', '192.0.2.1', '::1', '::ffff:10.1.1.1',
        'fc00::1', 'fe80::1', 'ff02::1', '2001:db8::1',
    ]),
]);

it('rejects bad responses without retrying or publishing', function (string $reason): void {
    $http = app(FakePhotoDownloader::class);
    $bytes = channelPng();
    $http->chunks = [$bytes];
    $photo = pendingChannelPhoto(key: $reason === 'hash' ? str_repeat('0', 64) : null);
    match ($reason) {
        'type' => $http->chunks = ['not a photo'],
        'canvas' => $http->chunks = [substr_replace($bytes, pack('NN', 50000, 50000), 16, 8)],
        'pixels' => config(['photos.max_pixels' => 100]),
        'redirect' => $http->status = 302,
        'missing' => $http->status = 404,
        default => null,
    };

    expect(runChannelPhoto($photo)->isReleased())->toBeFalse()
        ->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Failed)
        ->and($http->requests)->toBe(1)
        ->and(Storage::disk('channel-media')->allFiles())->toBeEmpty();
})->with(['hash', 'type', 'canvas', 'pixels', 'redirect', 'missing']);

it('stops reading on the first chunk over the byte limit', function (): void {
    $http = app(FakePhotoDownloader::class);
    $http->chunks = [channelPng(), 'x', 'never read'];
    config(['photos.max_bytes' => strlen($http->chunks[0])]);
    $photo = pendingChannelPhoto();
    runChannelPhoto($photo);

    expect($http->chunksRead)->toBe(2)->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Failed);
});

it('backs off transient failures and stops after five attempts', function (int $status, int $error): void {
    $http = app(FakePhotoDownloader::class);
    $http->status = $status;
    $http->error = $error;
    $photo = pendingChannelPhoto();
    $delay = 0;
    for ($i = 1; $i <= 4; $i++) {
        $job = runChannelPhoto($photo, $i);
        expect($job->releaseDelay)->toBeGreaterThan($delay)->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Pending);
        $delay = $job->releaseDelay;
    }

    expect(runChannelPhoto($photo, 5)->isReleased())->toBeFalse()
        ->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Failed);
})->with([[503, 0], [429, 0], [0, CURLE_OPERATION_TIMEDOUT]]);

it('leaves a disabled, busy or purged photo alone', function (): void {
    $photo = pendingChannelPhoto();
    config(['photos.hosts' => []]);
    runChannelPhoto($photo);
    config(['photos.hosts' => ['media.example.test']]);
    foreach (range(0, 2) as $slot) {
        Cache::lock("photos:host:media.example.test:{$slot}", 60)->get();
    }
    runChannelPhoto($photo);
    Cache::lock('photos:host:media.example.test:0')->forceRelease();
    $photo->listing()->update(['purged_at' => now()]);
    runChannelPhoto($photo);
    $http = app(FakePhotoDownloader::class);
    expect($http->requests)->toBe(0)->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Pending);
});

it('logs only the photo id and reason on failure', function (): void {
    $photo = pendingChannelPhoto('https://other.example.test/file?private=1');
    Log::expects('warning')->with('photos.failed', ['photo' => $photo->id, 'reason' => 'foreign_host']);
    runChannelPhoto($photo);
});

it('dispatches newest first and includes failures only on request', function (): void {
    Queue::fake();
    pendingChannelPhoto();
    $new = ChannelListing::factory()->create(['posted_at' => now()]);
    $photo = ChannelListingPhoto::factory()->for($new, 'listing')->create();
    $failed = ChannelListingPhoto::factory()->create(['status' => ChannelPhotoStatus::Failed]);
    config(['photos.hosts' => []]);
    expect(Artisan::call('photos:fetch --retry-failed'))->toBe(0);
    Queue::assertNothingPushed();
    config(['photos.hosts' => ['media.example.test']]);
    expect(Artisan::call('photos:fetch --limit=1'))->toBe(0);
    Queue::assertPushedOn('media', FetchChannelPhoto::class, fn (FetchChannelPhoto $job): bool => $job->photoId === $photo->id);
    Queue::assertPushed(FetchChannelPhoto::class, 1);
    expect($failed->refresh()->status)->toBe(ChannelPhotoStatus::Failed);
    expect(Artisan::call('photos:fetch --retry-failed'))->toBe(0);
    expect($failed->refresh()->status)->toBe(ChannelPhotoStatus::Pending);
    Queue::assertPushed(FetchChannelPhoto::class, fn (FetchChannelPhoto $job): bool => $job->photoId === $failed->id);
});

it('sweeps old unreferenced copies only', function (): void {
    $disk = Storage::disk('channel-media');
    ChannelListingPhoto::factory()->ready()->create(['path' => 'channel/ab/keep.jpg']);
    foreach (['channel/ab/keep.jpg', 'channel/ab/keep.s.jpg', 'channel/cd/old.jpg', 'channel/cd/old.s.jpg', 'owner/old.jpg'] as $path) {
        $disk->put($path, 'old');
        touch($disk->path($path), now()->subDays(2)->getTimestamp());
    }
    $disk->put('channel/ab/new.jpg', 'new');
    expect(Artisan::call('photos:sweep'))->toBe(0);
    $disk->assertExists(['channel/ab/keep.jpg', 'channel/ab/keep.s.jpg', 'channel/ab/new.jpg', 'owner/old.jpg']);
    $disk->assertMissing(['channel/cd/old.jpg', 'channel/cd/old.s.jpg']);
});

it('tries again while the storage is out', function (): void {
    app(FakePhotoDownloader::class)->chunks = [channelPng()];
    $photo = pendingChannelPhoto();
    Storage::shouldReceive('disk')->with('channel-media')->andThrow(new RuntimeException('storage at an address'));

    expect(runChannelPhoto($photo)->isReleased())->toBeTrue()
        ->and($photo->refresh()->status)->toBe(ChannelPhotoStatus::Pending);
});

it('leaves no file of a purged listing after the next sweep', function (): void {
    app(FakePhotoDownloader::class)->chunks = [channelPng()];
    $photo = pendingChannelPhoto();
    runChannelPhoto($photo);
    $disk = Storage::disk('channel-media');
    expect($disk->allFiles('channel'))->toHaveCount(2);
    foreach ($disk->allFiles('channel') as $file) {
        touch($disk->path($file), now()->subDays(2)->getTimestamp());
    }
    $photo->listing()->update(['status' => 'withdrawn', 'left_feed_at' => now()->subDays(91)]);

    Artisan::call('intake:purge');
    Artisan::call('photos:sweep');

    expect($disk->allFiles('channel'))->toBe([]);
});

it('looks for repeats again after the last photo of a listing', function (): void {
    Queue::fake();
    app(FakePhotoDownloader::class)->chunks = [channelPng()];
    $first = pendingChannelPhoto();
    $second = ChannelListingPhoto::factory()->for($first->listing, 'listing')->create(['source_url' => 'http://media.example.test/refused']);

    runChannelPhoto($first);
    Queue::assertNothingPushed();

    runChannelPhoto($second);
    Queue::assertPushedOn('ingest', MatchChannelListing::class, fn (MatchChannelListing $job): bool => $job->listingId === $first->channel_listing_id);
});
