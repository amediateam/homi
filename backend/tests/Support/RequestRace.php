<?php

namespace Tests\Support;

use App\Enums\RequestWho;
use App\Events\Requests\ContactRequested;
use App\Exceptions\Requests\RequestClosed;
use App\Exceptions\Requests\RequestLimitReached;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\PhoneWindow;
use App\Services\Requests\ContactRequestService;
use App\Services\Requests\RequestForm;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * What one child process does in `tests/Pgsql/Requests/OneOpenRequestRaceTest` and `RequestLockOrderTest`: a seeker's request through the service,
 * with the write held open for a moment inside its transaction so that two children overlap. A child does not load the
 * test file, so the work lives here.
 */
final class RequestRace
{
    /**
     * @param  array<string, mixed>  $config  config values the child sets first (a child does not see the parent's)
     * @param  'created'|'creating'  $holdOn  the model event that holds the write: after the insert, or just before it
     * @return array{0: string, 1: string} `created` or `found` and the status, `limit`, `closed`, or `failed` with the
     *                                     exception's class
     */
    public static function attempt(int $seekerId, int $number, string $initData, array $config = [], string $holdOn = 'created'): array
    {
        config($config);
        Queue::fake();
        Event::fake([ContactRequested::class]);
        $hold = static function (): void {
            usleep(700_000);
        };
        $holdOn === 'creating' ? ContactRequest::creating($hold) : ContactRequest::created($hold);

        try {
            $result = app(ContactRequestService::class)->create(
                User::query()->findOrFail($seekerId),
                $number,
                new RequestForm(RequestWho::Couple, 2, 'next week', 'Hello'),
                $initData,
            );
        } catch (RequestLimitReached) {
            return ['limit', ''];
        } catch (RequestClosed) {
            return ['closed', ''];
        } catch (Throwable $failure) {
            return ['failed', $failure::class];
        }

        return [$result->created ? 'created' : 'found', $result->status->value];
    }

    /**
     * The owner's phone request on the listing after `$afterMs`: the account's row, then the listing's (`PhoneWindow`).
     *
     * @return array{0: string, 1: string} `opened`, or `failed` with the exception's class
     */
    public static function phoneWindow(string $listingId, int $afterMs): array
    {
        usleep($afterMs * 1000);

        try {
            app(PhoneWindow::class)->open(OwnerListing::query()->findOrFail($listingId));
        } catch (Throwable $failure) {
            return ['failed', $failure::class];
        }

        return ['opened', ''];
    }
}
