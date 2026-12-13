<?php

namespace App\Telegram\Profile;

final readonly class ProfileChange
{
    /** @param array<string, mixed> $parameters */
    public function __construct(public string $method, public array $parameters, public ?string $language = null) {}

    public function label(): string
    {
        if ($this->language === null) {
            return $this->method;
        }

        $language = $this->language === '' ? 'default' : $this->language;

        return "{$this->method} ({$language})";
    }
}
