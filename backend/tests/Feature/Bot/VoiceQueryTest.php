<?php

use App\Features\LlmQueryParsing;
use App\Jobs\Telegram\TranscribeVoiceQuery;
use App\Models\LlmCall;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\StructuredAnonymousAgent;
use Laravel\Ai\Transcription;
use Laravel\Pennant\Feature;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 part B, "Tests" feature row 9 (BOT-056; Q-BOT-005): a voice query through the webhook, the router's voice
 * handler and the `llm` job on the test run's sync queue: `getFile`, the download into memory, the transcription and
 * then the query parser, both on the laravel/ai fakes, with every stray HTTP request refused. A voice above
 * `bot.voice.max_seconds` or `bot.voice.max_bytes` answers `voice.too_long` and downloads nothing; a failed
 * transcription answers TXT-BOT-043 once, without a retry; the 👌 goes on the voice message.
 */

beforeEach(function (): void {
    WizardHarness::installReview();
    Http::preventStrayRequests();
    config([
        'brand.support_username' => 'homi_support_test',
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.default_for_transcription' => 'openai',
        'ai.transcription_model' => 'stt-a',
        'ai.providers.openai.key' => 'test-key-a',
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
});

/** Transcribes every voice into the text. */
function voiceTranscript(string ...$texts): void
{
    Transcription::fake(array_map(static fn (string $text): Closure => static fn (TranscriptionPrompt $prompt): TranscriptionResponse => new TranscriptionResponse($text, collect(), new TranscriptionUsage(audioSeconds: null), new Meta($prompt->provider->name(), $prompt->model)), $texts));
}

const VOICE_RU_01 = ['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'city' => 'tashkent', 'districts' => ['yunusobod'], 'price_max' => 600, 'price_currency' => 'USD'];

const VOICE_REVIEW = ['parts' => ['TXT-BOT-040', '🏠 Аренда · квартира · 2 комн.', '📍 Ташкент · Юнусабад', '💰 до $600/мес', 'bot.summary.owner.any', 'TXT-BOT-041', '📡 По последней неделе — ≈3 объявления в день (дубли из разных каналов — одной карточкой).', 'bot.review.closing']];

const VOICE_NOT_UNDERSTOOD_KEYBOARD = [['bot.buttons.new_radar'], ['bot.buttons.write_support']];

it('transcribes a 5-second voice and answers it like the text: getFile, the download, 👌 on the voice and the review', function (): void {
    voiceTranscript('двушка в Юнусабаде до 600$');
    StructuredAnonymousAgent::fake([VOICE_RU_01]);
    $chat = conversation();

    $chat->sendVoice(5)->expectReaction('👌')->expectNew(VOICE_REVIEW)->expectNothing();

    expect($chat->api()->methods())->toBe(['getFile', 'downloadFile', 'setMessageReaction', 'sendMessage'])
        ->and($chat->api()->calls()[0][1])->toBe(['file_id' => 'synthetic-voice-file'])
        ->and(WizardHarness::state()?->step)->toBe('review');
    Transcription::assertGenerated(fn (TranscriptionPrompt $prompt): bool => $prompt->provider->name() === 'openai' && $prompt->model === 'stt-a');
    expect(LlmCall::query()->orderBy('created_at')->pluck('task')->all())->toEqualCanonicalizing(['voice', 'query']);
});

it('answers TXT-BOT-043 without a reaction when the transcript is «привет»', function (): void {
    voiceTranscript('привет');
    StructuredAnonymousAgent::fake([[]]);

    conversation()->sendVoice(4)->expectNew('TXT-BOT-043', VOICE_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();
});

it('answers a 90-second voice with voice.too_long and calls no getFile', function (): void {
    voiceTranscript('двушка');
    StructuredAnonymousAgent::fake([]);
    $chat = conversation();

    $chat->sendVoice(90)->expectNew(['bot.voice.too_long', ['seconds' => '60']], [])->expectNothing();

    expect($chat->api()->methods())->toBe(['sendMessage']);
    Transcription::assertNothingGenerated();
});

it('answers a voice larger than voice.max_bytes with voice.too_long and downloads nothing', function (bool $inUpdate): void {
    voiceTranscript('двушка');
    $chat = conversation();
    $size = 1_048_577;

    if ($inUpdate) {
        $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'ru');
        $update = $factory->voice();
        $update['message']['voice']['file_size'] = $size;
        $factory->post($update)->assertOk();
        expect($chat->api()->methods())->toBe(['sendMessage']);
    } else {
        $chat->api()->answer('getFile', FakeBotApi::ok(['file_id' => 'synthetic-voice-file', 'file_unique_id' => 'v1', 'file_size' => $size, 'file_path' => 'voice/file_1.oga']));
        $chat->sendVoice(5)->expectNew(['bot.voice.too_long', ['seconds' => '60']], [])->expectNothing();
        expect($chat->api()->methods())->toBe(['getFile', 'sendMessage']);
    }

    Transcription::assertNothingGenerated();
})->with(['by the size in the update' => [true], 'by the size getFile gives' => [false]]);

it('answers TXT-BOT-043 once, without a retry, when the transcription fails', function (): void {
    Transcription::fake(static fn (): never => throw new RuntimeException('synthetic transcription failure'));
    StructuredAnonymousAgent::fake([]);

    conversation()->sendVoice(5)->expectNew('TXT-BOT-043', VOICE_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    expect(LlmCall::query()->sole()->only(['task', 'status', 'error_code']))->toBe(['task' => 'voice', 'status' => 'unavailable', 'error_code' => 'provider_error']);
    StructuredAnonymousAgent::assertNeverPrompted();
});

it('answers TXT-BOT-043 and downloads nothing while no transcription provider is configured', function (): void {
    voiceTranscript('двушка');
    config(['ai.transcription_model' => null]);
    $chat = conversation();

    $chat->sendVoice(5)->expectNew('TXT-BOT-043', VOICE_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    expect($chat->api()->methods())->toBe(['sendMessage']);
    Transcription::assertNothingGenerated();
});

it('answers TXT-BOT-043 when the download fails', function (): void {
    voiceTranscript('двушка');
    $chat = conversation();
    $chat->api()->answer('downloadFile', FakeBotApi::file('', 404));

    $chat->sendVoice(5)->expectNew('TXT-BOT-043', VOICE_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    Transcription::assertNothingGenerated();
});

it('answers voice.too_long when the downloaded bytes are larger than voice.max_bytes, and transcribes nothing', function (): void {
    voiceTranscript('двушка');
    $chat = conversation();
    $chat->api()->answer('downloadFile', FakeBotApi::file(str_repeat('x', 1_048_577)));

    $chat->sendVoice(5)->expectNew(['bot.voice.too_long', ['seconds' => '60']], [])->expectNothing();

    Transcription::assertNothingGenerated();
});

it('does nothing for a voice job queued before radars were switched off', function (): void {
    voiceTranscript('двушка');
    $api = FakeBotApi::install();
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    config(['radar.creation_enabled' => false]);

    app()->call([new TranscribeVoiceQuery($user, UpdateFactory::FIRST_USER_ID, 7, 'ru', 'synthetic-voice-file', 5, 'audio/ogg'), 'handle']);

    Transcription::assertNothingGenerated();
    expect($api->calls())->toBe([]);
});

it('answers the 11th voice of an hour with one notice and queues no job for it', function (): void {
    voiceTranscript(...array_fill(0, 10, 'привет'));
    StructuredAnonymousAgent::fake(array_fill(0, 10, []));
    $chat = conversation();

    foreach (range(1, 10) as $ignored) {
        $chat->sendVoice(3)->expectNew('TXT-BOT-043', VOICE_NOT_UNDERSTOOD_KEYBOARD);
    }

    $chat->sendVoice(3)->expectNew('bot.common.slow_down')->expectNothing();
    $chat->sendVoice(3)->expectNothing();

    expect(LlmCall::query()->where('task', 'voice')->count())->toBe(10);
});

it('masks a phone in the transcript before the parser\'s provider sees it', function (): void {
    voiceTranscript('двушка в Юнусабаде, звоните +998 00 765 43 21');
    $prompts = [];
    StructuredAnonymousAgent::fake(function (string $prompt) use (&$prompts): array {
        $prompts[] = $prompt;

        return VOICE_RU_01;
    });

    conversation()->sendVoice(6)->expectReaction('👌')->expectNew(VOICE_REVIEW);

    expect($prompts)->toHaveCount(1)
        ->and($prompts[0])->toContain('⟦PHONE_1⟧')->not->toContain('765 43 21');
});

it('answers bot.radar.soon while radars are off, and queues nothing', function (): void {
    voiceTranscript('двушка');
    config(['radar.creation_enabled' => false]);
    Queue::fake([TranscribeVoiceQuery::class]);
    $chat = conversation();

    $chat->sendVoice(5)->expectNew('bot.radar.soon')->expectNothing();

    Queue::assertNotPushed(TranscribeVoiceQuery::class);
    expect($chat->api()->methods())->toBe(['sendMessage']);
    Transcription::assertNothingGenerated();
});
