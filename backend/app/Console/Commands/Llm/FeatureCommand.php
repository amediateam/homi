<?php

namespace App\Console\Commands\Llm;

use App\Features\LlmQueryParsing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Pennant\Feature;

/**
 * `llm:feature query-parsing on|off|status` (WP-55, SEC-REQ-044): the kill switch of the free-text and voice queries,
 * without a deploy. It writes Pennant's global scope (`Feature::globally()`), which every process reads on its next
 * check; off, `LlmGateway` refuses every gated call before it reaches a provider.
 */
#[Signature('llm:feature
    {feature : query-parsing}
    {state : on, off or status}')]
#[Description('Switch the language-model parsing of free text and voice on or off for everyone, or show its state')]
class FeatureCommand extends Command
{
    /** @var array<string, class-string> */
    private const array FEATURES = ['query-parsing' => LlmQueryParsing::class];

    public function handle(): int
    {
        $name = (string) $this->argument('feature');
        $state = (string) $this->argument('state');
        $feature = self::FEATURES[$name] ?? null;

        if ($feature === null) {
            $this->components->error('The feature is one of: '.implode(', ', array_keys(self::FEATURES)).'.');

            return self::FAILURE;
        }

        if (! in_array($state, ['on', 'off', 'status'], true)) {
            $this->components->error('The state is on, off or status.');

            return self::FAILURE;
        }

        if ($state === 'on') {
            Feature::globally()->activate($feature);
        } elseif ($state === 'off') {
            Feature::globally()->deactivate($feature);
        }

        Feature::flushCache();
        $this->components->info("{$name}: ".(Feature::globally()->active($feature) ? 'on' : 'off').'.');

        return self::SUCCESS;
    }
}
