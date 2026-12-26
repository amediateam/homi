<?php

use App\Enums\Access\AccessGrantState;
use App\Features\LlmVoiceQueries;
use App\Models\AccessGrant;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\PrivacyText;
use Illuminate\Support\HtmlString;
use Laravel\Pennant\Feature;
use Tests\Support\AdFixtures;
use Tests\Support\Telegram\Catalogue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 5 (BOT-020, TXT-BOT-083, BTN-076; decisions 7, L1, L3): `/privacy` sends the policy of the user's
 * language with `🗑 Удалить мои данные` (`k1:pv:dl`) under the last message. The `ru` text equals its oracle
 * (`texts.ru.json`, decided Q-SEC-021); a text longer than 4 096 characters is cut between paragraphs into several
 * messages; a placeholder value is escaped; the policy is answered for a user the access gate refuses — an operator's
 * block included (security review S2: `/privacy` is `blockFree`) — and while radars are off; no language names the
 * legacy product or its vendor. The policy fits two messages, or up to three with ads in Uzbek and English.
 * The tests run with the EU PostHog host, so the policy names «серверы в ЕС» (S4; the other hosts are row 6 of
 * `PrivacyPromisesTest`). The four states of the language-model sentence are row 4 of `PrivacyPromisesTest`.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => 'homi_support_test',
        'brand.site_url' => 'https://homi.test',
        'brand.privacy_url' => 'https://homi.test/privacy',
        'analytics.posthog.host' => 'https://eu.i.posthog.com',
    ]);
    $this->api = FakeBotApi::install();
});

/** Configures a text provider for the query parser, optionally with voice on, and a display name. */
function privacyProvider(?string $vendor = null, bool $voice = false): void
{
    config([
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.default_for_transcription' => 'openai',
        'ai.transcription_model' => 'whisper-a',
        'ai.providers.openai.key' => 'test-key-a',
        'brand.llm_vendor' => $vendor,
    ]);

    if ($voice) {
        Feature::globally()->activate(LlmVoiceQueries::class);
    }
}

/** @return list<array<string, mixed>> the parameters of the `sendMessage` calls */
function privacySent(FakeBotApi $api): array
{
    return array_values(array_map(fn (array $call): array => $call[1], array_filter($api->calls(), fn (array $call): bool => $call[0] === 'sendMessage')));
}

/** Sends `/privacy` and checks the shape every answer has: texts within the limit, the button only under the last. */
function privacyAsk(FakeBotApi $api, string $locale = 'ru'): array
{
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/privacy'))->assertOk();
    $sent = privacySent($api);
    $last = array_pop($sent);

    foreach ($sent as $message) {
        expect($message)->not->toHaveKey('reply_markup')
            ->and(Html::length($message['text']))->toBeLessThanOrEqual(Html::TEXT_LIMIT);
    }

    expect($last['reply_markup'])->toBe(['inline_keyboard' => [[['text' => BotText::plain('privacy.delete_button', [], $locale), 'callback_data' => 'k1:pv:dl']]]])
        ->and(Html::length($last['text']))->toBeLessThanOrEqual(Html::TEXT_LIMIT)
        ->and($last['parse_mode'])->toBe('HTML');

    return [...$sent, $last];
}

it('sends the ru policy as its oracle, without a language model, with the delete button', function (): void {
    $sent = privacyAsk($this->api);
    $oracle = Catalogue::fixture('texts.ru.json')['texts']['TXT-BOT-083'];

    expect($sent)->toHaveCount(2)
        ->and($oracle['decided'])->toBe('Q-SEC-021')
        ->and(Catalogue::normalise(implode("\n\n", array_column($sent, 'text'))))->toBe(Catalogue::normalise($oracle['samples'][0]['text']))
        ->and($sent[0]['text'])->toContain(BotText::get('privacy.llm_none'))
        ->and($sent[0]['chat_id'])->toBe(UpdateFactory::FIRST_USER_ID);
    $this->api->assertNoViolations();
});

it('sends the policy in uz and en: the whole text of the language, in order, cut only between paragraphs', function (string $locale, bool $voice): void {
    privacyProvider('OpenAI', $voice);

    $sent = privacyAsk($this->api, $locale);

    expect(implode("\n\n", array_column($sent, 'text')))->toBe(app(PrivacyText::class)->full($locale))
        ->and($sent[0]['text'])->toStartWith('🔒 ');

    foreach ($sent as $message) {
        expect($message['text'])->not->toStartWith("\n")->not->toEndWith("\n");
    }
})->with(['uz', 'en', 'ru'])->with(['text only' => false, 'voice on' => true]);

