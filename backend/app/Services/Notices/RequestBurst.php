<?php

namespace App\Services\Notices;

use App\Models\ContactRequest;
use App\Services\Identity\QuietWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;

final class RequestBurst
{
    public static function hour(CarbonImmutable $time): CarbonImmutable
    {
        return $time->setTimezone(QuietWindow::ZONE)->startOfHour();
    }

    public static function individual(ContactRequest $request, CarbonImmutable $hour): bool
    {
        return self::inHour($request->owner_listing_id, $hour)
            ->where(function (Builder $query) use ($request): void {
                $query->where('created_at', '<', $request->created_at)
                    ->orWhere(fn (Builder $same) => $same->where('created_at', $request->created_at)->where('id', '<', $request->id));
            })->count() < self::limit();
    }

    public static function pending(string $listingId, string $occasion): int
    {
        $hour = CarbonImmutable::createFromFormat('!YmdH', $occasion, QuietWindow::ZONE);
        if ($hour === null || $hour->format('YmdH') !== $occasion) {
            return 0;
        }

        $first = self::inHour($listingId, $hour)->orderBy('created_at')->orderBy('id')->limit(self::limit())->select('id');

        return self::inHour($listingId, $hour)->where('status', 'pending')->whereNotIn('id', $first)->count();
    }

    /** @return Builder<ContactRequest> */
    private static function inHour(string $listingId, CarbonImmutable $hour): Builder
    {
        return ContactRequest::query()->where('owner_listing_id', $listingId)
            ->where('created_at', '>=', $hour->utc())->where('created_at', '<', $hour->addHour()->utc());
    }

    private static function limit(): int
    {
        return max(1, Config::integer('owner.notices.request_burst'));
    }
}
