<?php

use App\Enums\Telegram\StartPayloadKind;
use App\Telegram\DeepLinks\StartPayloadParser;

/*
 * WP-52, unit row 1 (`04` §6.1, BOT-027 … BOT-034): the strict parser of a `/start` payload. Order: longer than 64
 * bytes or a character outside `[A-Za-z0-9_-]` → `Unknown`, not storable; one trailing `--v[a-z0-9]{10}` → the visit;
 * one trailing `--l<positive number>` → the listing; the rest lower-cased and matched by prefix. `Unknown` keeps the raw
 * value only. Pure: no application.
 */

it('parses a payload', function (string $raw, StartPayloadKind $kind, array $expected): void {
    $payload = StartPayloadParser::parse($raw);

    expect($payload->kind)->toBe($kind)
        ->and($payload->raw)->toBe($raw)
        ->and($payload->storable)->toBeTrue()
        ->and([
            'source' => $payload->source, 'tag' => $payload->tag, 'seo_lang' => $payload->seoLang, 'seo_slice' => $payload->seoSlice,
            'visit' => $payload->visitId, 'listing' => $payload->listingNumber,
        ])->toBe(array_replace(['source' => null, 'tag' => null, 'seo_lang' => null, 'seo_slice' => null, 'visit' => null, 'listing' => null], $expected));
})->with([
    's_web' => ['s_web', StartPayloadKind::Web, ['source' => 'web']],
    'tag' => ['s_web_insta_1', StartPayloadKind::Web, ['source' => 'web', 'tag' => 'insta_1']],
    'tag lower-cased, visit' => ['s_web_Insta--vabc123def4', StartPayloadKind::Web, ['source' => 'web', 'tag' => 'insta', 'visit' => 'abc123def4']],
    'tag with a dash (landing intake)' => ['s_web_chatgpt-com', StartPayloadKind::Web, ['source' => 'web', 'tag' => 'chatgpt-com']],
    'qr is a tag (DEV-040)' => ['s_web_qr', StartPayloadKind::Web, ['source' => 'web', 'tag' => 'qr']],
    'seo' => ['s_seo', StartPayloadKind::Seo, ['source' => 'seo', 'seo_lang' => 'ru']],
    'seo with a language' => ['s_seo_en', StartPayloadKind::Seo, ['source' => 'seo', 'seo_lang' => 'en']],
    'seo slice' => ['s_seo_tashkent_yunusobod_2k', StartPayloadKind::Seo, ['source' => 'seo', 'seo_lang' => 'ru', 'seo_slice' => 'tashkent_yunusobod_2k']],
    'seo language, slice, visit' => ['s_seo_uz_kv_yunusobod-minor--v0123456789', StartPayloadKind::Seo, ['source' => 'seo', 'seo_lang' => 'uz', 'seo_slice' => 'kv_yunusobod-minor', 'visit' => '0123456789']],
    'friend' => ['s_friend', StartPayloadKind::Friend, ['source' => 'friend']],
    'web with a listing' => ['s_web--l51358', StartPayloadKind::Web, ['source' => 'web', 'listing' => 51358]],
    'another source with a listing' => ['s_fb12--l51358', StartPayloadKind::Source, ['source' => 'fb12', 'listing' => 51358]],
    'another source' => ['s_share', StartPayloadKind::Source, ['source' => 'share']],
    'listing and visit' => ['s_web--l51358--vabcdefghij', StartPayloadKind::Web, ['source' => 'web', 'listing' => 51358, 'visit' => 'abcdefghij']],
    'only the trailing visit counts' => ['s_web_promo--v0123456789--vabcdefghij', StartPayloadKind::Web, ['source' => 'web', 'tag' => 'promo--v0123456789', 'visit' => 'abcdefghij']],
    'app listing' => ['l_51358', StartPayloadKind::AppListing, ['listing' => 51358]],
    'app listing zero' => ['l_0', StartPayloadKind::Unknown, []],
    'app listing not a number' => ['l_abc', StartPayloadKind::Unknown, []],
    'listing zero is not stripped' => ['s_web--l0', StartPayloadKind::Unknown, []],
    'an invite is unknown' => ['inv_abc123', StartPayloadKind::Unknown, []],
    'owner_new is unknown until WP-88' => ['owner_new', StartPayloadKind::Unknown, []],
    'go_ is unknown until WP-63' => ['go_meta1--cabcdefghij012345', StartPayloadKind::Unknown, []],
    'a tag of 41 characters' => ['s_web_'.str_repeat('a', 41), StartPayloadKind::Unknown, []],
    'unknown keeps no visit' => ['hello--vabcdefghij', StartPayloadKind::Unknown, []],
]);

it('refuses a payload that is too long or has another character, and stores nothing of it', function (string $raw): void {
    $payload = StartPayloadParser::parse($raw);

    expect($payload->kind)->toBe(StartPayloadKind::Unknown)
        ->and($payload->storable)->toBeFalse()
        ->and($payload->listingNumber)->toBeNull()
        ->and($payload->visitId)->toBeNull();
})->with([
    '65 bytes' => [str_repeat('a', 65)],
    '70 characters' => ['s_web_'.str_repeat('x', 64)],
    'a tag with !' => ['s_web_insta!'],
    'a space' => ['s_web insta'],
    'Cyrillic' => ['s_web_тег'],
    'a dot' => ['s_web.x'],
    'a plus' => ['+998901234567'],
]);

it('takes a payload of exactly 64 bytes', function (): void {
    expect(StartPayloadParser::parse('s_'.str_repeat('a', 40).'--l'.str_repeat('1', 19))->storable)->toBeTrue();
});
