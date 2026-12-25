<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Sanctum::actingAs(User::factory()->create(), ['app:read', 'app:write']);
    // The stub answers of WP-80 come from `NativeOwnerStubs` since WP-84 replaced the controllers' bodies.
    config(['sources.native_stubs' => true]);
});

/** The complete draft without a phone of `owner/list.json`. */
const OWNER_COMPLETE = '01JF0000000000000000000004';

it('sets the contact mode; the phone request answers the listing; the show scenarios of the phone', function (): void {
    $this->putJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/contact-mode', ['mode' => 'phone'])->assertOk()->assertJsonPath('data.contact_mode', 'phone');
    $this->putJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/contact-mode', ['mode' => 'open'])->assertStatus(422)->assertJsonValidationErrors(['mode']);
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/phone-request')->assertOk()->assertJsonPath('data.phone_set', false);
    $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['X-Stub-Scenario' => 'phone_set'])->assertOk()->assertJsonPath('data.phone_set', true)->assertJsonPath('data.phone_display', '+998 00 000-00-81');
    $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['X-Stub-Scenario' => 'phone_not_uz'])->assertJsonPath('data.phone_error', 'not_uz');
    $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['X-Stub-Scenario' => 'phone_not_own'])->assertJsonPath('data.phone_error', 'not_own');
});

it('publish: without a number 409 owner_phone_required; with one active and numbered; the missing parts named', function (): void {
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish')->assertStatus(409)->assertJsonPath('code', 'owner_phone_required');
    $this->postJson('/api/v1/owner/listings/01JF0000000000000000000002/publish')->assertStatus(422)->assertJsonValidationErrors(['place']);
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'publish_missing'])->assertStatus(422)->assertJsonValidationErrors(['place', 'photos']);
    $this->postJson('/api/v1/owner/listings/01JF0000000000000000000003/publish')->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.number', 10000008);
});

it('publish refusals and the realtor hold by scenario', function (): void {
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'owner_limit'])->assertStatus(409)->assertJsonPath('code', 'owner_limit');
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'rejected_denied'])->assertStatus(409)->assertJsonPath('code', 'owner_rejected')->assertJsonPath('reason', 'denied');
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'rejected_limit'])->assertStatus(409)->assertJsonPath('reason', 'limit');
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'listing_locked'])->assertStatus(409)->assertJsonPath('code', 'owner_listing_locked');
    $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'held_check'])->assertOk()
        ->assertJsonPath('data.status', 'paused')->assertJsonPath('data.held', true)->assertJsonPath('data.hold_reason', 'on_hold')
        ->assertJsonPath('data.published_at', null)->assertJsonPath('data.number', 10000013);
    $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['X-Stub-Scenario' => 'rejected_denied'])->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reject_reason', 'denied');
});

it('a publish that goes to the review before the first publication, with and without a code (WP-94)', function (string $scenario, ?string $code): void {
    $headers = ['X-Stub-Scenario' => $scenario];
    $state = ['status' => 'paused', 'held' => true, 'hold_reason' => null, 'review' => true, 'review_code' => $code, 'refused' => false, 'published_at' => null, 'number' => 10000013];

    $published = $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], $headers)->assertOk()->json('data');
    $shown = $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, $headers)->assertOk()->json('data');
    $listed = collect($this->getJson('/api/v1/owner/listings', $headers)->assertOk()->json('data.items'))->keyBy('id');

    expect($published)->toMatchArray($state)
        ->and($shown)->toMatchArray($state)
        ->and($listed[OWNER_COMPLETE])->toMatchArray($state)
        ->and($listed->where('review', true)->keys()->all())->toBe([OWNER_COMPLETE]);
    $this->patchJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['rooms' => 2], $headers)->assertStatus(409)->assertJsonPath('code', 'owner_listing_locked');
})->with(['with a code' => ['review', '4821'], 'without a code' => ['review_no_code', null]]);

it('a listing that check refused, after the publish, on its own and in the list (WP-95)', function (): void {
    $headers = ['X-Stub-Scenario' => 'refused'];
    $state = ['status' => 'paused', 'held' => true, 'hold_reason' => null, 'review' => false, 'review_code' => null, 'refused' => true, 'published_at' => null, 'number' => 10000013];

    $published = $this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], $headers)->assertOk()->json('data');
    $shown = $this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE, $headers)->assertOk()->json('data');
    $listed = collect($this->getJson('/api/v1/owner/listings', $headers)->assertOk()->json('data.items'))->keyBy('id');

    expect($published)->toMatchArray($state)
        ->and($shown)->toMatchArray($state)
        ->and($listed[OWNER_COMPLETE])->toMatchArray($state)
        ->and($listed->where('refused', true)->keys()->all())->toBe([OWNER_COMPLETE]);
    $this->patchJson('/api/v1/owner/listings/'.OWNER_COMPLETE, ['rooms' => 2], $headers)->assertStatus(409)->assertJsonPath('code', 'owner_listing_locked');
});

it('answers no review and no refusal without the scenario, the realtor hold included', function (): void {
    $none = ['review' => false, 'review_code' => null, 'refused' => false];

    expect($this->getJson('/api/v1/owner/listings/'.OWNER_COMPLETE)->json('data'))->toMatchArray($none)
        ->and($this->postJson('/api/v1/owner/listings/'.OWNER_COMPLETE.'/publish', [], ['X-Stub-Scenario' => 'held_check'])->json('data'))->toMatchArray(['held' => true, ...$none]);
});
