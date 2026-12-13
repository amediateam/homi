<?php

namespace App\Telegram\Profile;

use InvalidArgumentException;

/**
 * @phpstan-type Commands list<array{command: string, description: string}>
 * @phpstan-type Language array{name: string, description: string, short_description: string, commands: Commands}
 * @phpstan-type Menu array{type: 'default'|'commands'}|array{type: 'web_app', text: string, web_app: array{url: string}}
 */
final readonly class BotProfile
{
    /**
     * @param  array<string, Language>  $languages  keyed by Telegram's language code, including '' for the default
     * @param  Menu  $menuButton
     * @param  array{supports_inline_queries: bool, can_join_groups: bool}  $settings
     */
    public function __construct(
        public array $languages,
        public array $menuButton,
        public array $settings,
    ) {}

    public function validate(): void
    {
        foreach ($this->languages as $code => $language) {
            $label = $code === '' ? 'default' : $code;

            foreach (['name' => 64, 'description' => 512, 'short_description' => 120] as $field => $max) {
                if (mb_strlen($language[$field]) > $max) {
                    throw new InvalidArgumentException("Profile {$field} ({$label}) exceeds {$max} characters.");
                }
            }

            if (count($language['commands']) > 100) {
                throw new InvalidArgumentException("Profile commands ({$label}) exceed 100 entries.");
            }

            foreach ($language['commands'] as $command) {
                $length = mb_strlen($command['description']);

                if (preg_match('/^[a-z0-9_]{1,32}$/D', $command['command']) !== 1 || $length < 1 || $length > 256) {
                    throw new InvalidArgumentException("Profile commands ({$label}) contain an invalid name or description.");
                }
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['languages' => $this->languages, 'menu_button' => $this->menuButton, ...$this->settings];
    }
}
