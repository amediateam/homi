<?php

use App\Casts\EncryptedJsonPayload;
use App\Enums\Delivery\CardMessageState;
use App\Features\LlmVoiceQueries;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\ActionLogEntry;
use App\Models\BotListingMessage;
use App\Models\ErasureRequest;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 6 and the promise table of "/privacy and the promises" (BR-BOT-085 … BR-BOT-094; decisions L1,
 * L2; security review S3, S4, S11; specification review R6): one case per promise the policy makes, thirteen rows. A
 * row whose mechanism belongs to a later package is a Pest `todo` naming it. Row 1 checks every erasable table's
 * columns against an allow-list; row 4 renders the four states of the language-model sentence and the two providers;
 * row 6 the analytics sentence of each PostHog host; row 7 the support paragraph with and without the support bot; row
 * 10 reads the backup periods from `docs/infrastructure/backup-recovery.md`; rows 11 and 12 read their values from `config/retention.php`, row
 * 13 the erasure ledger's columns and retention.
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
        ->and(Schema::getColumnListing('owner_verifications'))->toEqualCanonicalizing(['id', 'user_id', 'phone_hmac', 'verified_at', 'consent_version', 'created_at', 'updated_at'])
        ->and(Schema::hasColumn('owner_listings', 'phone'))->toBeTrue()
        ->and(Schema::hasColumn('contact_requests', 'seeker_first_name'))->toBeTrue()
        ->and(config('erasure.tables'))->toHaveKeys(['owner_listings', 'contact_requests', 'owner_verifications']);
});

it('row 1: keeps no name, phone, username or contact column in an erasable table but the named exceptions (R6)', function (): void {
    $exceptions = [
        'users.name' => 'starter-kit column, nullable; never written for a Telegram user (asserted null above)',
        'users.email' => 'starter-kit column, nullable; never written for a Telegram user',
        'users.email_verified_at' => 'starter-kit column, nullable; never written for a Telegram user',
        'users.has_username' => 'a flag of row 3, not the username',
        'owner_verifications.phone_hmac' => 'the keyed hash of the number (row 1), never the number',
        'owner_listings.phone' => 'DEC-72: the owner\'s own number with his listing (the owner-cabinet paragraph)',
        'owner_listings.phone_author_key' => 'DEC-72: the keyed author key of that number',
        'owner_listings.phone_error' => 'DEC-72: the check result of that number',
        'owner_listings.phone_window_until' => 'DEC-72: the phone window of that number',
        'owner_listings.phone_consented_at' => 'DEC-72: the consent to show that number',
        'owner_listings.phone_consent_version' => 'DEC-72: the version of that consent',
        'owner_listings.contact_mode' => 'DEC-72: how the owner is contacted, no contact',
        'contact_requests.seeker_first_name' => 'DEC-76: the seeker\'s first name the owner sees, erased with the request texts',
        'user_action_log.name' => 'the name of the action, not of a person',
        'personal_access_tokens.name' => 'the label of an API token',
    ];
    $found = [];

    foreach (array_keys(config('erasure.tables')) as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            if (preg_match('/(^|_)(name|phone|username|contact|email|vcard)(_|$)/', $column) === 1) {
                $found[] = $table.'.'.$column;
            }
        }
    }

    expect($found)->toEqualCanonicalizing(array_keys($exceptions));
});

it('row 2: keeps no row of the action log longer than 180 days: the longest month, its retention and the day until the next run', function (): void {
    expect(promiseRetention('user_action_log')['rule']['days'])->toBe(180)
        ->and(31 + config('partitions.tables.user_action_log.retention_days') + 1)->toBeLessThanOrEqual(180)
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => '']))->toContain('хранится до 180 дней');
});

