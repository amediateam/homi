<?php

namespace App\Telegram\Owner;

use App\Enums\OwnerListingStatus;
use App\Services\Owner\OwnerPhone;
use App\Services\Owner\PhoneWindow;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use SensitiveParameter;

final readonly class CabinetContactInterceptor implements ContactInterceptor
{
    public function __construct(private PhoneWindow $windows) {}

    public function intercept(int $senderId, #[SensitiveParameter] ?int $contactUserId, #[SensitiveParameter] string $raw): ?CabinetContactResult
    {
        $phone = OwnerPhone::fromContact($raw) ?? OwnerPhone::stored(PhoneHmac::normalise($raw));
        $outcome = $this->windows->acceptWithOutcome($senderId, $contactUserId ?? 0, $phone);
        $listing = $outcome->listing;

        if ($listing === null) {
            return null;
        }

        if ($listing->phone_error !== null) {
            return new CabinetContactResult($listing->id, $listing->phone_error->value);
        }

        $deadline = $listing->getPrevious()['phone_window_until'] ?? null;
        $seconds = is_string($deadline)
            ? max(0, (int) Date::parse($deadline)->subMinutes(Config::integer('owner.phone_window_minutes'))->diffInSeconds(now(), false))
            : null;

        return $outcome->refused !== null || $listing->status === OwnerListingStatus::Rejected
            ? new CabinetContactResult($listing->id, 'rejected', ($outcome->refused ?? $listing->reject_reason)?->value, $seconds)
            : new CabinetContactResult($listing->id, 'set', seconds: $seconds);
    }
}
