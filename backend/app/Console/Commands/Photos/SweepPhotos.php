<?php

namespace App\Console\Commands\Photos;

use App\Enums\MediaVisibility;
use App\Models\ChannelListingPhoto;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

#[Signature('photos:sweep')]
#[Description('Delete channel photos older than a day that no row names.')]
class SweepPhotos extends Command
{
    public function handle(): int
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(MediaVisibility::Public->disk());
        $cutoff = now()->subDay()->timestamp;
        $batch = [];
        $directory = '';
        $failed = 0;

        // Flysystem streams the listing. Laravel's allFiles() would load and sort the entire disk prefix.
        foreach ($disk->getDriver()->listContents('channel', true) as $entry) {
            if (! $entry->isFile() || ($entry->lastModified() ?? $disk->lastModified($entry->path())) >= $cutoff) {
                continue;
            }

            $path = $entry->path();
            if ($batch !== [] && (count($batch) === 400 || $directory !== dirname($path))) {
                $failed += $this->sweep($disk, $directory, $batch);
                $batch = [];
            }
            $directory = dirname($path);
            $batch[$path] = (string) preg_replace('/\.s\.jpg$/D', '.jpg', $path);
        }

        if ($batch !== []) {
            $failed += $this->sweep($disk, $directory, $batch);
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array<string, string>  $batch  file to large copy */
    private function sweep(FilesystemAdapter $disk, string $directory, array $batch): int
    {
        return Cache::lock("photos:files:{$directory}", 120)->block(30, function () use ($disk, $batch): int {
            $keys = array_unique([...array_keys($batch), ...array_values($batch)]);
            $named = ChannelListingPhoto::query()->whereIn('path', $keys)->pluck('path')->flip();
            $failed = 0;
            foreach ($batch as $file => $large) {
                if (! isset($named[$file]) && ! isset($named[$large]) && ! $disk->delete($file)) {
                    $failed++;
                }
            }

            return $failed;
        });
    }
}