it('row 2: the bot\'s events carry ids only: no name, Telegram id, message text or link value, and no property that could hold free text', function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    Queue::fake([RefreshWelcomeCounters::class]);
    FakeBotApi::install();
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'ru', 'somebody_handle');
    $factory->post($factory->command('/start', 's_web_Insta--l100001--vabc123def4'))->assertOk();
    $factory->post($factory->command('/foo', 'Synthetic words '.UpdateFactory::PHONE))->assertOk();

    $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
    $rows = ActionLogEntry::query()->get();
    $stored = mb_strtolower((string) json_encode(DB::table('user_action_log')->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    expect($rows->pluck('name')->all())->toEqualCanonicalizing(['bot_command', 'bot_started', 'bot_command'])
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$user->id])
        ->and($rows->where('name', 'bot_command')->pluck('props')->all())->toEqualCanonicalizing([['command' => 'start'], ['command' => 'unknown']]);

    foreach ([(string) UpdateFactory::FIRST_USER_ID, 'somebody_handle', 'synthetic', 'insta', 'abc123def4', '100001', ltrim(UpdateFactory::PHONE, '+')] as $personal) {
        expect($stored)->not->toContain($personal);
    }

    $events = array_filter(config('analytics.events'), fn (string $name): bool => str_starts_with($name, 'bot_'), ARRAY_FILTER_USE_KEY);
    expect($events)->not->toBe([]);

    foreach ($events as $name => $properties) {
        foreach ($properties as $property => $rule) {
            expect($rule['type'])->toBe('enum', "{$name}.{$property}");
        }
    }
});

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

it('row 4: names the transcription provider in the voice sentence when it is not the text provider, and the brand name only for the text one (S1)', function (): void {
    config([
        'ai.default' => 'openai', 'ai.text_model' => 'model-a', 'ai.providers.openai.key' => 'test-key-a',
        'ai.default_for_transcription' => 'whisperhost', 'ai.transcription_model' => 'whisper-a', 'ai.providers.whisperhost.key' => 'test-key-w',
        'brand.llm_vendor' => 'OpenAI GPT',
    ]);
    Feature::globally()->activate(LlmVoiceQueries::class);

    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(app(PrivacyText::class)->llmSentence($locale)->toHtml())->toBe(
            BotText::get('privacy.llm', ['llm' => 'OpenAI GPT'], $locale).' '.BotText::get('privacy.llm_voice', ['llm' => 'whisperhost'], $locale),
        );
    }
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

it('row 6: asks PostHog for the person\'s deletion on erasure', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();

    app(ErasureService::class)->erase($user, 'bot');

    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
});

it('row 6: names the EU only for an EU PostHog host, no region for another host, and no analytics for a blank one (S4)', function (string $host, string $key): void {
    config(['analytics.posthog.host' => $host]);

    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(app(PrivacyText::class)->analyticsSentence($locale)->toHtml())->toBe(BotText::get('privacy.'.$key, [], $locale))
            ->and(app(PrivacyText::class)->full($locale))->toContain(BotText::get('privacy.'.$key, [], $locale))
            ->and(app(PrivacyText::class)->full($locale))->not->toContain(':analytics_text');
    }

    $ru = app(PrivacyText::class)->full('ru');
    expect(str_contains($ru, 'серверы в ЕС'))->toBe($key === 'analytics_eu')
        ->and(str_contains($ru, 'PostHog'))->toBe($key !== 'analytics_none');
})->with([
    'the EU ingestion host' => ['https://eu.i.posthog.com', 'analytics_eu'],
    'the EU app host without a scheme' => ['eu.posthog.com', 'analytics_eu'],
    'the US host' => ['https://us.i.posthog.com', 'analytics'],
    'a self-hosted look-alike' => ['https://eu.posthog.com.example.test', 'analytics'],
    'blank' => ['', 'analytics_none'],
]);

it('row 6: the configured PostHog hosts are the EU ones the text names')->todo('the production track sets POSTHOG_HOST and POSTHOG_API_HOST (blank in .env.example) to the EU hosts, WP-70');

