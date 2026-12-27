<?php

namespace App\Console\Commands\Intake;

use App\Models\Source;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * `intake:token telegram_uz` (WP-102, ADR-0009 §2): issues the token a collector pushes with, on this environment only.
 * It is printed once and stored hashed. The earlier tokens of the source stay valid, so the collector can change over;
 * `--revoke` ends all of them and issues none.
 */
#[Signature('intake:token
    {source : The code of the source, for example telegram_uz}
    {--name= : Create the source with this name when it does not exist}
    {--days= : How long the token lives (default: intake.token_days)}
    {--revoke : End every token of the source and issue none}')]
#[Description('Issue or revoke the intake token of a collector')]
class IssueIntakeToken extends Command
{
    public const string NAME = 'collector';

    public function handle(): int
    {
        $code = (string) $this->argument('source');
        $name = trim((string) $this->option('name'));

        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $code) !== 1) {
            $this->components->error('The code of a source is 2 to 32 lower-case letters, digits or underscores.');

            return self::FAILURE;
        }

        $source = $name === ''
            ? Source::query()->where('code', $code)->first()
            : Source::query()->firstOrCreate(['code' => $code], ['name' => mb_substr($name, 0, 100), 'trust_weight' => 1, 'is_active' => true]);

        if ($source === null) {
            $this->components->error("There is no source \"{$code}\". Create it with --name=\"…\".");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $ended = $source->tokens()->delete();
            Log::notice('Intake tokens revoked by an operator.', ['source' => $code, 'tokens' => $ended]);
            $this->components->info("{$ended} tokens of {$code} ended.");

            return self::SUCCESS;
        }

        $days = $this->option('days') === null ? Config::integer('intake.token_days') : filter_var($this->option('days'), FILTER_VALIDATE_INT);

        if (! is_int($days) || $days < 1 || $days > 3650) {
            $this->components->error('--days is a whole number from 1 to 3650.');

            return self::FAILURE;
        }

        $expires = now()->addDays($days);
        $token = $source->createToken(self::NAME, [Config::string('intake.ability')], $expires);
        Log::notice('Intake token issued by an operator.', ['source' => $code, 'expires_at' => $expires->toIso8601String()]);
        $this->components->info("A token of {$code}, valid until {$expires->toDateString()}. It is shown only now:");
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
