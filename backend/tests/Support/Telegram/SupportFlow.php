<?php

namespace Tests\Support\Telegram;

use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\SupportRelay;
use RuntimeException;
use Tests\TestCase;

/**
 * Test helper for configuring the support bot, posting updates and running the support job until settled.
 */
final class SupportFlow
{
    /** @param  list<int>  $operators */
    public static function configure(array $operators = [601, 602]): void
    {
        config([
            'telegram.support.token' => UpdateFactory::SUPPORT_TOKEN,
            'telegram.support.webhook_secret' => UpdateFactory::SUPPORT_SECRET,
            'telegram.support.webhook_url' => UpdateFactory::SUPPORT_URL,
            'telegram.support.operator_ids' => $operators,
        ]);
    }

    /**
     * @param  array{update_id: int, message?: array<string, mixed>, my_chat_member?: array<string, mixed>}  $update
     */
    public static function run(TestCase $test, UpdateFactory $factory, array $update, int $attempts = 8): void
    {
        $factory->postSupport($update)->assertOk();
        $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']);

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $job->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            if (! $job->job->isReleased()) {
                return;
            }

            $test->travel(2)->seconds();
        }

        throw new RuntimeException('Support update was repeatedly deferred.');
    }

    /**
     * @param  array{update_id: int, message: array<string, mixed>, ...}  $message
     * @return array{update_id: int, message: array{reply_to_message: array{message_id: int, ...}, ...}, ...}
     */
    public static function reply(array $message, int $operator): array
    {
        $message['message']['reply_to_message']['message_id'] = SupportRelay::query()->where('operator_chat_id', $operator)->latest('id')->firstOrFail()->operator_message_id;

        return $message;
    }
}
