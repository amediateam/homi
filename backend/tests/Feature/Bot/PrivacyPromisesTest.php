<?php

use App\Casts\EncryptedJsonPayload;
use App\Features\LlmVoiceQueries;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Tests\Support\ErasureFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 6 and the promise table of "/privacy and the promises" (BR-BOT-085 … BR-BOT-094; decisions L1,
 * L2): one case per promise the policy makes, twelve rows. A row whose mechanism belongs to a later package is a Pest
 * `todo` naming it. Row 4 renders the four states of the language-model sentence; rows 11 and 12 read their values from
 * `config/retention.php`.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => 'homi_support_test',
        'brand.privacy_url' => 'https://homi.test/privacy',
    ]);
});

/** @return array<string, mixed> the retention entry of a table */
function promiseRetention(string $table): array
{
    return config('retention.tables')[$table] ?? [];
}

it('row 1: stores no name or contact of a bot user — no name on the user, none in the ledger; the exceptions live in erasable owner tables', function (): void {
    FakeBotApi::install();
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'ru', 'somebody_handle');
    $factory->post($factory->command('/start'))->assertOk();

    $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
    $ledger = (string) json_encode(TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): mixed => $row->payload)->all(), JSON_UNESCAPED_UNICODE);

    expect($user->name)->toBeNull()
        ->and($ledger)->not->toContain('first_name')->not->toContain('somebody_handle')
        ->and(Schema::getColumnListing('owner_verifications'))->toEqualCanonicalizing(['id', 'user_id', 'phone_hmac', 'verified_at', 'created_at', 'updated_at'])
        ->and(Schema::hasColumn('owner_listings', 'phone'))->toBeTrue()
        ->and(Schema::hasColumn('contact_requests', 'seeker_first_name'))->toBeTrue()
        ->and(config('erasure.tables'))->toHaveKeys(['owner_listings', 'contact_requests', 'owner_verifications']);
});

it('row 2: keeps the action log 180 days', function (): void {
    expect(promiseRetention('user_action_log')['rule']['days'])->toBe(180)
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => '']))->toContain('180 дней');
});

it('row 2: the bot\'s events carry ids only')->todo('WP-58 records the bot\'s events in the action log');

it('row 3: keeps three profile flags of Telegram for weighing votes, never the name or the photo', function (): void {
    expect(Schema::hasColumns('users', ['is_premium', 'has_username', 'has_photo']))->toBeTrue()
        ->and(Schema::hasColumn('users', 'photo_url'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'username'))->toBeFalse();
});

it('row 4: names the language model by the gateway — not configured, configured with a name, configured without one, voice on', function (bool $configured, ?string $vendor, bool $voice, array $keys, string $name): void {
    if ($configured) {
        config(['ai.default' => 'openai', 'ai.text_model' => 'model-a', 'ai.default_for_transcription' => 'openai', 'ai.transcription_model' => 'whisper-a', 'ai.providers.openai.key' => 'test-key-a']);
    }

    config(['brand.llm_vendor' => $vendor]);

    if ($voice) {
        Feature::globally()->activate(LlmVoiceQueries::class);
    }

    foreach (['ru', 'uz', 'en'] as $locale) {
        $expected = implode(' ', array_map(fn (string $key): string => BotText::get('privacy.'.$key, $key === 'llm_none' ? [] : ['llm' => $name], $locale), $keys));
        $sentence = app(PrivacyText::class)->llmSentence($locale)->toHtml();

        expect($sentence)->toBe($expected)
            ->and(app(PrivacyText::class)->full($locale))->toContain($sentence);
    }
})->with([
    'not configured' => [false, 'OpenAI GPT', false, ['llm_none'], ''],
    'configured with a name' => [true, 'OpenAI GPT', false, ['llm'], 'OpenAI GPT'],
    'configured without one' => [true, null, false, ['llm'], 'openai'],
    'voice on' => [true, 'OpenAI GPT', true, ['llm', 'llm_voice'], 'OpenAI GPT'],
]);

