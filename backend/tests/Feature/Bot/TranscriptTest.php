<?php

use Tests\Support\Bot\Transcript;

it('has the transcripts of WP-51 … WP-57 and WP-88 in the format of the specification', function (): void {
    $names = array_map(fn (string $path): string => basename($path, '.json'), Transcript::paths());

    expect($names)->toEqualCanonicalizing([
        'stale-callback', 'first-contact-locale', 'rate-limit', 'blocked-user', 'radar-soon',
        'start', 'start-payloads', 'handoff', 'interim', 'reachability', 'language', 'app', 'help', 'ping',
        'out-of-scope', 'fav', 'card', 'card-phone', 'card-map-photos', 'card-favourite-rented', 'card-realtor',
        'card-hide-similar', 'native-card', 'wizard-area', 'wizard-rent-long', 'wizard-rent-daily', 'wizard-sale',
        'wizard-amount', 'wizard-review', 'wizard-save', 'starter-tip',
        'subs', 'radar-card', 'found-poll', 'radar-edit',
        'settings', 'owner-verify', 'owner-remove', 'privacy', 'privacy-delete',
        'push', 'digest', 'digest-morning', 'card-withdrawn',
        'owner-phone-set', 'owner-phone-not-own', 'owner-phone-not-uz', 'owner-phone-rejected',
        'owner-phone-old-client', 'owner-phone-closed', 'owner-new',
        'request-new', 'request-give', 'request-decline-reason', 'request-undo', 'request-late', 'request-closed',
        'request-given-seeker', 'soft-refusal', 'flat-let', 'request-expired',
        'moderation-hold', 'moderation-held-review', 'moderation-edited',
    ]);

    foreach (Transcript::cases() as [$path]) {
        $transcript = Transcript::read($path);
        expect($transcript)->toHaveKeys(['name', 'covers', 'oracle', 'user', 'locale', 'steps'])
            ->and($transcript['covers'])->toHaveKeys(['handlers', 'buttons', 'texts'])
            ->and($transcript['oracle'])->toBeIn(['audit', 'spec']);
    }
});

it('runs the transcript', function (string $path, string $locale): void {
    $this->freezeTime();
    $transcript = Transcript::read($path);
    $conversation = Transcript::start($transcript, $locale);
    Transcript::replay($conversation, $transcript);
})->with(Transcript::cases());
