<?php

namespace App\Telegram\Updates\Contracts;

use App\Telegram\Updates\CabinetContactResult;
use SensitiveParameter;

interface ContactInterceptor
{
    public function intercept(int $senderId, #[SensitiveParameter] ?int $contactUserId, #[SensitiveParameter] string $e164): ?CabinetContactResult;
}