it('row 4: never says "none" while voice can leave without a text provider', function (): void {
    config(['brand.llm_vendor' => null, 'ai.default_for_transcription' => 'whisperhost', 'ai.transcription_model' => 'w', 'ai.providers.whisperhost.key' => 'k']);
    Feature::globally()->activate(LlmVoiceQueries::class);

    $sentence = app(PrivacyText::class)->llmSentence('ru')->toHtml();

    expect($sentence)->not->toContain(BotText::get('privacy.llm_none'))
        ->and($sentence)->toBe(BotText::get('privacy.llm_voice', ['llm' => 'whisperhost']));
});

it('row 4: says "none" while the voice switch is on but no transcription provider is configured, so no audio can leave', function (): void {
    Feature::globally()->activate(LlmVoiceQueries::class);

    expect(app(PrivacyText::class)->llmSentence('ru')->toHtml())->toBe(BotText::get('privacy.llm_none'));
});

it('row 5: drops a location before the ledger stores the update', function (): void {
    FakeBotApi::install();
    $factory = new UpdateFactory;
    $update = $factory->text('x');
    unset($update['message']['text']);
    $update['message']['location'] = ['latitude' => 41.311081, 'longitude' => 69.240562];

    $factory->post($update)->assertOk();

    expect((string) json_encode(TelegramUpdate::query()->sole()->payload))->not->toContain('41.311081')->not->toContain('69.240562')->not->toContain('"location":{');
});

it('row 6: names PostHog in the EU, and asks for the person\'s deletion on erasure', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();

    app(ErasureService::class)->erase($user, 'bot');

    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
    expect(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('серверы в ЕС')
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'en'))->toContain('servers in the EU');
});

it('row 6: the configured PostHog hosts are the EU ones the text names')->todo('the production track sets POSTHOG_HOST and POSTHOG_API_HOST (blank in .env.example) to the EU hosts, WP-70');

it('row 7: names the support contact instead of a support bot, whose messages the bot does not process', function (): void {
    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(app(PrivacyText::class)->full($locale))->toContain('@homi_support_test')->not->toContain('90 дней), чтобы ответ')->not->toContain('бот поддержки');
    }
});

it('row 8: edits the sent cards when the listing source withdraws the listing')->todo('WP-57 builds the withdrawn-card edit (WithdrawnCardEditTest)');

it('row 9: erases the number, texts and photos of an owner listing 90 days after it left the feed; other listings are not stored', function (): void {
    $rule = promiseRetention('owner_listings')['rule'];

    expect($rule['days'])->toBe(90)
        ->and($rule['column'])->toBe('left_feed_at')
        ->and($rule['columns'])->toContain('phone', 'description', 'photo_set')
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('у себя не хранит');
});

it('row 10: deletes at once on «Удалить мои данные»', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();

    app(ErasureService::class)->erase($user, 'bot');

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('row 10: the backups keep erased data at most 21 days')->todo('WP-70 and the production track confirm the backup retention');

it('row 11: keeps a message whose processing failed encrypted for at most 14 days', function (): void {
    $rule = promiseRetention('telegram_updates')['rule'];

    expect($rule['days'])->toBe(14)
        ->and($rule['column'])->toBe('created_at')
        ->and((new TelegramUpdate)->getCasts()['payload'])->toBe(EncryptedJsonPayload::class)
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('зашифрованным до 14 дней');
});

it('row 12: logs a language-model call 180 days with its date, model, size and cost, never its text', function (): void {
    $rule = promiseRetention('llm_calls')['rule'];

    expect($rule['days'])->toBe(180)
        ->and(Schema::getColumnListing('llm_calls'))->toContain('model', 'input_tokens', 'cost_micro_usd', 'created_at', 'masked_input_sha256')
        ->and(array_intersect(Schema::getColumnListing('llm_calls'), ['input', 'text', 'prompt', 'output', 'user_id']))->toBe([])
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('на 180 дней — дату, модель, объём и стоимость, без самого текста');
});
