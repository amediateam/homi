<?php

namespace Database\Factories;

use App\Enums\NoticeKind;
use App\Models\BotNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<BotNotice> */
class BotNoticeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => NoticeKind::RequestNew,
            'subject' => (string) Str::ulid(),
            'occasion' => '',
            'user_id' => User::factory(),
            'status' => 'claimed',
            'claimed_at' => now(),
        ];
    }
}
