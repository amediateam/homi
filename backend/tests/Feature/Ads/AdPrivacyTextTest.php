<?php

use App\Jobs\Ads\SendMetaConversion;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\AdClick;
use App\Models\UserAttribution;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\PrivacyText;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-63, the bot half of "Tests" row 7 (DEC-122, DEC-123): `/privacy` describes the ads in the user's language while
 * they are on, and after that for as long as HOMI holds a click; what it promises of a click's link and deletion (WP-70).
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-24 10:00:00');
    AdFixtures::on();
    config([
        'meta_ads.enabled' => false,
        'brand.site_url' => 'https://homi.test',
        'brand.privacy_url' => 'https://homi.test/privacy',
        'analytics.posthog.host' => 'https://eu.i.posthog.com',
    ]);
    $this->api = FakeBotApi::install();
});

/** What a user of the language reads after `/privacy`, its messages joined as the text was cut. */
function adPrivacyAnswer(string $locale): string
{
    $api = test()->api;
    $from = count($api->calls());
    $factory = (new UpdateFactory(500_000_001 + $from))->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/privacy'))->assertOk();
    $texts = array_values(array_map(fn (array $call): string => $call[1]['text'], array_filter(array_slice($api->calls(), $from), fn (array $call): bool => $call[0] === 'sendMessage')));

    foreach ($texts as $text) {
        expect(Html::length($text))->toBeLessThanOrEqual(Html::TEXT_LIMIT);
    }

    return implode("\n\n", $texts);
}

dataset('ad languages', [
    'ru' => ['ru', 'Реклама в Instagram и Facebook: ', 'на 7 дней', 'в течение 1 дня после перехода, запись связывается с вашим аккаунтом'],
    'uz' => ['uz', 'Instagram va Facebookdagi reklama: ', '7 kunga', '1 kun ichida shu havola orqali botni ishga tushirsangiz, bu yozuv akkauntingizga bogʻlanadi'],
    'en' => ['en', 'Ads on Instagram and Facebook: ', 'for 7 days', 'within 1 day of the hop, this record is linked to your account'],
]);

it('adds one paragraph on the ads after the analytics sentence while they are on, and changes nothing else', function (string $locale, string $opening, string $days, string $link): void {
    $off = adPrivacyAnswer($locale);
    config(['meta_ads.enabled' => true]);
    $on = adPrivacyAnswer($locale);

    $analytics = BotText::get('privacy.analytics_eu', [], $locale);
    $paragraphs = array_values(array_filter(explode("\n\n", $on), fn (string $text): bool => str_starts_with($text, $opening)));

    expect($off)->not->toContain($opening)->not->toContain('fbclid')->not->toContain('Meta')
        ->and($paragraphs)->toHaveCount(1)
        ->and($on)->toBe(str_replace($analytics, $analytics."\n\n".$paragraphs[0], $off))
        ->and($paragraphs[0])->toContain($days, $link, '21', 'fbclid', 'homi.test/go/', 'Conversions API', 'Telegram ID', '/privacy', 'HOMI')
        ->and($paragraphs[0])->not->toMatch('/:[a-z_]{3,}/')
        ->and(mb_strtolower($paragraphs[0]))->not->toContain('kvadro');
    $this->api->assertNoViolations();
})->with('ad languages');

it('keeps the paragraph after the switch is off until the last click is purged', function (string $locale, string $opening): void {
    $click = AdClick::factory()->create();

    expect(adPrivacyAnswer($locale))->toContain($opening);

    $this->travelTo($click->clicked_at->addDays(7));
    $this->artisan('model:prune', ['--model' => [AdClick::class]])->assertSuccessful();

    expect(AdClick::query()->count())->toBe(0)
        ->and(adPrivacyAnswer($locale))->not->toContain($opening);
})->with('ad languages');

it('says nothing of the ads while the switch is on and a key is missing', function (string $key): void {
    config(['meta_ads.enabled' => true, $key => null]);

    expect(app(PrivacyText::class)->full('ru'))->not->toContain('Instagram');
})->with(['meta_ads.pixel_id', 'meta_ads.access_token']);

it('promises the deletion at once only for a record linked to the account, and the seven days for the others', function (string $locale, string $linked, string $unlinked): void {
    config(['meta_ads.enabled' => true]);

    expect(adPrivacyAnswer($locale))->toMatch($linked)->toMatch($unlinked);
})->with([
    'ru' => ['ru', '/связана с вашим аккаунтом, её можно удалить сразу: [^.]*\/privacy/u', '/Несвязанная запись ждёт этих 7 дней/u'],
    'uz' => ['uz', '/Akkauntingizga bogʻlangan boʻlsa, darhol oʻchirish mumkin: [^.]*\/privacy/u', '/Bogʻlanmagan yozuv shu 7 kunni kutadi/u'],
    'en' => ['en', '/linked to your account, you can delete it at once: [^.]*\/privacy/u', '/not linked waits for those 7 days/u'],
]);

it('keeps the promise of the one day: a later start links no click and leaves only the campaign code', function (): void {
    config(['meta_ads.enabled' => true]);
    Bus::fake([RefreshWelcomeCounters::class]);
    Queue::fake([SendMetaConversion::class]);
    $click = AdClick::factory()->create(['clicked_at' => now()->subDay()->subMinute()]);
    $factory = new UpdateFactory;

    $factory->post($factory->command('/start', 'go_test_campaign--c'.$click->token))->assertOk();

    expect($click->fresh()?->user_id)->toBeNull()
        ->and(UserAttribution::query()->sole()->raw_payload)->toBe('go_test_campaign');
    Queue::assertNotPushed(SendMetaConversion::class);
});
