<?php

use App\Enums\Identity\BotChatState;
use App\Jobs\Notices\SendContactQuotaAlert;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Listings\ContactDisclosure;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;

/*
 * DEC-138: an account that passes the hard limit of contacts is marked for the operator — counted, and told to the
 * moderators once per account and day, by internal ids only.
 */

const QUOTA_MODERATOR = 700300431;
const QUOTA_ACCOUNT = 700300432;

beforeEach(function (): void {
    Queue::fake([SendContactQuotaAlert::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-25 08:00:00', 'UTC'));
    config(['contacts.soft_limit' => 2, 'contacts.hard_limit' => 3, 'owner.moderator_ids' => [QUOTA_MODERATOR]]);
    $this->moderator = User::factory()->telegram()->create(['telegram_user_id' => QUOTA_MODERATOR, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
    $this->account = User::factory()->telegram()->create(['telegram_user_id' => QUOTA_ACCOUNT]);
});

function askForContacts(User $user, int ...$numbers): void
{
    foreach ($numbers as $number) {
        app(ContactDisclosure::class)->decide($user, $number);
    }
}

function runQuotaAlert(SendContactQuotaAlert $job): SendContactQuotaAlert
{
    $job = (clone $job)->withFakeQueueInteractions();
    $job->middleware()[0]->handle($job, static fn (SendContactQuotaAlert $job) => app()->call([$job, 'handle']));

    return $job;
}

it('counts the account and queues one alert per moderator the first time a day, and again the next day', function (): void {
    $second = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
    config(['owner.moderator_ids' => [QUOTA_MODERATOR, $second->telegram_user_id]]);

    askForContacts($this->account, 101, 102, 103);
    Queue::assertNothingPushed();
    askForContacts($this->account, 104, 105, 106);

    expect(Queue::pushed(SendContactQuotaAlert::class)->map(fn (SendContactQuotaAlert $job): array => [$job->accountId, $job->asked, $job->day, $job->moderatorId])->all())
        ->toBe([[$this->account->id, 4, '2026-12-25', $this->moderator->id], [$this->account->id, 4, '2026-12-25', $second->id]])
        ->and(app(BotMetrics::class)->read('contact_quota_exceeded_total'))->toBe(['_' => 1]);

    $this->travel(1)->days();
    askForContacts($this->account, 101, 102, 103, 104);
    Queue::assertPushed(SendContactQuotaAlert::class, 4);
    expect(app(BotMetrics::class)->read('contact_quota_exceeded_total'))->toBe(['_' => 2]);
});

it('counts and tells nobody without a moderator, and counts a moderator it cannot reach', function (array $moderators, array $unreachable): void {
    config(['owner.moderator_ids' => $moderators]);

    askForContacts($this->account, 101, 102, 103, 104);

    Queue::assertNothingPushed();
    expect(app(BotMetrics::class)->read('contact_quota_exceeded_total'))->toBe(['_' => 1])
        ->and(app(BotMetrics::class)->read('notice_moderator_unreachable_total'))->toBe($unreachable);
})->with([
    'none set' => [[], []],
    'one who never pressed Start' => [[700300439], ['_' => 1]],
]);

it('never lets a failed alert refuse a contact', function (): void {
    config(['contacts.soft_limit' => null]);
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'telegram_user_id')) {
            throw new RuntimeException('The database refused the read.');
        }
    });
    Exceptions::fake();

    expect(array_map(fn (int $number): bool => app(ContactDisclosure::class)->decide($this->account, $number), [101, 102, 103, 104]))
        ->toBe([true, true, true, true]);
    Queue::assertNothingPushed();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The database refused the read.');
});

it('sends the internal id, the count, the day and the command, in the moderator’s language, and logs no Telegram id', function (string $locale, string $first): void {
    UserSetting::factory()->for($this->moderator)->create(['locale' => $locale, 'locale_chosen_at' => now()]);
    $bot = FakeBotApi::install();
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = [$entry->message, $entry->context];
    });
    askForContacts($this->account, 101, 102, 103, 104);
    $job = Queue::pushed(SendContactQuotaAlert::class)->sole();

    runQuotaAlert($job);

    expect($bot->methods())->toBe(['sendMessage']);
    [, $params] = $bot->calls()[0];
    expect($params['chat_id'])->toBe(QUOTA_MODERATOR)
        ->and($params['text'])->toContain(sprintf($first, $this->account->id))->toContain('25.12.2026: 4')
        ->toContain("<code>php artisan access:block {$this->account->id} --by=NAME --reason=contact_quota</code>")
        ->not->toContain((string) QUOTA_ACCOUNT)
        ->and(json_encode($logged))->not->toContain((string) QUOTA_ACCOUNT)->not->toContain((string) QUOTA_MODERATOR)
        ->and(serialize($job))->not->toContain((string) QUOTA_ACCOUNT)->not->toContain((string) QUOTA_MODERATOR);
})->with([
    'ru' => ['ru', 'Аккаунт %d превысил предел'],
    'en' => ['en', 'Account %d passed the limit'],
]);

it('sends one message per account and day, whatever is queued again', function (): void {
    $bot = FakeBotApi::install();
    $job = new SendContactQuotaAlert($this->account->id, 4, '2026-12-25', $this->moderator->id);

    runQuotaAlert($job);
    runQuotaAlert($job);
    expect($bot->methods())->toBe(['sendMessage']);

    $this->travel(2)->seconds();
    runQuotaAlert(new SendContactQuotaAlert(User::factory()->create()->id, 4, '2026-12-25', $this->moderator->id));
    expect($bot->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('tries again after a refusal that left no message, and never after an unknown outcome', function (Closure $answer, bool $again): void {
    $bot = FakeBotApi::install();
    $bot->answer('sendMessage', $answer());
    $job = new SendContactQuotaAlert($this->account->id, 4, '2026-12-25', $this->moderator->id);

    $first = runQuotaAlert($job);
    $again ? $first->assertReleased() : $first->assertFailed();

    $this->travel(5)->minutes();
    runQuotaAlert($job);
    expect($bot->methods())->toHaveCount($again ? 2 : 1);
})->with([
    'too many requests' => [fn () => FakeBotApi::tooManyRequests(3), true],
    'a server error' => [fn () => FakeBotApi::serverError(), false],
]);

it('sends nothing to who is no moderator any more, whose chat is closed, or about an erased account', function (Closure $change): void {
    $bot = FakeBotApi::install();
    $job = new SendContactQuotaAlert($this->account->id, 4, '2026-12-25', $this->moderator->id);
    $change($this->moderator, $this->account);

    runQuotaAlert($job);

    expect($bot->calls())->toBe([]);
})->with([
    'off the list' => [fn () => config(['owner.moderator_ids' => []])],
    'the chat is closed' => [fn (User $moderator) => $moderator->forceFill(['bot_chat_state' => BotChatState::Blocked])->save()],
    'the account is erased' => [fn (User $moderator, User $account) => $account->delete()],
]);
