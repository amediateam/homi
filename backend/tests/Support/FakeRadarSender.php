<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\SentMessage;
use Throwable;

/**
 * A radar sender for the tests of WP-46, standing in for the bot's sender of WP-57: it records every call — a card or
 * a digest, the user and the outbox ids it was given — and answers a message in the user's chat (the chat id is
 * `CHAT_BASE` + the user id) with increasing message ids. `failNext()` queues a `SendFailed`, a `SendDeferred` or any
 * other exception (a sender that broke after the message may have left) that the next call throws instead.
 */
final class FakeRadarSender implements RadarSender
{
    public const int CHAT_BASE = 7_000_000;

    /** @var list<array{type: string, user: int, items: list<int>, sent: bool}> */
    public array $calls = [];

    /** @var list<Throwable> */
    private array $failures = [];

    private int $messageId = 1000;

    /** Binds a new fake as the radar sender and returns it. */
    public static function bind(): self
    {
        $sender = new self;
        app()->instance(RadarSender::class, $sender);

        return $sender;
    }

    /** The next call throws the failure; several queue up in order. */
    public function failNext(Throwable $failure): self
    {
        $this->failures[] = $failure;

        return $this;
    }

    public function sendCard(User $user, OutboxItem $item): SentMessage
    {
        return $this->send('card', $user, [$item]);
    }

    public function sendDigest(User $user, array $items): SentMessage
    {
        return $this->send('digest', $user, $items);
    }

    /**
     * The calls that went out, as `[type, user id, outbox ids]`.
     *
     * @return list<array{0: string, 1: int, 2: list<int>}>
     */
    public function sent(): array
    {
        return array_values(array_map(
            fn (array $call): array => [$call['type'], $call['user'], $call['items']],
            array_filter($this->calls, fn (array $call): bool => $call['sent']),
        ));
    }

    /** @param  list<OutboxItem>  $items */
    private function send(string $type, User $user, array $items): SentMessage
    {
        $ids = array_map(fn (OutboxItem $item): int => $item->id, $items);
        $failure = array_shift($this->failures);
        $this->calls[] = ['type' => $type, 'user' => $user->id, 'items' => $ids, 'sent' => $failure === null];

        if ($failure !== null) {
            throw $failure;
        }

        return new SentMessage(self::CHAT_BASE + $user->id, ++$this->messageId);
    }
}
