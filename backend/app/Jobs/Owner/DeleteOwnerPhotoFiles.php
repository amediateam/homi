<?php

namespace App\Jobs\Owner;

use App\Services\Owner\OwnerOriginals;
use App\Services\Owner\PublicPhotoWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Deletes again what the storage would not delete (WP-70, the review of the owner cabinet; KI-27): the public copies
 * under one token, or one original of the private disk. The row that named them is gone or names others by then, so
 * without this job a single storage error would leave the photos of a held, withdrawn or erased listing online for
 * good. It fails while the storage refuses, and its last failure stays in `failed_jobs`; `owner:sweep-photos` finds
 * the public copies then. The payload holds the random token or the key of the object, nothing of a person.
 */
class DeleteOwnerPhotoFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 21600];

    private function __construct(public readonly ?string $token, public readonly ?string $original)
    {
        $this->onQueue((string) config('media.queue', 'media'));
        $this->afterCommit();
    }

    public static function copies(string $token): self
    {
        return new self($token, null);
    }

    public static function original(string $key): self
    {
        return new self(null, $key);
    }

    public function handle(OwnerOriginals $originals): void
    {
        $deleted = ($this->token === null || PublicPhotoWriter::erase($this->token))
            && ($this->original === null || $originals->release($this->original));

        if (! $deleted) {
            throw new RuntimeException('The storage did not delete the files of an owner photo.');
        }
    }
}
