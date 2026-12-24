<?php

namespace App\Console\Commands\Access;

use App\Console\Commands\ReadsStandardInput;
use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * `user:find`: the internal user id that `access:block`, `requests:block`, `access:team` and `privacy:erase` take. An
 * account is found by the number of an owner listing, by the ULID of a contact request — which names two people, the
 * seeker and the owner — or by a Telegram id on standard input (`--stdin`), never in an argument. It prints the internal
 * id, the dates, whether the account is blocked and the numbers of its owner listings: no name, no phone, no Telegram
 * id, and what was typed is not repeated.
 *
 * It tells whose account it is, not who is writing: a person who asks support for the data or the removal of an account
 * proves nothing with a number.
 */
#[Signature('user:find
    {reference? : The number of an owner listing or the ULID of a contact request}
    {--stdin : Read one Telegram id from standard input instead}')]
#[Description('Find the internal user id behind an owner listing, a contact request or a Telegram id')]
class FindUser extends Command
{
    use ReadsStandardInput;

    public function handle(): int
    {
        $reference = trim((string) $this->argument('reference'));
        $stdin = $this->option('stdin') === true;

        if ($stdin === ($reference !== '')) {
            $this->components->error('Name an owner listing or a contact request, or give --stdin: one of the two.');

            return self::FAILURE;
        }

        $users = $stdin ? $this->byTelegramId($this->lineOfStdin()) : $this->byReference($reference);

        if ($users === []) {
            $this->components->error($stdin
                ? 'There is no account with this Telegram id.'
                : 'There is no such owner listing or contact request. A Telegram id is read from standard input only (--stdin).');

            return self::FAILURE;
        }

        foreach ($users as $role => $user) {
            $this->show($role, $user);
        }

        return self::SUCCESS;
    }

    /** @return array<string, User> */
    private function byTelegramId(#[\SensitiveParameter] string $id): array
    {
        if (preg_match('/^[1-9]\d{0,17}$/D', $id) !== 1) {
            return [];
        }

        // A failed query would carry the id in its message.
        $user = PersonalWrites::run(fn (): ?User => User::query()->where('telegram_user_id', (int) $id)->first());

        return $user === null ? [] : ['Account' => $user];
    }

    /** @return array<string, User> */
    private function byReference(string $reference): array
    {
        if (preg_match('/^[1-9]\d{0,17}$/D', $reference) === 1) {
            $owner = PersonalWrites::run(fn (): ?User => OwnerListing::query()->where('number', (int) $reference)->first(['id', 'user_id'])?->user);

            return $owner === null ? [] : ['Owner' => $owner];
        }

        $request = Str::isUlid($reference) ? ContactRequest::query()->find(strtolower($reference), ['id', 'seeker_id', 'owner_id']) : null;

        return array_filter(['Seeker' => $request?->seeker, 'Owner' => $request?->owner]);
    }

    private function show(string $role, User $user): void
    {
        $blocked = AccessGrant::query()->whereKey($user->id)->where('state', AccessGrantState::Blocked)->exists();
        $requests = RequestBlock::query()->whereKey($user->id)->exists();
        $numbers = OwnerListing::query()->whereBelongsTo($user)->whereNotNull('number')->orderBy('number')->pluck('number')->implode(', ');

        $this->table([$role, "user {$user->id}"], [
            ['First seen', $user->created_at?->format('Y-m-d H:i').' UTC'],
            ['Last seen', $user->last_seen_at === null ? 'never' : $user->last_seen_at->format('Y-m-d H:i').' UTC'],
            ['Blocked (access:block)', $blocked ? 'yes' : 'no'],
            ['Requests blocked (requests:block)', $requests ? 'yes' : 'no'],
            ['Owner listings', $numbers === '' ? 'none' : $numbers],
        ]);
    }
}
