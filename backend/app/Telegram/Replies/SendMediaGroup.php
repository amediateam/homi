<?php

namespace App\Telegram\Replies;

use Illuminate\Support\HtmlString;

/** An album of 2 to 10 photos by their URLs or file ids (`sendMediaGroup`); the caption goes on the first one. */
final readonly class SendMediaGroup implements Reply
{
    /** @param  list<string>  $photos */
    public function __construct(public array $photos, public string|HtmlString|null $caption = null) {}
}
