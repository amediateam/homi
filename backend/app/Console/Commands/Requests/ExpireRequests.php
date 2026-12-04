<?php

namespace App\Console\Commands\Requests;

use App\Enums\ContactRequestStatus;
use App\Events\Requests\RequestExpired;
use App\Models\ContactRequest;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The expiry of unanswered requests (WP-85; Q-API-075): every `pending` request whose `expires_at` passed becomes
 * `expired` with `closed_at`, one `RequestExpired` per request after its commit. A request changed meanwhile is left
 * as it is; a second run finds nothing. Scheduled every five minutes on one server.
 */
#[Signature('requests:expire')]
#[Description('Expire the contact requests their owners did not answer in time (WP-85).')]
class ExpireRequests extends Command
{
    public function handle(): int
    {
        $expired = 0;

        ContactRequest::query()
            ->where('status', ContactRequestStatus::Pending)
            ->where('expires_at', '<', now())
            ->select('id')
            ->chunkById(200, function ($chunk) use (&$expired): void {
                foreach ($chunk as $row) {
                    $id = (string) $row->id;
                    $expired += PersonalWrites::run(fn (): int => DB::transaction(function () use ($id): int {
                        $changed = ContactRequest::query()
                            ->whereKey($id)
                            ->where('status', ContactRequestStatus::Pending)
                            ->where('expires_at', '<', now())
                            ->update(['status' => ContactRequestStatus::Expired, 'closed_at' => now(), 'updated_at' => now()]);

                        if ($changed === 1) {
                            DB::afterCommit(fn () => RequestExpired::dispatch($id));
                        }

                        return $changed;
                    }));
                }
            });

        $this->info("Expired {$expired} request(s).");

        return self::SUCCESS;
    }
}
