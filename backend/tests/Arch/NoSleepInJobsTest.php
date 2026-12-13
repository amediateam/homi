<?php

use App\Jobs\Middleware\PaceTelegramSends;
use Symfony\Component\Finder\Finder;

it('keeps sleeping calls outside jobs', function (): void {
    foreach (Finder::create()->files()->name('*.php')->in(__DIR__.'/../../app/Jobs') as $file) {
        $source = php_strip_whitespace($file->getPathname());

        expect($source)->not->toMatch('/\b(?:sleep|usleep|time_nanosleep|time_sleep_until)\s*\(/i');

        if (in_array($file->getRelativePath(), ['Middleware', 'Radar'], true)) {
            expect($source)->not->toMatch('/\bSleep\s*::\s*(?:for|until|sleep|usleep)\s*\(/i');
        }
    }
});

it('requires explicit retry budgets on every job using Telegram pacing', function (): void {
    expect(class_exists(PaceTelegramSends::class))->toBeTrue();

    foreach (Finder::create()->files()->name('*.php')->in(__DIR__.'/../../app/Jobs') as $file) {
        if ($file->getBasename('.php') === 'PaceTelegramSends' || ! str_contains($file->getContents(), class_basename(PaceTelegramSends::class))) {
            continue;
        }

        $class = 'App\\Jobs\\'.str_replace('/', '\\', $file->getRelativePathname());
        $job = new ReflectionClass(substr($class, 0, -4));

        expect($job->hasProperty('tries') || $job->hasMethod('tries') || $job->hasMethod('retryUntil'))->toBeTrue();
    }
});
