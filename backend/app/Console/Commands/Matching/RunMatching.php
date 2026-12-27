<?php

namespace App\Console\Commands\Matching;

use App\Models\ChannelListing;
use App\Services\Matching\ChannelMatcher;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

#[Signature('matching:run {--dry-run} {--limit=}')]
#[Description('Check listed channel posts for repeats and count matches by rule')]
final class RunMatching extends Command
{
    public function handle(ChannelMatcher $matcher): int
    {
        $limit = $this->option('limit');
        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('Use a positive integer for --limit.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! Config::boolean('matching.enabled')) {
            $this->info('Matching is disabled.');

            return self::SUCCESS;
        }

        $counts = ['phone' => 0, 'group' => 0, 'photos' => 0, 'unmatched' => 0];
        $hidden = [];
        $seen = 0;
        $posts = ChannelListing::query()->whereListed()->select(['id', 'number'])->lazyById(500, 'number');
        foreach ($posts as $post) {
            if (isset($hidden[$post->id])) {
                continue;
            }
            $matches = PersonalWrites::run(fn () => $matcher->match($post->id, $dryRun, $hidden));
            if ($matches === []) {
                $counts['unmatched']++;
            }
            foreach ($matches as $id => $rule) {
                $counts[$rule]++;
                $hidden[$id] = true;
            }
            $seen++;
            if ($limit !== null && $seen >= (int) $limit) {
                break;
            }
        }
        $this->line(($dryRun ? 'dry-run ' : '')."checked={$seen}");
        foreach ($counts as $rule => $count) {
            $this->line("{$rule}={$count}");
        }

        return self::SUCCESS;
    }
}
