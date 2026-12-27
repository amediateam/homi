<?php

use App\Services\Intake\IntakeItemRules;
use Tests\Support\IntakeApi;

it('reports the field of an invalid intake item', function (string $path, #[SensitiveParameter] mixed $value, ?string $error = null): void {
    $item = IntakeApi::intakeItem();
    data_set($item, $path, $value);

    expect(IntakeItemRules::errors($item))->toHaveKey($error ?? $path);
})->with([
    'event' => ['event', 'edited'],
    'external id' => ['external_id', 'listing/42'],
    'source version' => ['source_version', 0],
    'event time' => ['occurred_at', 'tomorrow-ish'],
    'lifecycle' => ['lifecycle_status', 'hidden'],
    'moderation' => ['moderation_status', 'unknown'],
    'post' => ['post', null],
    'channel' => ['post.channel', null],
    'channel id' => ['post.channel.tg_id', 'fake_channel'],
    'channel username' => ['post.channel.username', '@fake_channel'],
    'channel title' => ['post.channel.title', str_repeat('a', 256)],
    'message id' => ['post.message_id', 0],
    'segment index' => ['post.segment_index', 1001],
    'post URL with another host' => ['post.url', 'https://example.test/fake_channel/42'],
    'post URL with HTTP' => ['post.url', 'http://t.me/fake_channel/42'],
    'post URL with another message ID' => ['post.url', 'https://t.me/fake_channel/42/43'],
    'post URL with a query' => ['post.url', 'https://t.me/fake_channel/42?single'],
    'post URL with a fragment' => ['post.url', 'https://t.me/c/1234567890/42#post'],
    'post URL with an extra segment' => ['post.url', 'https://t.me/c/1234567890/7/8/42'],
    'post time' => ['post.posted_at', null],
    'edit time' => ['post.edited_at', 'unknown'],
    'text size' => ['text', str_repeat('a', 12_001)],
    'language' => ['language', str_repeat('a', 17)],
    'deal' => ['deal_type', 'swap'],
    'missing rent term' => ['rent_term', null],
    'rent term' => ['rent_term', 'weekly'],
    'property' => ['property_type', 'garage'],
    'rooms' => ['rooms', 101],
    'total area' => ['area_total_m2', 0],
    'living area' => ['area_living_m2', 1_000_001],
    'land area' => ['area_land_sotka', 0.001],
    'floor' => ['floor', -6],
    'total floors' => ['floors_total', 0],
    'condition' => ['condition', str_repeat('a', 65)],
    'building type' => ['building_type', str_repeat('a', 65)],
    'furniture' => ['has_furniture', 'maybe'],
    'appliances' => ['has_appliances', 'maybe'],
    'pets' => ['pets', 'maybe'],
    'amount' => ['price.amount_minor', null],
    'currency' => ['price.currency', 'GBP'],
    'missing currency' => ['price.currency', null],
    'price type' => ['price.type', null],
    'negotiable' => ['price.negotiable', 'maybe'],
    'city' => ['location.city', str_repeat('a', 65)],
    'district' => ['location.district', str_repeat('a', 65)],
    'landmark' => ['location.landmark', str_repeat('a', 256)],
    'latitude without longitude' => ['location.lat', 41.3, 'location.lng'],
    'longitude without latitude' => ['location.lng', 69.2, 'location.lat'],
    'contact limit' => ['contacts', array_fill(0, 11, ['role' => 'owner'])],
    'contact list' => ['contacts', ['first' => ['role' => 'owner']]],
    'phone format' => ['contacts.0.phone', '+998 00 123 45 67'],
    'contact role' => ['contacts.0.role', 'seller'],
    'contact username' => ['contacts.0.telegram_username', '@fake_contact'],
    'primary contact' => ['contacts.0.is_primary', 'maybe'],
    'media limit' => ['media', array_fill(0, 31, ['type' => 'photo', 'url' => 'https://media.example.test/1.jpg'])],
    'media list' => ['media', ['first' => ['type' => 'photo', 'url' => 'https://media.example.test/1.jpg']]],
    'media type' => ['media.0.type', 'audio'],
    'media URL' => ['media.0.url', 'http://media.example.test/1.jpg'],
    'media hash' => ['media.0.sha256', str_repeat('A', 64)],
    'media order' => ['media.0.order', -1],
    'duplicate group' => ['duplicate.group', str_repeat('a', 65)],
    'duplicate master' => ['duplicate.master_external_id', 'listing/42'],
]);

it('accepts a Telegram post URL ending with the message ID', function (string $url): void {
    $item = IntakeApi::intakeItem();
    data_set($item, 'post.url', $url);

    expect(IntakeItemRules::errors($item))->toBeEmpty();
})->with([
    'public channel' => 'https://t.me/fake_channel/42',
    'private channel' => 'https://t.me/c/1234567890/42',
    'public topic' => 'https://t.me/fake_channel/7/42',
    'private topic' => 'https://t.me/c/1234567890/7/42',
]);
