<?php

namespace App\Jobs\Photos;

use App\Enums\ChannelPhotoStatus;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\ChannelListingPhoto;
use App\Services\Photos\ChannelPhotoWriter;
use App\Services\Photos\PhotoDownloader;
use App\Services\Photos\PhotoFailure;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

class FetchChannelPhoto implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 150;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly string $photoId)
    {
        $this->onQueue(Config::string('media.queue'));
    }

    public function uniqueId(): string
    {
        return $this->photoId;
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->photoId))->expireAfter(180)->dontRelease()];
    }

    public function handle(PhotoDownloader $downloader, ChannelPhotoWriter $writer): void
    {
        if (Config::array('photos.hosts') === []) {
            return;
        }

        $photo = ChannelPhotoWriter::pending($this->photoId)->first();
        if ($photo === null) {
            // Settled by an earlier attempt, which may have ended before it could queue this.
            $this->matchAgain();

            return;
        }

        $copied = false;
        try {
            $bytes = $downloader->download($photo->source_url);
            if ($bytes !== null) {
                $copied = $writer->write($photo, $bytes);
            }
        } catch (Throwable $e) {
            // Anything unforeseen, such as an outage of the storage, is tried again; its message is never kept.
            $failure = $e instanceof PhotoFailure ? $e : new PhotoFailure('processing', true);

            if ($failure->retryable && $this->attempts() < $this->tries) {
                Log::warning('photos.retry', ['photo' => $this->photoId, 'reason' => $failure->reason]);
                $this->release($this->backoff[$this->attempts() - 1]);
                $this->count('retried');

                return;
            }

            $this->markFailed($failure->reason, $photo->source_key);

            return;
        }

        if ($copied) {
            $this->count('copied');
        }

        // Outside the try: a queue that is out must not count against a photo already written.
        $this->matchAgain();
    }

    public function failed(?Throwable $exception): void
    {
        $this->markFailed('job_failed');
    }

    private function markFailed(string $reason, ?string $key = null): void
    {
        $pending = ChannelPhotoWriter::pending($this->photoId);
        if ($key !== null) {
            $pending->where('source_key', $key);
        }

        if ($pending->update(['status' => ChannelPhotoStatus::Failed]) > 0) {
            Log::warning('photos.failed', ['photo' => $this->photoId, 'reason' => $reason]);
            $this->count('failed');
            $this->matchAgain();
        }
    }

    private function count(string $result): void
    {
        app(BotMetrics::class)->increment('channel_photos_total', ['result' => $result]);
    }

    /** The fingerprints say more than the addresses did: look for repeats again after the listing's last photo. */
    private function matchAgain(): void
    {
        $photos = ChannelListingPhoto::query()->whereIn('channel_listing_id', ChannelListingPhoto::query()->whereKey($this->photoId)->select('channel_listing_id'))
            ->get(['channel_listing_id', 'status', 'fingerprint']);
        if (! $photos->contains('status', ChannelPhotoStatus::Pending) && $photos->contains(fn (ChannelListingPhoto $photo): bool => $photo->fingerprint !== null)) {
            MatchChannelListing::dispatch($photos->firstOrFail()->channel_listing_id);
        }
    }
}