it('row 7: names the support contact as an ordinary conversation while no support bot is configured', function (): void {
    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(app(PrivacyText::class)->full($locale))->toContain('@homi_support_test')
            ->toContain(BotText::get('privacy.support', [], $locale))
            ->not->toContain(BotText::get('privacy.support_bot', [], $locale))
            ->not->toContain('бот поддержки');
    }
});

it('row 7: names Telegram, the operators\' own accounts and the periods of a thread once the support bot is configured', function (): void {
    SupportFlow::configure();

    foreach (['ru' => 'операторам в их собственные аккаунты Telegram', 'uz' => 'operatorlarning oʻz Telegram akkauntlariga', 'en' => 'the operators’ own Telegram accounts'] as $locale => $operators) {
        $paragraph = BotText::get('privacy.support_bot', [], $locale);

        expect(app(PrivacyText::class)->full($locale))->toContain($paragraph)->not->toContain(BotText::get('privacy.support', [], $locale))
            ->and($paragraph)->toContain('@homi_support_test', $operators, '30', '12', (string) promiseRetention('support_threads')['rule']['days'], (string) promiseRetention('support_relays')['rule']['days']);
    }
});

it('row 7: promises an answer within 10 days, takes a disagreement with a decision on a listing, and tells of the 12 months of a blocked thread only with the support bot', function (string $locale, string $days, string $review, string $months): void {
    $privacy = app(PrivacyText::class);

    expect($privacy->supportParagraph($locale)->toHtml())->toContain('@homi_support_test', $days, $review)
        ->and($privacy->full($locale))->not->toContain($months);

    SupportFlow::configure();

    expect($privacy->supportParagraph($locale)->toHtml())->toContain('@homi_support_test', $days, $review)
        ->and($privacy->full($locale))->toContain($months);
})->with([
    'ru' => ['ru', 'в течение 10 дней', 'держат на проверке', '12 месяцев'],
    'uz' => ['uz', '10 kun ichida', 'tekshiruvda turgani', '12 oy'],
    'en' => ['en', 'within 10 days', 'held for review', '12 months'],
]);

it('row 7: keeps the ordinary account in the text while the support bot is configured in part', function (string $missing): void {
    SupportFlow::configure();
    config([$missing => null]);

    foreach (['ru', 'uz', 'en'] as $locale) {
        expect(app(PrivacyText::class)->supportParagraph($locale)->toHtml())->toBe(BotText::get('privacy.support', [], $locale));
    }
})->with(['telegram.support.token', 'telegram.support.webhook_url', 'telegram.support.webhook_secret']);

it('row 8: edits the sent cards when the listing source withdraws the listing', function (): void {
    $api = FakeBotApi::install();
    $source = (new FakeListingSource)->withItems([100001 => ['status_text' => 'Withdrawn']]);
    $source->previewsFromItems = true;
    $source->preview = fn (): ListingSummary => $source->items[0];
    $this->app->instance(LegacyListingSource::class, $source);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['testing' => 'legacy'];
    config(['sources.features' => $features, 'legacy.fake' => false]);

    $copy = BotListingMessage::factory()->create(['listing_number' => 100001, 'is_photo' => false]);
    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    $api->assertSent('editMessageText', fn (array $params): bool => str_contains($params['text'], '🚫 Объявление снято')
        && $params['reply_markup'] === ['inline_keyboard' => []]);
    expect($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn);
});

it('row 9: erases the number, texts and photos of an owner listing 90 days after it left the feed', function (): void {
    $rule = promiseRetention('owner_listings')['rule'];

    expect($rule['days'])->toBe(90)
        ->and($rule['column'])->toBe('left_feed_at')
        ->and($rule['columns'])->toContain('phone', 'location', 'shown_location', 'description', 'photo_set');
});

