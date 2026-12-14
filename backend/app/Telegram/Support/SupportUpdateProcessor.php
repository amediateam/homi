<?php

namespace App\Telegram\Support;

use App\Models\TelegramUpdate;
use App\Services\Delivery\SupportSender;
use App\Services\Owner\PersonalWrites;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Entry point for support-bot webhook updates (WP-59): leaves non-private chats without tripping the breaker (Y3) and
 * dispatches private updates to `SupportOperatorFlow` or `SupportUserFlow` (Y18).
 */
class SupportUpdateProcessor implements UpdateProcessor
{
    public function __construct(
        private readonly SupportSender $sender,
        private readonly SupportUserFlow $userFlow,
        private readonly SupportOperatorFlow $operatorFlow,
    ) {}

    public function process(#[\SensitiveParameter] array $update, TelegramUpdate $row): void
    {
        $this->sender->withinBudget(fn () => $this->dispatch($update, $row));
    }

    public function failed(#[\SensitiveParameter] array $update, TelegramUpdate $row, #[\SensitiveParameter] Throwable $e): void
    {
        $incoming = SupportUpdate::fromPayload($update, $row);

        if ($incoming === null || ! $incoming->isPrivate() || $incoming->chatId < 1) {
            return;
        }

        try {
            if (in_array($incoming->chatId, SupportOperators::configured(), true)) {
                $this->operatorFlow->failed($incoming);
            } else {
                $this->userFlow->failed($incoming);
            }
        } catch (Throwable $failure) {
            Log::warning('support.failed_reply', ['exception_class' => $failure::class]);
        }
    }

    /** @param  array<array-key, mixed>  $update */
    private function dispatch(#[\SensitiveParameter] array $update, TelegramUpdate $row): void
    {
        $incoming = SupportUpdate::fromPayload($update, $row);

        if ($incoming === null) {
            return;
        }

        if (! $incoming->isPrivate()) {
            if ($incoming->isGroupLeave()) {
                return;
            }

            $this->sender->leave("{$row->id}:leave", $incoming->chatId);

            return;
        }

        if ($incoming->chatId < 1) {
            return;
        }

        $isOperator = in_array($incoming->chatId, SupportOperators::configured(), true);

        PersonalWrites::run(function () use ($incoming, $isOperator): void {
            if ($incoming->isMembership()) {
                $isOperator
                    ? $this->operatorFlow->membership($incoming)
                    : $this->userFlow->membership($incoming);

                return;
            }

            if ($incoming->messageId === null) {
                return;
            }

            $isOperator
                ? $this->operatorFlow->handle($incoming)
                : $this->userFlow->handle($incoming);
        });
    }
}
