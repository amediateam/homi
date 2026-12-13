<?php

namespace App\Services\Notices;

use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Radar\ChatReachability;
use Illuminate\Support\Facades\Config;

final readonly class ModeratorRecipients
{
    public function __construct(private ChatReachability $reachability) {}

    /** @return list<int> */
    public static function ids(): array
    {
        return array_values(array_unique(array_filter(Config::array('owner.moderator_ids'), static fn (mixed $id): bool => is_int($id) && $id > 0)));
    }

    /** @return list<User|null> The reachable user, if any, at each configured position. */
    public function resolve(): array
    {
        $ids = self::ids();
        if ($ids === []) {
            return [];
        }

        $users = PersonalWrites::run(fn () => User::query()->whereIn('telegram_user_id', $ids)->get()->keyBy('telegram_user_id'));

        return array_map(function (int $id) use ($users): ?User {
            $user = $users->get($id);

            return $user !== null && $this->reachability->canWrite($user) ? $user : null;
        }, $ids);
    }
}