it('sends a text over 4 096 characters as two messages cut at a paragraph, the button on the second', function (): void {
    privacyProvider(str_repeat('Vendor ', 40), true);
    $full = app(PrivacyText::class)->full('en');

    $sent = privacyAsk($this->api, 'en');

    expect(Html::length($full))->toBeGreaterThan(Html::TEXT_LIMIT)
        ->and($sent)->toHaveCount(2)
        ->and(implode("\n\n", array_column($sent, 'text')))->toBe($full)
        ->and($sent[0])->not->toHaveKey('reply_markup')
        ->and($sent[1])->toHaveKey('reply_markup');
});

it('cuts only between paragraphs and truncates a single paragraph over the limit', function (): void {
    $parts = PrivacyText::split("aaaa\n\nbbbb\n\ncc", 10);
    $long = PrivacyText::split("aaaaaaaaaaaa\n\nb", 5);

    expect(array_map(fn ($part): string => $part->toHtml(), $parts))->toBe(["aaaa\n\nbbbb", 'cc'])
        ->and(array_map(fn ($part): string => $part->toHtml(), $long))->toBe(['aaaa…', 'b'])
        ->and(array_map(fn ($part): string => $part->toHtml(), PrivacyText::split('short')))->toBe(['short']);
});

it('closes the policy with the privacy page of the reader\'s language', function (string $locale, string $page): void {
    config(['brand.privacy_url' => null]);
    $sent = privacyAsk($this->api, $locale);

    expect($sent[array_key_last($sent)]['text'])->toEndWith(' — '.$page);

    config(['brand.privacy_url' => 'https://example.org/legal']);
    expect(app(PrivacyText::class)->full($locale))->toEndWith(' — https://example.org/legal');
})->with([
    'ru' => ['ru', 'https://homi.test/privacy/'],
    'uz' => ['uz', 'https://homi.test/uz/privacy/'],
    'en' => ['en', 'https://homi.test/en/privacy/'],
]);

it('escapes a placeholder value: the vendor name and the privacy address', function (): void {
    privacyProvider('Vendor <b>&</b>');
    config(['brand.privacy_url' => null, 'brand.site_url' => 'https://homi.test']);

    $text = implode("\n\n", array_column(privacyAsk($this->api), 'text'));

    expect($text)->toContain('Vendor &lt;b&gt;&amp;&lt;/b&gt;')->not->toContain('<b>&</b>')
        ->and($text)->toContain('homi.test');
});