it('row 9: says how long the listings of channels are kept and what stays of a removed number (WP-107)', function (string $locale, string $silence, string $purge, string $raw, string $denial, string $cards): void {
    $rule = promiseRetention('channel_listings')['rule'];
    $text = app(PrivacyText::class)->full($locale);

    expect($rule['days'])->toBe(config('intake.purge_after_days'))
        ->and($rule['columns'])->toContain('text', 'phone', 'contact_username', 'landmark', 'location', 'post_url')
        ->and($text)->toContain(sprintf($silence, config('intake.expire_after_days')))
        ->toContain(sprintf($purge, $rule['days']))
        ->toContain(sprintf($raw, promiseRetention('intake_events')['rule']['days']))
        ->toContain(sprintf($cards, config('delivery.recheck_days')))
        ->and(promiseRetention('channel_phone_denials')['rule']['days'])->toBe(3 * 365)
        ->and($text)->toContain($denial);
})->with([
    'ru' => ['ru', '%d дней нет новостей', 'Ещё через %d дней стираем текст, телефон', 'храним зашифрованными %d дней', 'три года после просьбы или последнего поста', 'за последние %d дней'],
    'uz' => ['uz', '%d kun yangilik boʻlmasa', 'Yana %d kundan keyin matn, telefon', '%d kun shifrlab saqlaymiz', 'oxirgi postdan keyin uch yil', 'Oxirgi %d kunda yuborilgan'],
    'en' => ['en', 'after %d days without news', '%d days later we erase the text, phone', 'kept encrypted for %d days', 'three years after the request or the last post', 'sent in the last %d days'],
]);

