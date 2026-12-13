<?php

use App\Services\Privacy\Erasers\BotNoticeEraser;
use App\Services\Privacy\ErasureService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaRegistry;

/*
 * WP-47, "Guards against forgetting": every table with a user link — a column `user_id`, `tokenable_id`, `owner_id`,
 * `telegram_user_id`, `telegram_id`, `chat_id`, `analytics_distinct_id` or `distinct_id`, or a foreign key to `users` —
 * is in the erasure registry or in its allow-list with a reason. Read from the schema
 * itself; a monthly partition of the action log counts as its parent.
 */

it('finds every table with a user link of the current schema registered or allowed', function (): void {
    expect(SchemaRegistry::unregisteredErasure())->toBe([])
        ->and(array_keys(SchemaRegistry::userLinked()))->toContain('user_action_log', 'personal_access_tokens', 'media_file_references', 'sessions', 'media_files', 'radar_outbox');
});

it('runs the three custom request redaction erasers in order before the user delete', function (): void {
    $order = ['bot_notices', 'contact_requests', 'owner_listings', 'users'];
    $registry = config('erasure.tables');
    $entries = array_intersect_key($registry, array_flip($order));

    expect(array_keys($entries))->toBe($order)
        ->and($entries['bot_notices']['callback'])->toBe(BotNoticeEraser::class)
        ->and(array_column($entries, 'strategy'))->toBe(['custom', 'custom', 'custom', 'last']);
});

it('fails on a new table with a user_id that is not registered', function (string $column): void {
    Schema::create('erasure_probe', function (Blueprint $table) use ($column): void {
        $table->id();
        $table->unsignedBigInteger($column);
    });

    expect(SchemaRegistry::unregisteredErasure())->toBe(['erasure_probe']);
})->with(['user_id', 'tokenable_id', 'owner_id']);

it('fails on a new table with a foreign key to users under another name', function (): void {
    Schema::create('erasure_probe', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('reviewer')->constrained('users');
    });

    expect(SchemaRegistry::unregisteredErasure())->toBe(['erasure_probe']);
});

it('passes once the new table is registered', function (): void {
    Schema::create('erasure_probe', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id');
    });
    Config::set('erasure.tables', ['erasure_probe' => ['strategy' => 'delete', 'column' => 'user_id'], ...Config::array('erasure.tables')]);

    expect(SchemaRegistry::unregisteredErasure())->toBe([]);
});

it('counts a monthly partition of the action log as its parent', function (): void {
    expect(SchemaRegistry::parentOf('user_action_log_y2026m11'))->toBe('user_action_log')
        ->and(SchemaRegistry::parentOf('radar_outbox_y2026m11'))->toBe('radar_outbox_y2026m11');
});

it('relies on ON DELETE SET NULL for media_files.uploaded_by, its allowed link', function (): void {
    $key = collect(Schema::getForeignKeys('media_files'))->firstWhere('columns', ['uploaded_by']);

    expect($key['foreign_table'] ?? null)->toBe('users')
        ->and(strtolower((string) ($key['on_delete'] ?? '')))->toBe('set null');
});

it('names a known strategy for every entry and ends with the users row', function (): void {
    $tables = Config::array('erasure.tables');

    expect(array_key_last($tables))->toBe('users')
        ->and(array_values(array_diff(array_unique(array_column($tables, 'strategy')), ['delete', 'recount', 'tokens', 'references', 'custom', 'last'])))->toBe([])
        ->and(array_keys($tables)[0])->toBe('radar_outbox')
        ->and(ErasureService::SOURCES)->toBe(['bot', 'operator', 'api', 'replay']);

    foreach ($tables as $table => $entry) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} is registered but does not exist.");
    }
});

it('fails on a new table with a Telegram, chat or analytics id that is not registered', function (string $column): void {
    Schema::create('erasure_probe', function (Blueprint $table) use ($column): void {
        $table->id();
        $table->string($column)->nullable();
    });

    expect(SchemaRegistry::unregisteredErasure())->toBe(['erasure_probe']);
})->with(['telegram_user_id', 'telegram_id', 'chat_id', 'analytics_distinct_id', 'distinct_id']);
