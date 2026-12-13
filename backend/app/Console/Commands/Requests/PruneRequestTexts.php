<?php

namespace App\Console\Commands\Requests;

use App\Enums\ContactRequestStatus;
use App\Enums\RedactionCause;
use App\Models\ContactRequest;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The retention of a request's texts (WP-85, "Erasure and retention"; `config/retention.php`): the seeker's first
 * name, his message and `move_in` are set to `null`, and `texts_erased_at` set, `owner.requests.texts_retention_days`
 * after the request closed — `closed_at` (expired, cancelled), else `answered_at` (given, declined, agent). The row
 * keeps its status and times for the owner's stats. A pending request keeps its texts. Daily on one server, before
 * `owner:purge`. The owners' sent notices of those requests are redacted in the same transaction
 * (`OwnerNoticeRedactor`, cause `pruned`; WP-89 P17).
 */
#[Signature('requests:prune-texts')]
#[Description('Erase the texts of contact requests closed long ago (WP-85).')]
class PruneRequestTexts extends Command
{
    public function handle(OwnerNoticeRedactor $redactor): int
    {
        $due = now()->subDays(max(1, Config::integer('owner.requests.texts_retention_days')));

        $eligible = ContactRequest::query()
            ->whereNull('texts_erased_at')
            ->where('status', '!=', ContactRequestStatus::Pending)
            ->where(fn (Builder $closed): Builder => $closed
                ->where('closed_at', '<', $due)
                ->orWhere(fn (Builder $answered): Builder => $answered->whereNull('closed_at')->where('answered_at', '<', $due)));

        $erased = 0;
        (clone $eligible)->select('id')->chunkById(500, function (Collection $chunk) use ($eligible, $redactor, &$erased): void {
            $erased += PersonalWrites::run(fn (): int => DB::transaction(function () use ($eligible, $chunk, $redactor): int {
                $ids = [];
                foreach ((clone $eligible)->whereKey($chunk->modelKeys())->orderBy('id')->lockForUpdate()->get(['id']) as $request) {
                    $ids[] = $request->id;
                }
                $redactor->forRequests($ids, RedactionCause::Pruned);
                $count = ContactRequest::query()->whereKey($ids)->update([
                    'seeker_first_name' => null,
                    'message' => null,
                    'move_in' => null,
                    'texts_erased_at' => now(),
                    'updated_at' => now(),
                ]);

                return $count;
            }));
        });

        $this->info("Erased the texts of {$erased} request(s).");

        return self::SUCCESS;
    }
}
