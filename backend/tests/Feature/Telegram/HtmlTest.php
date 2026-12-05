<?php

use App\Telegram\Rendering\Html;
use Illuminate\Support\HtmlString;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-51, unit row 1 (SEC-REQ-020): the one place the bot escapes and builds HTML. Created under Feature because
 * `link()` reads its allow-list from the brand configuration.
 */

beforeEach(function (): void {
    config([
        'brand.site_url' => 'https://homi.test',
        'brand.miniapp_url' => 'https://app.homi.test/',
    ]);
});

/** The length of a text as Telegram counts it, after the entities are parsed. */
function telegramUnits(string $html): int
{
    $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return intdiv(strlen((string) mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')), 2);
}

it('escapes the three characters of Telegram HTML text', function (): void {
    expect(Html::escape('a < b & c'))->toBe('a &lt; b &amp; c')
        ->and(Html::escape('x > y'))->toBe('x &gt; y')
        ->and(Html::escape('«кавычки» "quotes"'))->toBe('«кавычки» "quotes"');
});

it('wraps escaped text in bold, italic and an expandable quote, and keeps a raw fragment as it is', function (): void {
    expect((string) Html::bold('1 < 2'))->toBe('<b>1 &lt; 2</b>')
        ->and((string) Html::italic('a & b'))->toBe('<i>a &amp; b</i>')
        ->and((string) Html::expandableQuote("line <1>\nline 2"))->toBe("<blockquote expandable>line &lt;1&gt;\nline 2</blockquote>")
        ->and((string) Html::bold(Html::italic('x')))->toBe('<b><i>x</i></b>')
        ->and(Html::raw('<b>ok</b>'))->toBeInstanceOf(HtmlString::class)
        ->and((string) Html::raw('<b>ok</b>'))->toBe('<b>ok</b>');
});

it('links only https addresses of the allow-list, and shows anything else as plain text', function (string $url, string $expected): void {
    expect((string) Html::link($url, 'x <y>'))->toBe($expected);
})->with([
    'not https' => ['http://evil.example', 'x &lt;y&gt;'],
    'https, foreign host' => ['https://evil.example/', 'x &lt;y&gt;'],
    't.me' => ['https://t.me/homi_support_test', '<a href="https://t.me/homi_support_test">x &lt;y&gt;</a>'],
    'the Mini App' => ['https://app.homi.test/listing/1?a=1&b="2"', '<a href="https://app.homi.test/listing/1?a=1&amp;b=&quot;2&quot;">x &lt;y&gt;</a>'],
    'the site' => ['https://homi.test/privacy', '<a href="https://homi.test/privacy">x &lt;y&gt;</a>'],
    'a look-alike host' => ['https://t.me.evil.example/x', 'x &lt;y&gt;'],
    'a user part' => ['https://t.me@evil.example/x', 'x &lt;y&gt;'],
    'tg scheme' => ['tg://resolve?domain=x', 'x &lt;y&gt;'],
    'javascript' => ['javascript:alert(1)', 'x &lt;y&gt;'],
    'upper-case host' => ['https://T.ME/homi', '<a href="https://T.ME/homi">x &lt;y&gt;</a>'],
]);

it('leaves a text within the limit as it is', function (): void {
    $html = '<b>'.str_repeat('a', 10).'</b> &amp; b';

    expect(Html::truncate($html, 1024))->toBe($html);
});

it('cuts a long bold text at the limit, closes the tag and ends with an ellipsis', function (): void {
    $cut = Html::truncate('<b>'.str_repeat('я', 5000).'</b>', 1024);

    expect(telegramUnits($cut))->toBeLessThanOrEqual(1024)
        ->and(telegramUnits($cut))->toBe(1024)
        ->and($cut)->toStartWith('<b>')
        ->and($cut)->toEndWith('…</b>')
        ->and(FakeBotApi::violationsOf('sendPhoto', ['chat_id' => 1, 'photo' => 'x', 'caption' => $cut, 'parse_mode' => 'HTML']))->toBe([]);
});

it('never cuts inside an entity or a tag, and closes nested tags in order', function (): void {
    $cut = Html::truncate('<b>ab<i>'.str_repeat('&amp;', 20).'</i>cd</b>', 10);

    expect($cut)->toBe('<b>ab<i>&amp;&amp;&amp;&amp;&amp;&amp;&amp;…</i></b>')
        ->and(telegramUnits($cut))->toBe(10);
});

it('never splits a surrogate pair of an emoji at the limit', function (): void {
    $cut = Html::truncate(str_repeat('a', 8).'😀😀😀', 10);

    expect($cut)->toBe('aaaaaaaa…')
        ->and(mb_check_encoding($cut, 'UTF-8'))->toBeTrue()
        ->and(telegramUnits($cut))->toBeLessThanOrEqual(10);
});

it('keeps an attribute whole when it cuts after a link', function (): void {
    $cut = Html::truncate('<a href="https://t.me/x">'.str_repeat('z', 50).'</a>', 5);

    expect($cut)->toBe('<a href="https://t.me/x">zzzz…</a>');
});

it('renders the corpus of SEC-REQ-020 literally, and the result passes the validator of FakeBotApi', function (string $input): void {
    $escaped = Html::escape($input);

    expect(html_entity_decode($escaped, ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($input)
        ->and(strip_tags($escaped))->toBe($escaped)
        ->and(FakeBotApi::violationsOf('sendMessage', ['chat_id' => 1, 'text' => $escaped, 'parse_mode' => 'HTML']))->toBe([]);
})->with([
    'bold tag' => ['<b>'],
    'closing quote tag' => ['</blockquote>'],
    'an entity' => ['&amp;'],
    'a tg link' => ['<a href="tg://resolve?domain=x">'],
    'a script' => ['<script>alert(1)</script>'],
]);

it('writes a quote in an address only as an entity Telegram knows', function (): void {
    $html = Html::link("https://t.me/homi_test_bot?start=a'b\"c", 'x')->toHtml();

    expect($html)->toBe('<a href="https://t.me/homi_test_bot?start=a&#039;b&quot;c">x</a>')
        ->and($html)->not->toContain('&apos;')
        ->and(FakeBotApi::violationsOf('sendMessage', ['chat_id' => 1, 'text' => $html, 'parse_mode' => 'HTML']))->toBe([]);
});
