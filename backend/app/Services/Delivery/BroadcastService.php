<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\BroadcastRecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use App\Enums\Identity\BotChatState;
use App\Enums\Locale;
use App\Jobs\Delivery\SendBroadcastBatch;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Radar\ChatReachability;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use RuntimeException;

final readonly class BroadcastService
{
    public const string SERVICE_NEWS = 'service_news';

    public function __construct(private AccessGate $access, private ChatReachability $chat) {}

    /** @param array<array-key, mixed> $texts */
    public function draft(string $audience, #[\SensitiveParameter] array $texts, string $by): Broadcast
    {
        if ($audience !== self::SERVICE_NEWS) {
            throw new DomainException('Audience must be service_news.');
        }

        $by = trim($by);

        if ($by === '' || ! mb_check_encoding($by, 'UTF-8') || mb_strlen($by) > 64 || preg_match('/[[:cntrl:]]/', $by) === 1) {
            throw new DomainException('Provide an operator handle of 1–64 characters with --by.');
        }

        foreach (Locale::cases() as $locale) {
            $text = $texts[$locale->value] ?? null;

            if (! is_string($text)) {
                throw new DomainException("{$locale->value}: message text is required.");
            }

            BroadcastHtml::validate($text, $locale->value);
        }

        try {
            return Broadcast::query()->create([
                'audience' => $audience,
                'texts' => array_intersect_key($texts, array_flip(array_column(Locale::cases(), 'value'))),
                'created_by' => $by,
            ]);
        } catch (QueryException) {
            throw new RuntimeException('The broadcast draft could not be stored.');
        }
    }

    /** @return array{count: int, token: string} */
    public function dryRun(string $id): array
    {
        return DB::transaction(function () use ($id): array {
            $broadcast = $this->locked($id);

            if (! in_array($broadcast->status, [BroadcastStatus::Draft, BroadcastStatus::Counted], true) || $broadcast->confirmed_at !== null) {
                throw new DomainException('Only an unconfirmed draft can be counted.');
            }

            $count = $this->audience($broadcast->audience)->count();
            $token = bin2hex(random_bytes(32));

            $broadcast->update([
                'status' => BroadcastStatus::Counted,
                'dry_run_count' => $count,
                'confirm_token_hash' => hash('sha256', $token),
                'confirm_token_expires_at' => now()->addMinutes(30),
            ]);

            return ['count' => $count, 'token' => $token];
        });
    }

    /**
     * Consume the token and build the fresh audience together. If materialization fails, the token is still usable.
     *
     * @return array{dry_run_count: int, count: int}
     */
    public function confirm(string $id, #[\SensitiveParameter] string $token, bool $understood): array
    {
        if (app()->environment('production') && ! Config::boolean('telegram.broadcast_enabled')) {
            throw new DomainException('Broadcast confirmation is disabled in production.');
        }

        if (! $understood || $token === '') {
            throw new DomainException('Confirm with --token and --i-understand.');
        }

        return DB::transaction(function () use ($id, $token): array {
            $broadcast = $this->locked($id);

            if ($broadcast->status !== BroadcastStatus::Counted || $broadcast->confirmed_at !== null
                || $broadcast->confirm_token_hash === null || $broadcast->confirm_token_expires_at === null
                || $broadcast->confirm_token_expires_at->lessThanOrEqualTo(now())
                || ! hash_equals($broadcast->confirm_token_hash, hash('sha256', $token))) {
                throw new DomainException('The confirmation token is invalid, expired or already used.');
            }

            $broadcast->update([
                'confirmed_at' => now(),
                'confirm_token_hash' => null,
                'confirm_token_expires_at' => null,
            ]);

            return $this->start($broadcast->id);
        });
    }

    /** @return array{dry_run_count: int, count: int} */
    public function start(string $id): array
    {
        return DB::transaction(function () use ($id): array {
            $broadcast = $this->locked($id);

            if ($broadcast->status !== BroadcastStatus::Counted || $broadcast->confirmed_at === null || $broadcast->dry_run_count === null) {
                throw new DomainException('Only a confirmed broadcast can start.');
            }

            $count = 0;

            foreach ($this->audience($broadcast->audience)->chunk(500) as $users) {
                $rows = $users->map(fn (User $user): array => [
                    'broadcast_id' => $id,
                    'user_id' => $user->id,
                ])->all();
                BroadcastRecipient::query()->insert($rows);
                $count += count($rows);
            }

            if ($count === 0) {
                $broadcast->update(['status' => BroadcastStatus::Done]);
            } else {
                $this->queue($broadcast);
            }

            return ['dry_run_count' => $broadcast->dry_run_count, 'count' => $count];
        });
    }

    public function pause(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $broadcast = $this->locked($id);

            if ($broadcast->status !== BroadcastStatus::Running) {
                throw new DomainException('Only a running broadcast can be paused.');
            }

            $broadcast->update(['status' => BroadcastStatus::Paused]);
        });
    }

    public function resume(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $broadcast = $this->locked($id);

            if ($broadcast->status !== BroadcastStatus::Paused) {
                throw new DomainException('Only a paused broadcast can be resumed.');
            }

            $this->queue($broadcast);
        });
    }

    /** @return array{status: BroadcastStatus, dry_run_count: int|null, recipients: array<string, int>} */
    public function status(string $id): array
    {
        $broadcast = Broadcast::query()->find($id) ?? throw new DomainException('Broadcast not found.');
        $counts = $broadcast->recipients()->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status');

        $recipients = [];

        foreach (BroadcastRecipientStatus::cases() as $status) {
            $recipients[$status->value] = (int) $counts->get($status->value, 0);
        }

        return ['status' => $broadcast->status, 'dry_run_count' => $broadcast->dry_run_count, 'recipients' => $recipients];
    }

    public function eligible(User $user): bool
    {
        return $user->telegram_user_id !== null && $this->chat->canWrite($user)
            && $user->settings?->service_news === true && $this->access->peek($user)->granted();
    }

    /** @return LazyCollection<int, User> */
    private function audience(string $audience): LazyCollection
    {
        if ($audience !== self::SERVICE_NEWS) {
            throw new DomainException('Audience must be service_news.');
        }

        return User::query()->where('bot_chat_state', BotChatState::Active)->whereNotNull('telegram_user_id')
            ->whereHas('settings', static fn (Builder $query): Builder => $query->where('service_news', true))
            ->with('settings')->lazyById(500)->filter($this->eligible(...));
    }

    private function locked(string $id): Broadcast
    {
        return Broadcast::query()->lockForUpdate()->find($id) ?? throw new DomainException('Broadcast not found.');
    }

    private function queue(Broadcast $broadcast): void
    {
        $generation = $broadcast->dispatch_generation + 1;
        $broadcast->update(['status' => BroadcastStatus::Running, 'dispatch_generation' => $generation, 'dispatch_cursor' => 0]);
        SendBroadcastBatch::dispatch($broadcast->id, $generation)->afterCommit();
    }
}
