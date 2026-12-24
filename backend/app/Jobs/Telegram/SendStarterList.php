<?php

namespace App\Jobs\Telegram;

use App\Enums\Delivery\DeliveryOrigin;
use App\Events\Telegram\ChatUnreachable as ChatUnreachableEvent;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingPointer;
use App\Services\Radar\ChatReachability;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\NumberGridKeyboard;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\FirstRadarTipMessage;
use App\Telegram\Rendering\StarterListRenderer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * The starter list and the first-radar tip of a radar (WP-54, BOT-052, BOT-053), in that order, in one job on the
 * `telegram` queue, so they never interleave. Dispatched by the bot's save after the sticker (with the tip for a user
 * whose first radar it is) and by `QueueStarterListOnRadarSaved` for a radar written through the API (without it).
 * While `radar.creation_enabled` is off (DEC-51) a job queued or retried before the switch sends nothing.
 *
 * - The list: the previews of the numbers (`source.listings.card`, in the user's language and currency); each number is
 *   claimed in WP-46's ledger (origin `starter`) before the send, and a number whose claim is refused — another sender
 *   delivered it, or this job ran already — is left out, so N is what is listed. A claim of the same radar that a dead
 *   run left before its send is taken over once it is older than this job's `timeout` (`adoptStarter()`), so a retry
 *   after a worker died between the claims and the send still lists them. While one is younger, the job claims nothing
 *   and is released until it can be taken over (`starterWait()`), so the list goes out whole; its last try no longer
 *   waits and leaves those numbers out. The claims are marked just before the send (`startStarter()`), and a run that
 *   died after that leaves them alone: the list may be in the chat. Only numbers whose rows fit one message are
 *   claimed (`StarterListRenderer::fits()`), so N, the grid and the claims are the rows shown. No list without a
 *   number. The send runs outside any transaction (each claim commits on its own). A
 *   `403` releases this run's claims, raises `ChatUnreachable` and ends the job; a `429` releases them and the job for
 *   `retry_after`; any other failure releases them and is thrown, so the job's retry sends the list again. Once sent,
 *   the list's message is stored on every claim before the tip goes, so a failing tip never sends the list twice.
 * - The tip: only while the radar is the user's only radar (BR-BOT-047: a first radar written through the API or
 *   migrated from legacy got none, and deleted radars are gone — `Radar` has no soft deletes) and
 *   `users.first_radar_tip_sent_at` is null. A run takes the sending stamp `bot:wz:tip:<user>` (`Cache::add`, for this
 *   job's `timeout`: a run still alive never holds it longer) before the send, and the column is set once the tip is
 *   sent, so two runs send it at most once while a run that died with the stamp leaves the tip to a retry after the
 *   stamp ran out; a run that meets the stamp releases the job for that long. A failed send drops the stamp and is
 *   thrown (a `429` releases the job); a `403` sets the column, so the tip never goes. A user who deleted every radar
 *   keeps the column and never gets the tip again (BR-BOT-050). No tip without the radar (its buttons carry its key).
 * - A user whose chat is not reachable gets nothing; a user or radar that is gone, nothing either (a radar deleted
 *   before the list leaves its numbers unlisted).
 */
final class SendStarterList implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @param  list<int>  $numbers  the starter's numbers, newest first */
    public function __construct(
        public readonly int $userId,
        public readonly string $radarId,
        public readonly array $numbers,
        public readonly bool $withTip,
    ) {
        $this->onQueue(Config::string('telegram.queue', 'telegram'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(DeliveryLedger $ledger, SourceManager $sources, TelegramBot $bot, ChatReachability $chat, SettingsService $settings): void
    {
        $user = User::query()->find($this->userId);
        $radar = $user?->radars()->find($this->radarId);

        if (! Config::boolean('radar.creation_enabled') || $user === null || $user->telegram_user_id === null || ! $chat->canWrite($user) || ! $radar instanceof Radar) {
            return;
        }

        $locale = BotLocale::for($user, null);

        if ($this->numbers !== [] && ! $this->sendList($user, $radar, $locale, $ledger, $sources, $bot, $settings)) {
            return;
        }

        if ($this->withTip) {
            $this->sendTip($user, $radar, $locale, $bot, $settings);
        }
    }

    /** Whether the job goes on to the tip: false once the chat refused the list or the job was released. */
    private function sendList(User $user, Radar $radar, string $locale, DeliveryLedger $ledger, SourceManager $sources, TelegramBot $bot, SettingsService $settings): bool
    {
        $wait = $this->attempts() < $this->tries ? $ledger->starterWait($user, $this->numbers, $radar, $this->timeout) : null;

        if ($wait !== null) {
            $this->release($wait);

            return false;
        }

        $context = new SourceContext($locale, $settings->get($user)->currency->value, $user);
        $previews = $sources->listings('source.listings.card', $context)->source->previews($this->numbers, $context);

        /** @var list<ListingSummary> $listed */
        $listed = [];

        foreach ($this->numbers as $number) {
            $item = $previews[$number] ?? null;

            if ($item !== null && ! StarterListRenderer::fits([...$listed, $item], $locale)) {
                break;
            }

            if ($item !== null && ($ledger->claim($user, new ListingPointer($number, $item->sourceRef?->channel, $item->sourceRef?->postId), $radar, DeliveryOrigin::Starter)
                || $ledger->adoptStarter($user, $number, $radar, $this->timeout))) {
                $listed[] = $item;
            }
        }

        if ($listed === []) {
            return true;
        }

        $numbers = array_map(static fn (ListingSummary $item): int => $item->number, $listed);
        $chatId = (int) $user->telegram_user_id;

        try {
            $ledger->startStarter($user, $numbers, $chatId);
            $sent = $bot->sendMessage([
                'chat_id' => $chatId,
                'text' => StarterListRenderer::render($listed, $locale)->toHtml(),
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => NumberGridKeyboard::for($numbers, 's', $radar->id)->toArray(),
            ]);
        } catch (ChatUnreachable) {
            $ledger->releaseStarter($user, $numbers);
            ChatUnreachableEvent::dispatch($user->id);

            return false;
        } catch (TooManyRequests $tooMany) {
            $ledger->releaseStarter($user, $numbers);
            $this->release($tooMany->retryAfter());

            return false;
        } catch (Throwable $failure) {
            $ledger->releaseStarter($user, $numbers);

            throw $failure;
        }

        $messageId = is_int($sent['message_id'] ?? null) ? $sent['message_id'] : null;

        if ($messageId !== null) {
            foreach ($numbers as $number) {
                $ledger->attachMessage($user, $number, $chatId, $messageId);
            }
        }

        return true;
    }

    private function sendTip(User $user, Radar $radar, string $locale, TelegramBot $bot, SettingsService $settings): void
    {
        if ($user->first_radar_tip_sent_at !== null || $user->radars()->count() !== 1) {
            return;
        }

        $stamp = self::tipStamp($user->id);

        if (! Cache::add($stamp, 1, $this->timeout)) {
            $this->release($this->timeout);

            return;
        }

        if (! self::tipPending($user)) {
            Cache::forget($stamp);

            return;
        }

        $times = FirstRadarTipMessage::times(self::digestHours($user, $settings));
        $keyboard = InlineKeyboard::make()
            ->callback(BotText::plain('tip.button_instant', [], $locale), CallbackCodec::encode('tp', $radar->id, 'in'))
            ->callback(BotText::plain('tip.button_digest', [], $locale), CallbackCodec::encode('tp', $radar->id, 'dg'));

        try {
            $bot->sendMessage([
                'chat_id' => (int) $user->telegram_user_id,
                'text' => FirstRadarTipMessage::text($locale, $times)->toHtml(),
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $keyboard->toArray(),
            ]);
        } catch (ChatUnreachable) {
            self::markTipSent($user);
            Cache::forget($stamp);
            ChatUnreachableEvent::dispatch($user->id);

            return;
        } catch (Throwable $failure) {
            Cache::forget($stamp);

            if ($failure instanceof TooManyRequests) {
                $this->release($failure->retryAfter());

                return;
            }

            throw $failure;
        }

        self::markTipSent($user);
        Cache::forget($stamp);
    }

    /** Whether the user still has no tip, read again once the stamp is held (another run may have sent it meanwhile). */
    private static function tipPending(User $user): bool
    {
        return User::query()->whereKey($user->id)->whereNull('first_radar_tip_sent_at')->exists();
    }

    private static function markTipSent(User $user): void
    {
        User::query()->whereKey($user->id)->whereNull('first_radar_tip_sent_at')->update(['first_radar_tip_sent_at' => now()]);
    }

    /** The stamp of a run sending the user's tip. */
    private static function tipStamp(int $userId): string
    {
        return 'bot:wz:tip:'.$userId;
    }

    /**
     * The user's digest hours, else those of `delivery.default_digest_hours`.
     *
     * @return list<int>
     */
    public static function digestHours(User $user, SettingsService $settings): array
    {
        $hours = $settings->get($user)->digestHours->hours;

        return $hours !== [] ? $hours : array_values(array_filter(Config::array('delivery.default_digest_hours'), is_int(...)));
    }
}