it('row 10: deletes at once on «Удалить мои данные»', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();

    app(ErasureService::class)->erase($user, 'bot');

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('row 10: the backups keep erased data about three weeks: the 14 and 7 days of the documented bucket rules', function (): void {
    $document = (string) file_get_contents(base_path('../docs/infrastructure/backup-recovery.md'));

    expect(preg_match('/current objects expire after \*\*(\d+) days\*\*, noncurrent versions \*\*(\d+) days\*\* after that/', $document, $periods))->toBe(1);

    $days = (int) $periods[1] + (int) $periods[2];
    expect($days)->toBe(21);

    foreach (['ru' => 'около трёх недель', 'uz' => 'taxminan uch hafta', 'en' => 'about three weeks'] as $locale => $words) {
        expect(BotText::get('privacy.text', ['llm_text' => '', 'analytics_text' => '', 'contact_text' => '', 'privacy_url' => ''], $locale))->toContain($words)
            ->and(BotText::get('privacy.delete_confirm', [], $locale))->toContain($words)
            ->and(BotText::get('privacy.ads', [], $locale))->toContain((string) $days);
    }
});

it('row 11: keeps a message whose processing failed encrypted for about two weeks (14 days)', function (): void {
    $rule = promiseRetention('telegram_updates')['rule'];

    expect($rule['days'])->toBe(14)
        ->and($rule['column'])->toBe('created_at')
        ->and((new TelegramUpdate)->getCasts()['payload'])->toBe(EncryptedJsonPayload::class)
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('зашифрованным около двух недель');
});

it('row 12: logs a language-model call about half a year (180 days) with its date, model, size and cost, never its text', function (): void {
    $rule = promiseRetention('llm_calls')['rule'];

    expect($rule['days'])->toBe(180)
        ->and(Schema::getColumnListing('llm_calls'))->toContain('model', 'input_tokens', 'cost_micro_usd', 'created_at', 'masked_input_sha256')
        ->and(array_intersect(Schema::getColumnListing('llm_calls'), ['input', 'text', 'prompt', 'output', 'user_id']))->toBe([])
        ->and(BotText::get('privacy.text', ['llm_text' => '', 'privacy_url' => ''], 'ru'))->toContain('храним около полугода — дату, модель, объём, стоимость и отпечаток запроса с секретным ключом, без самого текста');
});

it('says how long the web servers keep addresses and that a copy of the data is made by hand', function (string $locale, string $logs, string $copy): void {
    expect(app(PrivacyText::class)->full($locale))->toMatch($logs)->toMatch($copy);
})->with([
    'ru' => ['ru', '/веб-серверов[^.]* с IP-адресами храним 14 дней/u', '/копия ваших данных[^.]*@homi_support_test[^.]*вручную/u'],
    'uz' => ['uz', '/veb-serverlarining IP-manzillar[^.]* 14 kun saqlaymiz/u', '/Maʼlumotlaringiz nusxasi[^.]*@homi_support_test[^.]*qoʻlda/u'],
    'en' => ['en', '/web server logs[^.]* with IP addresses, are kept for 14 days/u', '/copy of your data[^.]*@homi_support_test[^.]*by hand/u'],
]);

it('says nothing of a session recording while it is off, nor of passing a request to another service', function (string $locale, string $recording, string $relay): void {
    config(['analytics.posthog.host' => 'https://eu.i.posthog.com']);
    $privacy = app(PrivacyText::class);

    expect(config('analytics.client.replay'))->toBeFalse()
        ->and($privacy->analyticsSentence($locale)->toHtml())->not->toMatch($recording)
        ->and($privacy->full($locale))->not->toMatch($relay);
})->with([
    'ru' => ['ru', '/запис|листаете/iu', '/оператор/iu'],
    'uz' => ['uz', '/yozuv|varaqla/iu', '/operator/iu'],
    'en' => ['en', '/record|scroll/iu', '/\boperator/iu'],
]);

it('row 13: keeps after an erasure only the keyed fingerprint of the Telegram id with the block marks — no name, no actions (S3)', function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();
    $telegramId = (int) $user->telegram_user_id;

    app(ErasureService::class)->erase($user, 'bot');

    $row = ErasureRequest::query()->sole();
    $rule = promiseRetention('erasure_requests')['rule'];

    expect(Schema::getColumnListing('erasure_requests'))->toEqualCanonicalizing([
        'id', 'subject_hash', 'key_id', 'source', 'requested_at', 'db_erased_at', 'blocked_at', 'requests_blocked_at', 'seeker_marks',
        'posthog_status', 'posthog_pending', 'posthog_first_pass_at', 'posthog_done_at', 'created_at', 'updated_at',
    ])
        ->and($row->subject_hash)->toBe(SubjectKey::tryHashTelegramId($telegramId))
        ->and($row->subject_hash)->not->toContain((string) $telegramId)
        ->and(config('erasure.tables'))->toHaveKey('user_action_log')
        ->and($rule['action'])->toBe('null_columns')
        ->and($rule['columns'])->toBe(['seeker_marks'])
        ->and($rule['condition'])->toContain('block marks are kept');

    foreach (['ru' => 'отпечаток вашего Telegram ID', 'uz' => 'Telegram ID kalitli izi', 'en' => 'fingerprint of your Telegram ID'] as $locale => $words) {
        expect(BotText::get('privacy.text', ['llm_text' => '', 'analytics_text' => '', 'privacy_url' => ''], $locale))->toContain($words);
    }
});

it('row 13: names the 30 days of an owner\'s block and the end of the day of the request count, as a fingerprint and not as encryption', function (string $locale, string $limits, string $encrypted): void {
    preg_match($limits, app(PrivacyText::class)->full($locale), $sentence);

    expect($sentence)->not->toBe([])
        ->and($sentence[0])->toContain((string) config('erasure.seeker_block_days', 30))
        ->and($sentence[0])->not->toMatch($encrypted);
})->with([
    'ru' => ['ru', '/Под таким же отпечатком[^.]*заблокировали, — \d+ дней[^.]*до конца этого дня\./u', '/шифр/iu'],
    'uz' => ['uz', '/shunday iz ostida[^.]*bloklaganini \d+ kun[^.]*oʻsha kun oxirigacha[^.]*\./u', '/shifr/iu'],
    'en' => ['en', '/same kind of fingerprint[^.]*blocked you, for \d+ days[^.]*until the end of that day\./u', '/encrypt/iu'],
]);
