<?php

namespace Tests\Support\Bot;

use App\Enums\CardStyle;
use App\Enums\Delivery\CardOrigin;
use App\Models\User;
use App\Services\Delivery\CardSender;
use App\Services\Delivery\CardSendResult;
use App\Services\Identity\SettingsService;
use App\Services\Sources\Data\ListingDetails;
use App\Telegram\Callbacks\CallbackCodec;
use Closure;
use PHPUnit\Framework\Assert;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/**
 * The rich card (WP-66) as its tests meet it: the user's choice and the switch, a listing with a given number of
 * photos, the message Telegram shows after a send or an edit, a press on that message through the webhook, and the
 * parts of a `rich_message` a reader sees.
 */
final class RichCards
{
    /**
     * Telegram's refusal of the content of a message; it does not document how it words one of a rich message.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function refused(): array
    {
        return FakeBotApi::error(400, 'Bad Request: the message is refused');
    }

    /** Saves the user's card style and sets the switch `bot.card.rich`. */
    public static function choose(User $user, CardStyle $style = CardStyle::Rich, bool $on = true): void
    {
        config(['bot.card.rich' => $on]);
        app(SettingsService::class)->patch($user, ['card_style' => $style->value]);
        $user->unsetRelation('settings');
    }

    /** @return list<string> the addresses of the photos of `listing()` */
    public static function photos(int $count, int $number = 100012): array
    {
        return $count === 0 ? [] : array_map(static fn (int $i): string => CardFixtures::MEDIA."/stub/{$number}/{$i}.jpg", range(1, $count));
    }

    /**
     * Binds a source whose every listing has `$photos` photos on the media host, with the overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function listing(int $photos = 2, array $overrides = []): FakeListingSource
    {
        $fake = FakeListingSource::bind();
        $fake->details = self::details($photos, $overrides);

        return $fake;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return Closure(int): ListingDetails
     */
    public static function details(int $photos = 2, array $overrides = []): Closure
    {
        return static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
            'number' => $number,
            'photos' => ['preview' => [], 'count' => $photos, 'cover' => null, 'items' => self::photos($photos, $number)],
            ...$overrides,
        ]));
    }

    public static function send(User $user, int $number = 100012): CardSendResult
    {
        return app(CardSender::class)->send($user, $number, CardOrigin::Number, locale: 'ru');
    }

    /**
     * The card as the chat shows it after the calls Telegram accepted: the last body sent or edited, under the last
     * keyboard. A call that answered an error changed nothing.
     *
     * @return array<string, mixed> a Message
     */
    public static function shown(FakeBotApi $api): array
    {
        $shown = null;

        foreach ($api->calls() as $index => [$method, $params]) {
            $result = $api->result($index);

            if (! is_array($result)) {
                continue;
            }

            if (in_array($method, ['sendMessage', 'sendPhoto', 'sendRichMessage', 'editMessageText'], true)) {
                $shown = $result;
            } elseif ($method !== 'editMessageReplyMarkup' || $shown === null) {
                continue;
            }

            $shown['chat'] = ['id' => (int) $params['chat_id'], 'type' => 'private'];
            $shown['reply_markup'] = $params['reply_markup'] ?? ['inline_keyboard' => []];
        }

        return $shown ?? Assert::fail('No card is in the chat.');
    }

    /**
     * Presses a button of the card on the message, through the webhook.
     *
     * @param  array<string, mixed>  $message
     */
    public static function press(UpdateFactory $factory, array $message, int $number, string $op, string ...$values): void
    {
        $update = $factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, ...$values), $message['message_id']);
        unset($update['callback_query']['message']['text']);
        $update['callback_query']['message'] = [...$update['callback_query']['message'], ...$message];

        $factory->post($update)->assertOk();
    }

    /**
     * The photos of a `rich_message` as they were handed over, in order.
     *
     * @param  array<string, mixed>  $rich
     * @return list<string>
     */
    public static function media(array $rich): array
    {
        $found = [];
        array_walk_recursive($rich, static function (mixed $value, int|string $key) use (&$found): void {
            if ($key === 'media') {
                $found[] = $value;
            }
        });

        return $found;
    }

    /**
     * The texts a reader sees, in order: each paragraph, heading and table cell as one string, a block that opens on a
     * tap as its summary and then its own texts.
     *
     * @param  array<string, mixed>  $rich  a `rich_message`, or a block with `blocks`
     * @return list<string>
     */
    public static function texts(array $rich): array
    {
        $found = [];

        foreach ($rich['blocks'] as $block) {
            $found = match ($block['type']) {
                'table' => [...$found, ...array_map(static fn (array $cell): string => self::plain($cell['text']), array_merge(...$block['cells']))],
                'details' => [...$found, $block['summary'], ...self::texts($block)],
                'photo', 'slideshow' => $found,
                default => [...$found, self::plain($block['text'])],
            };
        }

        return $found;
    }

    /**
     * The rows of the table, name => value.
     *
     * @param  array<string, mixed>  $rich
     * @return array<string, string>
     */
    public static function table(array $rich): array
    {
        $rows = [];

        foreach ($rich['blocks'] as $block) {
            foreach ($block['type'] === 'table' ? $block['cells'] : [] as [$name, $value]) {
                $rows[self::plain($name['text'])] = self::plain($value['text']);
            }
        }

        return $rows;
    }

    /**
     * The lines of the description.
     *
     * @param  array<string, mixed>  $rich
     * @return list<string>
     */
    public static function description(array $rich): array
    {
        foreach ($rich['blocks'] as $block) {
            if ($block['type'] === 'details') {
                return self::texts($block);
            }
        }

        return [];
    }

    private static function plain(mixed $text): string
    {
        return match (true) {
            is_string($text) => $text,
            array_is_list($text) => implode('', array_map(self::plain(...), $text)),
            default => self::plain($text['text']),
        };
    }
}