it('answers a user the access gate refuses — private mode, an invite mode, the pause', function (string $mode, bool $paused): void {
    config(['access.mode' => $mode, 'access.paused' => $paused]);
    $factory = new UpdateFactory;
    $factory->post($factory->command('/start'))->assertOk();
    $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
    $before = count(privacySent($this->api));

    expect(app(AccessGate::class)->decide($user)->granted())->toBeFalse();

    $factory->post($factory->command('/privacy'))->assertOk();

    $sent = array_slice(privacySent($this->api), $before);

    expect($sent)->not->toBeEmpty()
        ->and($sent[array_key_last($sent)]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:pv:dl');
})->with([
    'private' => ['private', false],
    'invite' => ['invite', false],
    'paused' => ['open', true],
]);

it('answers a user an operator blocked, whose other commands get nothing (S2)', function (): void {
    $factory = new UpdateFactory;
    $user = $factory->known();
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);

    $factory->post($factory->command('/help'))->assertOk();

    expect($this->api->calls())->toBe([]);

    $factory->post($factory->command('/privacy'))->assertOk();

    $sent = privacySent($this->api);
    expect($sent)->toHaveCount(2)
        ->and(implode("\n\n", array_column($sent, 'text')))->toBe(app(PrivacyText::class)->full('ru'))
        ->and($sent[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:pv:dl');
});

it('counts /privacy of a blocked user against the limits: past the window it is dropped silently (S2)', function (): void {
    $this->freezeTime();
    config(['bot.limits.interactive_per_minute' => 3]);
    $factory = new UpdateFactory;
    $user = $factory->known();
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);

    foreach (range(1, 6) as $ignored) {
        $factory->post($factory->command('/privacy'))->assertOk();
    }

    $texts = array_column(privacySent($this->api), 'text');
    $counts = array_count_values($texts);
    $policy = app(PrivacyText::class)->messages('ru');

    foreach ($policy as $message) {
        expect($counts[$message->toHtml()] ?? 0)->toBe(3);
    }

    expect(count($texts))->toBeLessThanOrEqual(3 * count($policy) + 1);
});

it('answers while radars are switched off: /privacy is no radar entry', function (): void {
    config(['radar.creation_enabled' => false]);

    expect(privacyAsk($this->api))->toHaveCount(2)
        ->and(array_column($this->api->calls(), 1))->each->not->toHaveKey('text', BotText::get('radar.soon'));
});

it('names neither the legacy product nor a fixed vendor in any language, in any language-model state', function (string $locale, ?string $vendor, bool $voice): void {
    if ($vendor !== null || $voice) {
        privacyProvider($vendor, $voice);
    }

    $text = app(PrivacyText::class)->full($locale);

    expect(mb_strtolower($text))->not->toContain('kvadro')->not->toContain('gemini')->not->toContain('google')
        ->not->toContain('бот поддержки')->not->toContain('support bot')->not->toContain('qoʻllab-quvvatlash botiga')
        ->and($text)->toContain('HOMI')->toContain('@homi_support_test');
})->with(['ru', 'uz', 'en'])->with([
    'none' => [null, false],
    'named' => ['OpenAI', false],
    'voice' => ['OpenAI', true],
]);

it('sends the whole policy in at most two messages, or three with ads in Uzbek and English, with the longest support name Telegram allows', function (string $locale, array $llm, string $host, string $analytics, bool $ads, bool $supportBot): void {
    config([
        'brand.support_username' => str_repeat('s', 32),
        'brand.site_url' => 'https://staging.homi.uz',
        // Blank, so the address is the page of the language, the longest one (`/uz/privacy/`); it is counted as text.
        'brand.privacy_url' => null,
        'analytics.posthog.host' => $host,
    ]);

    if (in_array('llm', $llm, true)) {
        config(['ai.default' => 'openai', 'ai.text_model' => 'model-a', 'ai.providers.openai.key' => 'test-key-a', 'brand.llm_vendor' => 'OpenAI GPT']);
    }

    if (in_array('llm_voice', $llm, true)) {
        config(['ai.default_for_transcription' => 'whisperhost', 'ai.transcription_model' => 'whisper-a', 'ai.providers.whisperhost.key' => 'test-key-w']);
        Feature::globally()->activate(LlmVoiceQueries::class);
    }

    if ($ads) {
        AdFixtures::on();
    }

    if ($supportBot) {
        SupportFlow::configure();
    }

    $full = app(PrivacyText::class)->full($locale);
    $messages = array_map(fn (HtmlString $message): string => $message->toHtml(), app(PrivacyText::class)->messages($locale));
    $sentences = ['llm' => ['llm' => 'OpenAI GPT'], 'llm_voice' => ['llm' => 'whisperhost'], 'llm_none' => [], 'analytics_eu' => [], 'analytics' => [], 'analytics_none' => [], 'ads' => [], 'support' => [], 'support_bot' => []];
    $shown = array_keys(array_filter($sentences, fn (array $params, string $key): bool => str_contains($full, BotText::get('privacy.'.$key, $params, $locale)), ARRAY_FILTER_USE_BOTH));

    expect($shown)->toBe([...$llm, $analytics, ...($ads ? ['ads'] : []), $supportBot ? 'support_bot' : 'support'])
        ->and(count($messages))->toBeLessThanOrEqual($ads && ($locale === 'uz' || ($locale === 'en' && $supportBot && in_array('llm', $llm, true))) ? 3 : 2)
        ->and(implode("\n\n", $messages))->toBe($full)
        ->and($full)->toEndWith('https://staging.homi.uz'.['ru' => '', 'uz' => '/uz', 'en' => '/en'][$locale].'/privacy/');

    foreach ($messages as $message) {
        expect(Html::length($message))->toBeLessThanOrEqual(Html::TEXT_LIMIT);
    }
})->with(['ru', 'uz', 'en'])->with([
    'no language model' => [['llm_none']],
    'text' => [['llm']],
    'voice' => [['llm_voice']],
    'text and voice of two providers' => [['llm', 'llm_voice']],
])->with([
    'EU analytics' => ['https://eu.i.posthog.com', 'analytics_eu'],
    'other analytics' => ['https://us.i.posthog.com', 'analytics'],
    'no analytics' => ['', 'analytics_none'],
])->with(['ads off' => [false], 'ads on' => [true]])->with(['ordinary support account' => [false], 'support bot' => [true]]);
