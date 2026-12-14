<?php

namespace App\Telegram\Support;

use App\Enums\Support\ChatState;
use App\Models\SupportOperator;
use Illuminate\Support\Facades\Config;

/**
 * Configured support operator list and reachability state persisted in `support_operators`.
 */
final class SupportOperators
{
    /** @return list<int> */
    public static function configured(): array
    {
        /** @var list<int> */
        return Config::array('telegram.support.operator_ids');
    }

    /** @return list<int> */
    public function reachable(?int $except = null): array
    {
        $ids = self::configured();
        $blocked = SupportOperator::query()->whereKey($ids)->where('chat_state', ChatState::Blocked)->pluck('telegram_user_id')->all();

        return array_values(array_diff($ids, $blocked, [$except]));
    }

    public function mark(#[\SensitiveParameter] int $chat, ChatState $state, bool $seen = false): void
    {
        $operator = new SupportOperator;
        $staffKey = $operator->getKeyName();
        $values = [$staffKey => $chat, 'chat_state' => $state->value];

        if ($seen) {
            $values['last_seen_at'] = now();
        }

        $operator->newQuery()->upsert([$values], [$staffKey]);
    }
}
