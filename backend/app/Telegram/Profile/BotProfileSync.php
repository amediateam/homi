<?php

namespace App\Telegram\Profile;

use App\Enums\Telegram\TelegramBotKey;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Client\TelegramBot;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Rendering\BotText;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use LogicException;

/**
 * @phpstan-import-type Commands from BotProfile
 * @phpstan-import-type Menu from BotProfile
 */
final readonly class BotProfileSync
{
    private const array TEXT_SETTERS = [
        'name' => 'setMyName',
        'description' => 'setMyDescription',
        'short_description' => 'setMyShortDescription',
    ];

    public function __construct(private TelegramBot $bot, private BotCommandList $commands) {}

    public function desired(): BotProfile
    {
        if ($this->bot->client()->bot === TelegramBotKey::Support) {
            return $this->supportProfile();
        }

        $url = MiniAppUrl::home();

        if ($url === null) {
            throw new InvalidArgumentException('A valid HTTPS Mini App address is required.');
        }

        $description = self::text('description', Config::string('telegram_profile.description_locale'));
        $languages = [];

        foreach ($this->locales() as $code => $locale) {
            $languages[$code] = [
                'name' => self::text('name', $locale),
                'description' => $description,
                'short_description' => self::text('short_description', $locale),
                'commands' => $this->commands->for($locale),
            ];
        }

        return new BotProfile(
            $languages,
            [
                'type' => 'web_app',
                'text' => self::text('menu_button', Config::string('telegram_profile.menu_button_locale')),
                'web_app' => ['url' => $url],
            ],
            [
                'supports_inline_queries' => Config::boolean('telegram_profile.supports_inline_queries'),
                'can_join_groups' => Config::boolean('telegram_profile.can_join_groups'),
            ],
        );
    }

    /** @param array<array-key, mixed>|null $me */
    public function current(?array $me = null): BotProfile
    {
        $me ??= $this->bot->getMe();
        $inline = $me['supports_inline_queries'] ?? null;
        $groups = $me['can_join_groups'] ?? null;

        if (! is_bool($inline) || ! is_bool($groups)) {
            throw new InvalidArgumentException('Telegram did not return the bot profile settings.');
        }

        $languages = [];

        foreach ($this->locales() as $code => $locale) {
            $params = self::languageParams($code);
            $languages[$code] = [
                'name' => self::field($this->bot->getMyName($params), 'name'),
                'description' => self::field($this->bot->getMyDescription($params), 'description'),
                'short_description' => self::field($this->bot->getMyShortDescription($params), 'short_description'),
                'commands' => self::commandList($this->bot->getMyCommands(self::commandParams($code))),
            ];
        }

        return new BotProfile(
            $languages,
            self::menu($this->bot->getChatMenuButton()),
            ['supports_inline_queries' => $inline, 'can_join_groups' => $groups],
        );
    }

    /**
     * @param  array<array-key, mixed>|null  $me
     * @return list<ProfileChange>
     */
    public function diff(BotProfile $desired, ?array $me = null): array
    {
        $desired->validate();
        $current = $this->current($me);
        $changes = [];

        foreach ($desired->languages as $code => $language) {
            $live = $current->languages[$code];

            foreach (self::TEXT_SETTERS as $field => $method) {
                if ($language[$field] !== $live[$field]) {
                    $changes[] = new ProfileChange($method, self::languageParams($code) + [$field => $language[$field]], $code);
                }
            }

            if ($language['commands'] !== $live['commands']) {
                $changes[] = new ProfileChange('setMyCommands', self::commandParams($code) + ['commands' => $language['commands']], $code);
            }
        }

        if ($desired->menuButton !== $current->menuButton) {
            $changes[] = new ProfileChange('setChatMenuButton', ['menu_button' => $desired->menuButton]);
        }

        $settings = array_diff_assoc($desired->settings, $current->settings);

        if ($settings !== []) {
            $changes[] = new ProfileChange('setMySettings', $settings);
        }

        return $changes;
    }

    /**
     * @param  list<ProfileChange>  $changes
     * @param  Closure(ProfileChange): void  $onApplied
     */
    public function apply(array $changes, Closure $onApplied): void
    {
        $bot = new TelegramBot($this->bot->client()->withoutRetries());

        foreach ($changes as $index => $change) {
            if ($index > 0) {
                Sleep::for(1)->second();
            }

            $params = $change->parameters;
            $applied = match ($change->method) {
                'setMyName' => $bot->setMyName($params),
                'setMyDescription' => $bot->setMyDescription($params),
                'setMyShortDescription' => $bot->setMyShortDescription($params),
                'setMyCommands' => $bot->setMyCommands($params),
                'setChatMenuButton' => $bot->setChatMenuButton($params),
                'setMySettings' => $bot->setMySettings($params),
                default => throw new LogicException('Unknown bot profile change.'),
            };

            if (! $applied) {
                throw new InvalidArgumentException("Telegram did not apply {$change->label()}.");
            }

            $onApplied($change);
        }
    }

    private function supportProfile(): BotProfile
    {
        $languages = [];

        foreach ($this->locales() as $code => $locale) {
            $languages[$code] = [
                'name' => BotText::plain(Config::string('telegram_profile.support.name_key'), [], $locale),
                'description' => BotText::plain(Config::string('telegram_profile.support.description_key'), [], $locale),
                'short_description' => BotText::plain(Config::string('telegram_profile.support.short_description_key'), [], $locale),
                'commands' => [['command' => 'start', 'description' => BotText::plain(Config::string('telegram_profile.support.start_key'), [], $locale)]],
            ];
        }

        return new BotProfile($languages, ['type' => 'default'], [
            'supports_inline_queries' => Config::boolean('telegram_profile.support.supports_inline_queries'),
            'can_join_groups' => Config::boolean('telegram_profile.support.can_join_groups'),
        ]);
    }

    private static function text(string $field, string $locale): string
    {
        return BotText::plain(Config::string("telegram_profile.{$field}_key"), [], $locale);
    }

    /** @return array<string, string> */
    private function locales(): array
    {
        $key = $this->bot->client()->bot === TelegramBotKey::Support ? 'telegram_profile.support.locales' : 'telegram_profile.locales';
        /** @var array<string, string> $locales */
        $locales = Config::array($key);

        return $locales;
    }

    /** @return array{language_code?: string} */
    private static function languageParams(string $code): array
    {
        return $code === '' ? [] : ['language_code' => $code];
    }

    /** @return array{scope: array{type: 'default'}, language_code?: string} */
    private static function commandParams(string $code): array
    {
        return ['scope' => ['type' => 'default'], ...self::languageParams($code)];
    }

    /** @param array<array-key, mixed> $data */
    private static function field(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value)) {
            throw new InvalidArgumentException("Telegram did not return a valid {$key}.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $commands
     * @return Commands
     */
    private static function commandList(array $commands): array
    {
        $result = [];

        foreach ($commands as $command) {
            if (! is_array($command)) {
                throw new InvalidArgumentException('Telegram returned an invalid command list.');
            }

            $result[] = ['command' => self::field($command, 'command'), 'description' => self::field($command, 'description')];
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $button
     * @return Menu
     */
    private static function menu(array $button): array
    {
        return match ($button['type'] ?? null) {
            'default' => ['type' => 'default'],
            'commands' => ['type' => 'commands'],
            'web_app' => [
                'type' => 'web_app',
                'text' => self::field($button, 'text'),
                'web_app' => ['url' => self::field(is_array($button['web_app'] ?? null) ? $button['web_app'] : [], 'url')],
            ],
            default => throw new InvalidArgumentException('Telegram did not return a valid menu button.'),
        };
    }
}
