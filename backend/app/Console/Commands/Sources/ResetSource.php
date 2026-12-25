<?php

namespace App\Console\Commands\Sources;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceManager;
use App\Services\Sources\SourceRule;
use App\Services\Sources\SourceRuleStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use InvalidArgumentException;

/**
 * Removes a part of a rule, after it worked out who answers next. A reset that would leave everyone, or the share it
 * removes, without a usable driver changes nothing without `--force`: the default of a feature may be `stub`, which
 * production refuses, and the method would answer `503` from the next request on. A reset of named users alone always
 * passes: it only puts them back with everyone else. The last line says which driver answers now, whatever happened.
 */
#[Signature('sources:reset
    {feature : A source feature, e.g. source.listings.feed}
    {--share : Remove the share}
    {--user=* : Remove these user ids}
    {--all : Empty the rule: the configured default applies again}
    {--force : Reset even when no driver can answer afterwards (503)}
    {--by= : Who makes the change (required)}
    {--reason= : Why (required)}')]
#[Description('Remove a part of the rule of a source feature; without options, the driver for everyone')]
class ResetSource extends SourceRuleCommand
{
    public function handle(SourceConfig $config, SourceManager $manager, SourceRuleStore $store): int
    {
        $feature = $this->feature($config);
        $audit = $this->audit();
        $userIds = $this->userIds();

        if ($feature === null || $audit === null || $userIds === null) {
            return self::FAILURE;
        }

        $all = (bool) $this->option('all');
        $share = (bool) $this->option('share');
        $guarded = ($all || $share || $userIds === []) && ! $this->option('force');

        try {
            $change = $store->change($feature, function (SourceRule $rule) use ($all, $share, $userIds, $guarded, $manager, $feature): SourceRule {
                $next = self::without($rule, $all, $share, $userIds);

                // Thrown inside the store's transaction, so a refused reset leaves neither a rule nor an audit row.
                return $guarded && $manager->everyoneUnder($feature, $next) === null ? throw new SourceUnavailable : $next;
            }, ...$audit);
        } catch (SourceUnavailable) {
            $this->refuse($feature, $manager);
            $this->answersNow($feature, $manager, $store);

            return self::FAILURE;
        }

        $this->report($change);
        $this->answersNow($feature, $manager, $store);

        return self::SUCCESS;
    }

    /** @param  list<int>  $userIds */
    private static function without(SourceRule $rule, bool $all, bool $share, array $userIds): SourceRule
    {
        if ($all) {
            return new SourceRule;
        }

        if ($share) {
            $rule = $rule->withShare(null);
        }

        if ($userIds !== []) {
            $rule = $rule->withoutUsers($userIds);
        }

        return ! $share && $userIds === [] ? $rule->withEveryone(null) : $rule;
    }

    private function refuse(string $feature, SourceManager $manager): void
    {
        $this->components->error("Nothing changed: after this reset no driver can answer {$feature} here, and the method answers 503.");
        $usable = $manager->usableDrivers($feature);

        $this->line($usable === []
            ? '  No bound driver can be used here.'
            : "  Name a driver instead: php artisan sources:set {$feature} ".implode('|', $usable).' --by=<name> --reason=<text>');
        $this->line('  To reset all the same, repeat the command with --force.');
    }

    /** Which driver answers from the next request on, by the rule that is stored now. */
    private function answersNow(string $feature, SourceManager $manager, SourceRuleStore $store): void
    {
        try {
            $rule = SourceRule::fromStored($store->stored($feature));
        } catch (InvalidArgumentException) {
            $rule = new SourceRule;
        }

        $driver = $manager->everyoneUnder($feature, $rule)?->value;
        $others = array_filter([
            $rule->shareDriver === null ? null : "share of {$rule->sharePercent} %: \"{$rule->shareDriver}\"",
            $rule->users === [] ? null : 'named users with a driver of their own: '.count($rule->users),
        ]);

        $this->line(($driver === null ? "{$feature} now: no driver answers everyone, the method is 503" : "{$feature} now: \"{$driver}\" answers everyone")
            .($others === [] ? '.' : '; '.implode(', ', $others).'.'));
    }
}
