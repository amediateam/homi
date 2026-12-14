<?php

namespace App\Services\Privacy\Erasers;

use App\Enums\Support\ThreadStatus;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Custom erasure and restore-replay handler for support threads (S16): deletes open/closed threads with their relayed
 * pointers and minimizes blocked threads to `telegram_chat_id`, `status = blocked` and `blocked_at` only.
 */
final class SupportThreadEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        return PersonalWrites::run(fn (): int => $this->eraseThreads(SupportThread::query()
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id);

                if ($user->telegram_user_id !== null) {
                    $query->orWhere('telegram_chat_id', $user->telegram_user_id);
                }
            })));
    }

    /**
     * Resolve the HMAC from the restored database. The external ledger carries no Telegram id.
     *
     * @param  array<string, true>  $hashes
     * @return array<string, int>
     */
    public function chatIdsByHash(array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $matches = [];
        SupportThread::query()->select(['id', 'telegram_chat_id'])->chunkById(1000, function ($threads) use ($hashes, &$matches): void {
            foreach ($threads as $thread) {
                $hash = SubjectKey::hashValue((string) $thread->telegram_chat_id);

                if (isset($hashes[$hash])) {
                    $matches[$hash] = $thread->telegram_chat_id;
                }
            }
        });

        return $matches;
    }

    public function replay(#[\SensitiveParameter] int $chat, CarbonImmutable $at): void
    {
        PersonalWrites::run(fn () => DB::transaction(function () use ($chat, $at): void {
            $this->eraseThreads(SupportThread::query()->where('telegram_chat_id', $chat)->where(
                fn (Builder $query) => $query->whereNull('created_at')->orWhere('created_at', '<=', $at),
            ));
            TelegramUpdate::query()->forUser($chat)->where('created_at', '<=', $at)->delete();
        }));
    }

    /** @param Builder<SupportThread> $query */
    private function eraseThreads(Builder $query): int
    {
        $threads = $query->orderBy('id')->lockForUpdate()->get();
        $erased = [];

        foreach ($threads as $thread) {
            if ($thread->status !== ThreadStatus::Blocked) {
                if ($thread->delete()) {
                    $erased[] = $thread->id;
                }

                continue;
            }

            $relays = SupportRelay::query()->where('thread_id', $thread->id)->delete();
            $thread->timestamps = false;
            $thread->forceFill([
                'user_id' => null, 'locale' => null, 'chat_state' => null, 'listing_number' => null,
                'blocked_at' => max($thread->blocked_at ?? now(), $thread->last_user_message_at, $thread->last_operator_message_at),
                'last_user_message_at' => null, 'last_operator_message_at' => null, 'created_at' => null, 'updated_at' => null,
            ]);
            if ($thread->isDirty() || $relays > 0) {
                $erased[] = $thread->id;
            }
            $thread->save();
        }

        if ($erased !== []) {
            DB::afterCommit(static function () use ($erased): void {
                foreach ($erased as $threadId) {
                    Log::info('support.thread_erased', ['thread_id' => $threadId]);
                }
            });
        }

        return count($erased);
    }
}
