<?php

namespace App\Console\Commands\Telegram;

use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Enums\Telegram\TelegramBotKey;
use App\Models\SupportOperator;
use App\Models\SupportThread;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Client\TelegramException;
use App\Telegram\Support\SupportOperators;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reports configured support operators' reachability, optionally prunes removed staff rows, prints open/unanswered
 * thread counts and checks `getMe` against `TELEGRAM_SUPPORT_USERNAME` (S13, S17).
 */
#[Signature('telegram:support {operation : status} {--prune : Remove operators outside the configured list}')]
#[Description('Show support operator availability and the unanswered thread count')]
final class SupportStatusCommand extends Command
{
    public function handle(): int
    {
        if ($this->argument('operation') !== 'status') {
            $this->error('Choose status.');

            return self::INVALID;
        }

        $ids = SupportOperators::configured();

        if ($this->option('prune')) {
            $removed = SupportOperator::query()->whereNotIn('telegram_user_id', $ids)->delete();
            $this->info("Removed operators: {$removed}");
        }

        $operators = SupportOperator::query()->whereKey($ids)->get()->keyBy('telegram_user_id');

        foreach ($ids as $id) {
            $operator = $operators->get($id);
            $state = ($operator->chat_state ?? ChatState::Unknown)->value;
            $seen = $operator?->last_seen_at?->toIso8601String() ?? 'never';
            $this->line("{$id} {$state} {$seen}");
        }

        $open = SupportThread::query()->where('status', ThreadStatus::Open);
        $unanswered = (clone $open)->where('last_user_message_at', '<', now()->subDay())
            ->where(fn (Builder $query) => $query->whereNull('last_operator_message_at')
                ->orWhereColumn('last_operator_message_at', '<', 'last_user_message_at'))->count();

        $this->line('Open threads: '.$open->count());
        $this->line("Unanswered for over 24 hours: {$unanswered}");

        try {
            $bot = new TelegramBot(TelegramBot::fromConfig(TelegramBotKey::Support)->client()->forSupportProfile());
            $actual = $bot->getMe()['username'] ?? null;
        } catch (TelegramException $failure) {
            $this->error('Support getMe failed ('.$failure->metricResult().').');

            return self::FAILURE;
        }

        $published = TelegramBotIdentity::for(TelegramBotKey::Support)->username();

        if (! is_string($actual) || preg_match('/^[A-Za-z0-9_]{1,32}$/D', $actual) !== 1
            || ($published !== null && strcasecmp($actual, $published) !== 0)) {
            $this->error('Telegram getMe does not match TELEGRAM_SUPPORT_USERNAME.');

            return self::FAILURE;
        }

        $this->info($published === null ? "Bot @{$actual}; public username is unset." : "Verified @{$actual}.");

        return self::SUCCESS;
    }
}
