<?php

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\StubReferenceSource;
use App\Services\Telegram\WelcomeCounters;
use App\Services\Telegram\WelcomeCounts;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\WelcomeRenderer;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\HtmlString;

/*
 * WP-52, unit row 4 (TXT-BOT-006, TXT-BOT-007, BTN-001 … BTN-003): the welcome is `welcome.intro` with the city names,
 * the counters line (the active count bold, numbers in the locale's format), the bold heading and the body, in the
 * order of the legacy text, and `welcome.demo_notice` as the last paragraph while the user sees stub data. Without
 * counters their line is left out. Its keyboard: the Mini App (primary), the radar button, and the two other
 * languages in the fixed order — the last row only once the action `lg` has a handler (the second part of WP-52).
 */

final class WelcomeRendererLanguageProbe implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return true;
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        return [];
    }
}

beforeEach(function (): void {
    $this->freezeTime();
    Bus::fake();
    $this->user = User::factory()->create();
});

function welcomeCounts(SourceDriver $driver = SourceDriver::Legacy): void
{
    app(WelcomeCounters::class)->put(new WelcomeCounts(18657, 1050, $driver, now()->toImmutable()));
}

function welcomeOnLegacy(): void
{
    $features = config('sources.features');

    foreach (['feed', 'count', 'flow', 'map', 'card'] as $method) {
        $features['source.listings.'.$method]['default'] = ['*' => 'legacy'];
    }

    config(['sources.features' => $features]);
}

it('writes the welcome in the order of the legacy text, the active count and the heading bold', function (string $locale, string $active, string $new): void {
    welcomeOnLegacy();
    welcomeCounts();
    $cities = implode(', ', array_map(fn ($city): string => $city->name, app(StubReferenceSource::class)->reference(SourceContext::system($locale))->cities));

    $text = app(WelcomeRenderer::class)->message($this->user, $locale)->text;

    expect($text instanceof HtmlString ? $text->toHtml() : $text)->toBe(
        BotText::get('welcome.intro', ['cities' => $cities], $locale)."\n"
        .BotText::get('welcome.counters', ['active' => Html::bold($active), 'new' => $new], $locale)."\n\n"
        .'<b>'.BotText::get('welcome.heading', [], $locale).'</b>'."\n"
        .BotText::get('welcome.body', [], $locale)
    );
})->with([
    'ru' => ['ru', '18 657', '1 050'],
    'uz' => ['uz', '18 657', '1 050'],
    'en' => ['en', '18,657', '1,050'],
]);

it('leaves the counters line out while there is no value', function (): void {
    welcomeOnLegacy();
    $text = app(WelcomeRenderer::class)->message($this->user, 'ru')->text->toHtml();

    expect($text)->toStartWith(BotText::get('welcome.intro', ['cities' => 'Ташкент, Ташкентская область, Андижан'], 'ru')."\n\n<b>")
        ->and($text)->not->toContain('18');
});

it('ends with the demo notice while a listing method of the user is on the stub, or the counters came from it', function (bool $legacy, SourceDriver $counted, bool $notice): void {
    if ($legacy) {
        welcomeOnLegacy();
    }

    welcomeCounts($counted);

    expect(str_ends_with(app(WelcomeRenderer::class)->message($this->user, 'ru')->text->toHtml(), "\n\n".BotText::get('welcome.demo_notice', [], 'ru')))->toBe($notice);
})->with([
    'stub listings' => [false, SourceDriver::Legacy, true],
    'stub counters' => [true, SourceDriver::Stub, true],
    'neither' => [true, SourceDriver::Legacy, false],
]);

it('names the places in English whatever the reference answers', function (): void {
    welcomeOnLegacy();
    $stub = app(StubReferenceSource::class);
    app()->instance(StubReferenceSource::class, new class($stub) implements ReferenceSource
    {
        public function __construct(private readonly StubReferenceSource $stub) {}

        public function reference(SourceContext $context): ReferenceData
        {
            return $this->stub->reference(SourceContext::system('uz'));
        }

        public function cities(SourceContext $context): array
        {
            return $this->stub->cities($context);
        }
    });

    $text = app(WelcomeRenderer::class)->message($this->user, 'en')->text->toHtml();

    expect($text)->toContain('Tashkent, Tashkent Region, Andijan')
        ->and($text)->not->toContain('Toshkent')
        ->and($text)->not->toContain('Andijon')
        ->and($text)->not->toContain('Qoʻqon')
        ->and($text)->not->toContain('Fargʻona');
});

it('uses the catalogue names alone while the reference is unavailable', function (): void {
    welcomeOnLegacy();
    app()->instance(StubReferenceSource::class, new class implements ReferenceSource
    {
        public function reference(SourceContext $context): ReferenceData
        {
            throw new SourceUnavailable('down');
        }

        public function cities(SourceContext $context): array
        {
            throw new SourceUnavailable('down');
        }
    });

    expect(app(WelcomeRenderer::class)->message($this->user, 'en')->text->toHtml())
        ->toContain('Tashkent, Tashkent Region, Andijan, Namangan, Kokand, Fergana');
});

it('has the Mini App button (primary), the radar button and, once lg is handled, the two other languages', function (string $locale, array $languages): void {
    app()->instance(HandlerRegistry::class, TelegramServiceProvider::handlers(new HandlerRegistry)->callback('lg', WelcomeRendererLanguageProbe::class));

    $rows = app(WelcomeRenderer::class)->message($this->user, $locale)->keyboard?->toArray()['inline_keyboard'];

    expect($rows)->toBe([
        [['text' => BotText::plain('buttons.open_app', [], $locale), 'web_app' => ['url' => 'https://app.homi.test/'], 'style' => 'primary']],
        [['text' => BotText::plain('buttons.radar_on', [], $locale), 'callback_data' => 'k1:nw']],
        array_map(fn (string $code): array => ['text' => BotText::plain('buttons.lang_'.$code, [], $locale), 'callback_data' => 'k1:lg:'.$code], $languages),
    ]);
})->with([
    'ru' => ['ru', ['uz', 'en']],
    'uz' => ['uz', ['ru', 'en']],
    'en' => ['en', ['ru', 'uz']],
]);

it('leaves the language row out while lg has no handler, and the Mini App row while its address is unset', function (): void {
    config(['brand.miniapp_url' => null]);

    expect(app(WelcomeRenderer::class)->message($this->user, 'ru')->keyboard?->toArray()['inline_keyboard'])->toBe([
        [['text' => BotText::plain('buttons.radar_on', [], 'ru'), 'callback_data' => 'k1:nw']],
    ]);
});

it('still writes the welcome while no listing or reference driver can be used', function (): void {
    config(['sources.allow_stub' => false]);
    welcomeCounts();

    $text = app(WelcomeRenderer::class)->message($this->user, 'en')->text->toHtml();

    expect($text)->toContain('Tashkent, Tashkent Region, Andijan, Namangan, Kokand, Fergana')
        ->and($text)->not->toContain(BotText::get('welcome.demo_notice', [], 'en'));
});
