<?php

namespace App\Jobs\Notices;

use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\User;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Identity\SettingsService;
use App\Services\Notices\ModeratorRecipients;
use App\Services\Radar\ChatReachability;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\RequestMessageRenderer;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Tells one moderator that an account passed the hard limit of contacts (DEC-138): the internal user id, how many
 * listings it asked a number for that day, and the command that blocks it. HOMI blocks nobody by itself.
 *
 * It has no row in `bot_notices`, whose subject is a listing or a request and is erased with it: the claim is a cache
 * entry per account, day and moderator, taken before the call and given back only after a refusal that surely left no
 * message, so an account is told of once a day. It names internal ids only and expires after a day, longer than the
 * job may wait.
 */
final class SendContactQuotaAlert implements PacedTelegramJob, ShouldQueue
{
    use Queueable;

    private ?TelegramBot $bot = null;

    /** @param  string  $day  `Y-m-d` in Asia/Tashkent */
    public function __construct(
        public readonly int $accountId,
        public readonly int $asked,
        public readonly string $day,
        public readonly int $moderatorId,
    ) {
        $this->onQueue('notifications');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** @return list<PaceTelegramSends> */
    public function middleware(): array
    {
        return [new PaceTelegramSends($this->moderatorId)];
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(ChatReachability $reachability, SettingsService $settings): void
    {
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');
        $moderator = User::query()->find($this->moderatorId);

        // The job may have waited: the moderator may be off the list by now, and the account erased.
        if ($moderator === null || ! in_array($moderator->telegram_user_id, ModeratorRecipients::ids(), true)
            || ! $reachability->canWrite($moderator) || ! User::query()->whereKey($this->accountId)->exists()) {
            return;
        }

        $payload = RequestMessageRenderer::payload($this->text(BotLocale::for($moderator, null)));
        $silent = $settings->get($moderator)->quietHours->contains(now());
        $claim = "contact:{$this->accountId}:{$this->day}:told:{$this->moderatorId}";

        if (! Cache::add($claim, 1, now()->addDay())) {
            return;
        }

        try {
            $bot->sendMessage([...$payload, 'chat_id' => $moderator->telegram_user_id, 'disable_notification' => $silent]);
        } catch (SendDeferred|TooManyRequests|Unauthorized $failure) {
            Cache::forget($claim);

            throw $failure;
        } catch (TelegramException $failure) {
            if ($failure->configurationMissing) {
                Cache::forget($claim);
            }

            throw $failure;
        }
    }

    private function text(string $locale): string
    {
        return implode("\n", [
            BotText::get('moderation.contact_quota', [
                'user' => (string) $this->accountId,
                'day' => CarbonImmutable::parse($this->day)->format('d.m.Y'),
                'count' => BotFormat::number($this->asked, $locale),
            ], $locale),
            BotText::get('moderation.contact_quota_block', [
                'command' => Html::raw('<code>'.Html::escape("php artisan access:block {$this->accountId} --by=NAME --reason=contact_quota").'</code>'),
            ], $locale),
        ]);
    }
}
