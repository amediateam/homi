<?php

namespace Tests\Support;

use App\Enums\RequestWho;
use App\Events\Requests\ContactRequested;
use App\Exceptions\Requests\RequestClosed;
use App\Exceptions\Requests\RequestLimitReached;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Requests\ContactRequestService;
use App\Services\Requests\RequestForm;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * What one child process does in `tests/Pgsql/Requests/OneOpenRequestRaceTest`: a seeker's request through the service,
 * with the write held open for a moment inside its transaction so that two children overlap. A child does not load the
 * test file, so the work lives here.
 */
final class RequestRace
{
    /**
     * @param  array<string, mixed>  $config  config values the child sets first (a child does not see the parent's)
     * @return array{0: string, 1: string} `created` or `found` and the status, `limit`, or `closed`
     */
    public static function attempt(int $seekerId, int $number, string $initData, array $config = []): array
    {
        config($config);
        Queue::fake();
        Event::fake([ContactRequested::class]);
        ContactRequest::created(static function (): void {
            usleep(700_000);
        });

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
        }

        return [$result->created ? 'created' : 'found', $result->status->value];
    }
}
