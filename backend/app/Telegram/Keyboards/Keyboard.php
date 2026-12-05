<?php

namespace App\Telegram\Keyboards;

/** The `reply_markup` of a reply (WP-51): an inline keyboard, or the reply keyboard of `/owner`. */
interface Keyboard
{
    /** @return array<string, mixed> */
    public function toArray(): array;
}
