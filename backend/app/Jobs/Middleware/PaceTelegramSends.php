<?php

namespace App\Jobs\Middleware;

use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Delivery\PaceDecision;
use App\Services\Delivery\TelegramPacer;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable as ChatUnreachableException;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use Closure;
use Illuminate\Contracts\Queue\Job;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * A notification job that creates a message owns its durable claim. An ambiguous result can be repeated only
 * for an idempotent Bot API method. The job constructs this middleware from the internal user id in middleware().
 * A job that is not an edit makes exactly one call; an edit job (`repeatableEdit`) may follow a definite refusal up
 * to twice (WP-57, G2: the cached placeholder, its upload, then the caption), each follow-up after a refusal.
 */
final readonly class PaceTelegramSends
{
    public function __construct(private int $userId, private bool $repeatableEdit = false, private bool $broadcast = false) {}

    /**
     * @template TJob of PacedTelegramJob
     *
     * @param  TJob  $job
     * @param  Closure(TJob): mixed  $next
     */
    public function handle(PacedTelegramJob $job, Closure $next): void
    {
        $queue = $job->job ?? null;

        if (! $queue instanceof Job) {
            throw new LogicException('A paced notification needs its queue job.');
        }

        $pacer = app(TelegramPacer::class);
        $attempt = new class
        {
            public ?PaceDecision $decision = null;

            public bool $accepted = false;

            public int $calls = 0;

            public bool $refused = false;
        };

        $client = app(TelegramClient::class)->forPacedSend(function () use ($pacer, $attempt): void {
            if ($attempt->calls > 0 && (! $this->repeatableEdit || ! $attempt->refused || $attempt->calls > 2)) {
                throw new LogicException('A paced notification can only follow up a definite refusal.');
            }

            $attempt->decision = $pacer->reserve($this->userId, followUp: $attempt->calls > 0, broadcast: $this->broadcast);

            if (! $attempt->decision->allowed) {
                throw new SendDeferred($attempt->decision->retryIn);
            }

            $attempt->calls++;
            $attempt->refused = false;
        }, static function () use ($attempt): void {
            $attempt->accepted = true;
        }, static function () use ($pacer, $attempt): void {
            $attempt->refused = true;

            if ($attempt->decision !== null) {
                $pacer->succeeded($attempt->decision);
            }
        });

        $job->usePacedTelegramBot(new TelegramBot($client));

        try {
            $next($job);

            if ($attempt->accepted && $attempt->decision !== null) {
                $pacer->succeeded($attempt->decision);
            }
        } catch (Throwable $failure) {
            if ($attempt->accepted) {
                if ($attempt->decision !== null) {
                    $pacer->succeeded($attempt->decision);
                }

                if ($this->repeatableEdit) {
                    $queue->release(15);
                } else {
                    $queue->fail(new RuntimeException('The paced Telegram call succeeded before the job failed.'));
                }

                return;
            }

            if ($failure instanceof SendDeferred) {
                $queue->release($failure->retryIn);

                return;
            }

            if ($failure instanceof TooManyRequests) {
                $pacer->recordFailure($failure->retryAfter(), $attempt->decision);
                $queue->release($failure->retryAfter());

                return;
            }

            if ($failure instanceof TelegramException && $failure->configurationMissing) {
                $queue->release(300);

                return;
            }

            if ($failure instanceof ServerError || $failure instanceof TransportError
                || (($this->repeatableEdit || $this->broadcast) && $failure instanceof TelegramException && ($failure->errorCode ?? 0) < 400)
                || ($this->broadcast && $failure instanceof TelegramException && $failure->errorCode === 408)) {
                $pacer->recordFailure(decision: $attempt->decision);

                if (TelegramClient::repeatable($failure->method)) {
                    $delays = [5, 15, 60];
                    $queue->release($delays[max(0, min(count($delays) - 1, $queue->attempts() - 1))]);

                    return;
                }
            }

            if ($failure instanceof ChatUnreachableException) {
                if ($attempt->decision !== null) {
                    $pacer->succeeded($attempt->decision);
                }

                ChatUnreachable::dispatch($this->userId);

                return;
            }

            if ($failure instanceof TelegramException && ! $failure instanceof BadRequest && $failure->errorCode >= 400
                && $failure->errorCode < 500 && (! $this->broadcast || $failure->errorCode !== 408)) {
                if ($attempt->decision?->probe === null) {
                    $pacer->recordFailure();
                } else {
                    $pacer->succeeded($attempt->decision);
                }

                if (! $this->broadcast) {
                    $queue->release(60);
                }

                return;
            }

            $queue->fail(new RuntimeException('The paced Telegram notification failed.'));
        } finally {
            $job->usePacedTelegramBot(null);
        }
    }
}
