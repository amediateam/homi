<?php

namespace App\Console\Commands\Sources;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Legacy\LegacyLandingFiles;
use App\Services\Sources\Legacy\LegacyLandingSource;
use Illuminate\Console\Command;

/** Revalidates the legacy landing files ahead of public API requests. */
final class RefreshLanding extends Command
{
    protected $signature = 'landing:refresh';

    protected $description = 'Revalidate the legacy landing files';

    public function handle(LegacyLandingFiles $files, LegacyLandingSource $landing): int
    {
        if (! $files->isConfigured()) {
            $this->line('Legacy landing origin is unconfigured.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach (LegacyLandingFiles::PATHS as $file => $path) {
            try {
                $landing->refresh($file);
            } catch (SourceUnavailable) {
                $this->error('No usable copy of '.basename($path).'.');
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
