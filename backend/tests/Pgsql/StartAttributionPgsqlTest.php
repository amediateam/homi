<?php

use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\UserAttribution;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\SourceRef;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\FixtureStore;
use App\Services\Sources\Stub\StubListingSource;
use Illuminate\Support\Facades\Bus;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 2 (security review F3): on PostgreSQL `user_attributions.source_channel` holds 64 characters, so a
 * source that answers a longer channel must not reach the column. `/start` with a listing payload still sends the
 * welcome and the hand-off, and the row is stored with an empty channel and post.
 */
it('still answers /start and stores the row without the channel when the source answers a 65-character channel', function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    Bus::fake([RefreshWelcomeCounters::class]);
    $api = FakeBotApi::install();
    $fake = FakeListingSource::bind();
    $stub = new StubListingSource(app(FixtureStore::class));
    $fake->preview = fn (int $number): ListingSummary => new ListingSummary(...array_replace(
        get_object_vars($stub->preview(100001, SourceContext::system())),
        ['sourceRef' => new SourceRef(str_repeat('c', 65), 4001)],
    ));
    $factory = new UpdateFactory;

    $factory->post($factory->command('/start s_web--l100001'))->assertOk();

    $row = UserAttribution::query()->sole();
    expect(array_count_values($api->methods())['sendMessage'] ?? 0)->toBe(2)
        ->and([$row->raw_payload, $row->listing_number, $row->source_channel, $row->source_post_id])->toBe(['s_web--l100001', 100001, null, null]);
});
