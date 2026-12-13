<?php

use App\Models\ContactRequest;
use App\Telegram\Rendering\RequestMessageRenderer;

it('renders owner-only content in the recipient language and safely escapes stored text', function (string $locale, string $prefix): void {
    $request = ContactRequest::factory()->create([
        'seeker_first_name' => "<Ada\u{202E}\u{200B}> & +998000000081",
        'move_in' => '<tomorrow>',
        'message' => 'Looking & waiting <b>please</b> +998000000081',
    ]);

    $message = app(RequestMessageRenderer::class)->owner($request, $request->refresh()->ownerListing, $locale, 'USD');

    expect($message['text'])->toContain($prefix, '&lt;Ada&gt; &amp;', '&lt;tomorrow&gt;', '&lt;b&gt;please&lt;/b&gt;')
        ->not->toContain('998000000081', "\u{202E}", "\u{200B}", '<b>please</b>');
})->with([
    'ru' => ['ru', 'Имя в Telegram:'],
    'uz' => ['uz', 'Telegramdagi ism:'],
    'en' => ['en', 'Telegram name:'],
]);
