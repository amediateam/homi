<?php

namespace App\Telegram\Updates;

use App\Enums\Telegram\TelegramBotKey;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Support\SupportUpdateProcessor;
use Illuminate\Contracts\Container\Container;

final readonly class UpdateProcessorResolver
{
    public function __construct(private Container $container) {}

    /**
     * A queued main update is still known after main's configured bot id changes. A recorded selector may
     * never route an update through the other bot if an id is reassigned. Older jobs have no recorded selector.
     */
    public static function keyFor(int $botId, ?TelegramBotKey $acceptedBot = null): ?TelegramBotKey
    {
        $configured = TelegramBotIdentity::keyForId($botId);

        if ($acceptedBot === null || $configured === $acceptedBot) {
            return $configured;
        }

        return $configured === null && $acceptedBot === TelegramBotKey::Main && $botId > 0 ? TelegramBotKey::Main : null;
    }

    public function for(int $botId, ?TelegramBotKey $acceptedBot = null): ?UpdateProcessor
    {
        return match (self::keyFor($botId, $acceptedBot)) {
            TelegramBotKey::Main => $this->container->make(UpdateProcessor::class),
            TelegramBotKey::Support => $this->container->make(SupportUpdateProcessor::class),
            null => null,
        };
    }
}
