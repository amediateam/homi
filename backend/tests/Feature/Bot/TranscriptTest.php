<?php

use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Services\Identity\UserResolver;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Str;
use Tests\Support\Bot\Conversation;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, conversation tests 3–7: the transcripts of `tests/Fixtures/Bot/transcripts/` run through the conversation
 * runner against toy handlers that exist only here — `/hello` (a catalogue text), `/menu` (a message with a radar
 * button and a toast button), `/radar` and the button `nw` (both marked `radar`), and `to` (a toast). A transcript
 * with `locales` runs once per locale. `setup` may block the user or set configuration values.
 */

final class TranscriptHello implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage(BotText::get('common.unknown_command', [], $ctx->locale))];
    }
}

final class TranscriptMenu implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage('menu', InlineKeyboard::make()
            ->callback(BotText::plain('radar.open_list', [], $ctx->locale), 'k1:nw')
            ->callback('Toast', 'k1:to'))];
    }
}

final class TranscriptRadar implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        throw new LogicException('A radar handler ran while radars are off.');
    }
}

final class TranscriptButtons implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return $p->args === [];
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        if ($p->action === 'nw') {
            throw new LogicException('A radar button ran while radars are off.');
        }

        return [new Toast(BotText::plain('toasts.saved', [], $ctx->locale))];
    }
}

/** @return array<string, array{0: string, 1: string}> every transcript in each of its locales */
function botTranscripts(): array
{
    $cases = [];

    foreach (glob(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/*.json') ?: [] as $path) {
        $transcript = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        foreach ($transcript['locales'] ?? [$transcript['locale']] as $locale) {
            $cases[$transcript['name'].' ('.$locale.')'] = [$path, $locale];
        }
    }

    return $cases;
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'radar.creation_enabled' => true]);
    $this->freezeTime();
    app()->instance(HandlerRegistry::class, (new HandlerRegistry)
        ->command('hello', TranscriptHello::class)
        ->command('menu', TranscriptMenu::class)
        ->command('radar', TranscriptRadar::class, radar: true)
        ->callback('nw', TranscriptButtons::class, radar: true)
        ->callback('to', TranscriptButtons::class));
});

it('has the five transcripts of WP-51 in the format of the specification', function (): void {
    $names = array_map(fn (string $path): string => basename($path, '.json'), glob(dirname(__DIR__, 2).'/Fixtures/Bot/transcripts/*.json') ?: []);

    expect($names)->toEqualCanonicalizing(['stale-callback', 'first-contact-locale', 'rate-limit', 'blocked-user', 'radar-soon']);

    foreach (botTranscripts() as [$path]) {
        $transcript = json_decode((string) file_get_contents($path), true);
        expect($transcript)->toHaveKeys(['name', 'covers', 'oracle', 'user', 'locale', 'steps'])
            ->and($transcript['covers'])->toHaveKeys(['handlers', 'buttons', 'texts'])
            ->and($transcript['oracle'])->toBeIn(['audit', 'spec']);
    }
});

it('runs the transcript', function (string $path, string $locale): void {
    $transcript = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    config($transcript['setup']['config'] ?? []);

    if (($transcript['setup']['blocked'] ?? false) === true) {
        $user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($transcript['user']) - ord('A'), $locale, false, false);
        AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);
    }

    $conversation = conversation($transcript['user'], $locale);

    foreach ($transcript['steps'] as $step) {
        foreach (range(1, $step['repeat'] ?? 1) as $ignored) {
            runTranscriptStep($conversation, $step);
        }
    }

    $conversation->expectNothing();
})->with(botTranscripts());

/** @param  array{in: array<string, mixed>, out?: list<array<string, mixed>>}  $step */
function runTranscriptStep(Conversation $conversation, array $step): void
{
    expect($step['in'])->toHaveCount(1);
    $method = Str::camel((string) array_key_first($step['in']));
    $argument = $step['in'][array_key_first($step['in'])];
    $arguments = match (true) {
        $argument === null => [],
        is_array($argument) => $argument,
        default => [$argument],
    };

    $conversation->{$method}(...$arguments);

    foreach ($step['out'] ?? [] as $out) {
        $conversation->expectCall($out);
    }

    $conversation->expectNothing();
}
