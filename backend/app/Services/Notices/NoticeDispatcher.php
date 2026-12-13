<?php

namespace App\Services\Notices;

use App\Enums\NoticeKind;
use App\Jobs\Notices\SendBotNotice;
use Carbon\CarbonImmutable;

final class NoticeDispatcher
{
    public function dispatch(NoticeKind $kind, string $subject, int $userId, string $occasion = '', ?CarbonImmutable $at = null): void
    {
        SendBotNotice::dispatch($kind, $subject, $occasion, $userId)->delay($at)->afterCommit();
    }
}
