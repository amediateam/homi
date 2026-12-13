<?php

namespace App\Jobs\Middleware;

use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Services\Delivery\Contracts\PacedTelegramJob;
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
 */
final readonly class PaceTelegramSends
{
    public function __construct(private int $userId) {}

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
        $decision = null;
        $accepted = false;
        $client = app(TelegramClient::class)->forPacedSend(function () use ($pacer, &$decision): void {
            if ($decision !== null) {
                throw new LogicException('A paced notification can make one Bot API call.');
            }

            $decision = $pacer->reserve($this->userId);

            if (! $decision->allowed) {
                throw new SendDeferred($decision->retryIn);
            }
        }, function () use (&$accepted): void {
            $accepted = true;
        });

        $job->usePacedTelegramBot(new TelegramBot($client));

        try {
            $next($job);

            if ($accepted && $decision !== null) {
                $pacer->succeeded($decision);
            }
        } catch (Throwable $failure) {
            if ($accepted) {
                if ($decision !== null) {
                    $pacer->succeeded($decision);
                }

                $queue->fail(new RuntimeException('The paced Telegram call succeeded before the job failed.'));

                return;
            }

            if ($failure instanceof SendDeferred) {
                $queue->release($failure->retryIn);

                return;
            }

            if ($failure instanceof TooManyRequests) {
                $pacer->recordFailure($failure->retryAfter(), $decision);
                $queue->release($failure->retryAfter());

                return;
            }

            if ($failure instanceof ServerError || $failure instanceof TransportError) {
                $pacer->recordFailure(decision: $decision);

                if (TelegramClient::repeatable($failure->method)) {
                    $delays = [5, 15, 60];
                    $queue->release($delays[max(0, min(count($delays) - 1, $queue->attempts() - 1))]);

                    return;
                }
            }

            if ($failure instanceof TelegramException && $failure->configurationMissing) {
                $queue->release(300);

                return;
            }

            if ($failure instanceof ChatUnreachableException) {
                if ($decision !== null) {
                    $pacer->succeeded($decision);
                }

                ChatUnreachable::dispatch($this->userId);

                return;
            }

            if ($failure instanceof BadRequest && $decision !== null) {
                $pacer->succeeded($decision);
            } elseif ($failure instanceof TelegramException && $failure->errorCode >= 400 && $failure->errorCode < 500) {
                if ($decision?->probe === null) {
                    $pacer->recordFailure();
                } else {
                    $pacer->succeeded($decision);
                }

                $queue->release(60);

                return;
            }

            $queue->fail(new RuntimeException('The paced Telegram notification failed.'));
        } finally {
            $job->usePacedTelegramBot(null);
        }
    }
}
