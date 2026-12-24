<?php

namespace Tests\Support\Bot;

use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Events\Listings\ListingWithdrawn;
use App\Models\BotListingMessage;
use App\Models\Favorite;
use App\Models\User;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CityNames;
use App\Telegram\Rendering\Html;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Assert;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/**
 * The conversation runner of the bot (WP-51, "Conversation runner"): a user talks to the bot through the real webhook
 * route (`UpdateFactory::post()`, the test run's `sync` queue) and `FakeBotApi` captures what comes out. Inputs post
 * one update each; expectations consume the captured calls in order, and an input fails the test while a call of the
 * previous step is still unexpected. Calls that only read (`getStickerSet`, `getFile`, `getMe`) are not outputs.
 *
 * Always asserted, after every input: `FakeBotApi`'s validators refused nothing; a pressed button got exactly one
 * `answerCallbackQuery`; an edit targets a message the bot sent in this conversation or the pressed one.
 *
 * Texts are a catalogue key (`bot.<key>`, with parameters as `[key, params]`), a text id of `txt-keys.json`
 * (`TXT-BOT-039`) or a literal; they are rendered in the conversation's locale and compared with whitespace
 * normalised. Keyboards are given as rows of labels, resolved the same way; `[]` means no keyboard, null not checked.
 */
final class Conversation
{
    /** Calls that read and send nothing to a chat. */
    private const array READS = ['getStickerSet', 'getFile', 'getMe', 'getWebhookInfo', 'downloadFile'];

    private readonly FakeBotApi $api;

    private readonly UpdateFactory $factory;

    private string $locale;

    private ?string $languageCode;

    /** The Telegram id of the current user (`as()`). */
    private int $userId;

    /** Index of the next call of `FakeBotApi::calls()` to consume. */
    private int $cursor = 0;

    /** @var array<int, array{text: string, keyboard: list<list<array<string, mixed>>>, photo: bool}> the bot's messages by id, in sent order */
    private array $messages = [];

    private ?int $pressed = null;

    private ?string $query = null;

    /** @var array<string, list<string>>|null */
    private static ?array $txtKeys = null;

    private ?RequestNoticeScene $requestNoticeScene = null;

    public function __construct(string $user = 'A', string $locale = 'ru', ?FakeBotApi $api = null)
    {
        $this->api = $api ?? FakeBotApi::install();
        $this->factory = new UpdateFactory;
        $this->locale = $locale;
        $this->languageCode = $locale;
        $this->userId = self::userId($user);
        $this->factory->fromUser($this->userId, $locale);
    }

    public function api(): FakeBotApi
    {
        return $this->api;
    }

    // Input.

    public function send(string $text): self
    {
        if (preg_match('~^(/[a-z_]+)(?:\s+(.*))?$~sD', $text, $match) === 1) {
            return $this->post($this->factory->command($match[1], ($match[2] ?? '') === '' ? null : $match[2]));
        }

        return $this->post($this->factory->text($text));
    }

    /**
     * Presses the button with this label in the last message of the bot that has a keyboard.
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $label
     */
    public function press(string|array $label): self
    {
        $withKeyboard = array_filter($this->messages, fn (array $message): bool => $message['keyboard'] !== []);
        Assert::assertNotSame([], $withKeyboard, 'No message of the bot has a keyboard to press.');

        return $this->pressIn((int) array_key_last($withKeyboard), $label);
    }

    /**
     * Presses the button with this label in the bot's message at this index (0 = the first one it sent).
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $label
     */
    public function pressOn(int $messageIndex, string|array $label): self
    {
        $ids = array_keys($this->messages);
        Assert::assertArrayHasKey($messageIndex, $ids, "The bot sent no message at index {$messageIndex}.");

        return $this->pressIn($ids[$messageIndex], $label);
    }

    /** Makes the conversation's user known before his first update (a press first makes no user since WP-56, S13). */
    public function known(): self
    {
        $this->factory->known();

        return $this;
    }

    /** Presses a button with these data (forged or outdated) on the bot's last message. */
    public function pressData(string $data): self
    {
        $last = array_key_last($this->messages);

        return $this->postCallback($data, $last ?? 1);
    }

    /**
     * Sends a button label as text, rendered in the conversation's locale: a reply keyboard's button (WP-56, `Отмена`).
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $label
     */
    public function sendLabel(string|array $label): self
    {
        return $this->post($this->factory->text($this->render($label, true)));
    }

    public function sendContact(string $phone = UpdateFactory::PHONE): self
    {
        return $this->post($this->factory->contact(phone: $phone));
    }

    public function sendForwardedContact(): self
    {
        return $this->post($this->factory->forwardedContact());
    }

    public function sendVoice(int $duration = 3): self
    {
        $update = $this->factory->voice();
        $update['message']['voice']['duration'] = $duration;

        return $this->post($update);
    }

    public function sendPhoto(): self
    {
        return $this->post($this->factory->photo());
    }

    /** Saves the listing as a favourite of the current user (WP-53), as the Mini App would; posts nothing. */
    public function favourite(int $number): self
    {
        $user = User::query()->where('telegram_user_id', $this->userId)->firstOrFail();
        Favorite::query()->insert(['user_id' => $user->id, 'listing_number' => $number, 'created_at' => now()]);

        return $this;
    }

    /** Flags the listing's photos as gone (WP-53, LB-BOT-006), as a refused cover would; posts nothing. */
    public function photosGone(int $number): self
    {
        CardPhotoSource::markPhotosGone($number);

        return $this;
    }

    /**
     * Answers the listing cards from another driver from now on (WP-53): `legacy` puts `source.listings.card` on the
     * legacy driver, answered by a fake with the shape of `ListingArrays::details()` and its photos on the test media
     * host, so the card carries no demo marker; posts nothing.
     */
    public function cardSource(string $driver): self
    {
        Assert::assertSame('legacy', $driver, 'Only the legacy card source can be chosen.');
        $features = config('sources.features');
        $features['source.listings.card']['default'] = ['*' => 'legacy'];
        config(['sources.features' => $features]);
        $fake = new FakeListingSource;
        $fake->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
            'number' => $number,
            'photos' => ['preview' => [], 'count' => 2, 'cover' => null, 'items' => [CardFixtures::MEDIA.'/legacy/'.$number.'/1.jpg', CardFixtures::MEDIA.'/legacy/'.$number.'/2.jpg']],
        ]));
        app()->instance(LegacyListingSource::class, $fake);

        return $this;
    }

    public function chatMember(string $status): self
    {
        return $this->post($this->factory->myChatMember($status));
    }

    public function wait(int $minutes): self
    {
        test()->travel($minutes)->minutes();

        return $this;
    }

    /**
     * @param  list<int>  $numbers
     * @param  array<string, mixed>  $settings
     */
    public function planRadarDelivery(string $mode, array $numbers, string $at, array $settings = []): self
    {
        RadarSending::configure();
        test()->travelTo(RadarSending::at($at));
        $user = $this->factory->known();
        $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
        RadarSending::settings($user, $settings);
        $radar = RadarSending::radar($user, RadarMode::from($mode));

        foreach ($numbers as $number) {
            RadarSending::plan($radar, $number);
        }

        return $this;
    }

    public function releaseRadarDelivery(): self
    {
        $this->expectNothing();
        $before = count($this->api->calls());
        RadarSending::deliver($this->factory->known());
        $this->api->assertNoViolations();

        foreach (array_slice($this->api->calls(), $before, null, true) as $index => [$method, $params]) {
            $this->capture($index, $method, $params);
        }

        return $this;
    }

    public function withdrawListing(int $number): self
    {
        $this->expectNothing();
        $this->pressed = BotListingMessage::query()->where('chat_id', $this->userId)->where('listing_number', $number)->sole()->message_id;
        $before = count($this->api->calls());
        ListingWithdrawn::dispatch($number, 'source');
        $this->api->assertNoViolations();

        foreach (array_slice($this->api->calls(), $before, null, true) as $index => [$method, $params]) {
            $this->capture($index, $method, $params);
        }

        return $this;
    }

    public function requestNotice(string $action): self
    {
        $this->expectNothing();
        $this->requestNoticeScene ??= new RequestNoticeScene;
        $before = count($this->api->calls());
        $this->requestNoticeScene->run($action, $this->userId, $this->locale);

        return $this->captureNotices($before);
    }

    public function moderationNotice(string $action): self
    {
        $this->expectNothing();
        $before = count($this->api->calls());
        (new ModerationNoticeScene)->run($action, $this->userId, $this->locale);

        return $this->captureNotices($before);
    }

    public function captureNotices(int $before = 0): self
    {
        $this->api->assertNoViolations();

        foreach (array_slice($this->api->calls(), $before, null, true) as $index => [$method, $params]) {
            $this->capture($index, $method, $params);
        }

        return $this;
    }

    /** From now on expectations are rendered in this locale (the user switched the bot's language); the client stays. */
    public function expectLocale(string $locale): self
    {
        $this->locale = $locale;

        return $this;
    }

    /** Switches to another user (`A`, `B`, …); a language code (null for none) also changes the expected locale. */
    public function as(string $user, string|false|null $languageCode = false): self
    {
        if ($languageCode !== false) {
            $this->languageCode = $languageCode;
            $this->locale = BotLocale::fromLanguageCode($languageCode);
        }

        $this->userId = self::userId($user);
        $this->factory->fromUser($this->userId, $this->languageCode ?? 'ru');

        return $this;
    }

    // Expectations.

    /**
     * @param  string|array{0: string, 1: array<string, mixed>}|null  $text
     * @param  list<string|array<array-key, mixed>>  $contains
     */
    public function expectNew(string|array|null $text, ?array $keyboard = null, array $contains = []): self
    {
        $params = $this->next('sendMessage');

        if ($text !== null) {
            $this->assertText($text, $params['text'] ?? null, false);
        }

        $this->assertCaptionHolds((string) ($params['text'] ?? ''), $contains, []);
        $this->assertKeyboard($keyboard, $params['reply_markup'] ?? null);

        return $this;
    }

    /**
     * A new message with a reply keyboard (WP-56, `/owner`): its rows of labels (keys or literals, the button
     * `request_contact` marked by the label's own key — `bot.owner.share_number` — checked to request the contact), or
     * `remove` for `remove_keyboard`.
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $text
     * @param  list<list<string>>|'remove'  $reply
     */
    public function expectNewWithReplyKeyboard(string|array $text, array|string $reply): self
    {
        $params = $this->next('sendMessage');
        $this->assertText($text, $params['text'] ?? null, false);
        $markup = $params['reply_markup'] ?? null;

        if ($reply === 'remove') {
            Assert::assertSame(['remove_keyboard' => true], $markup, 'The reply keyboard was not removed.');

            return $this;
        }

        Assert::assertIsArray($markup);
        Assert::assertIsArray($markup['keyboard'] ?? null, 'The message has no reply keyboard.');
        $labels = array_map(fn (array $row): array => array_map(fn (array $button): string => self::normalise((string) ($button['text'] ?? '')), $row), $markup['keyboard']);
        $wanted = array_map(fn (array $row): array => array_map(fn (string $label): string => $this->render($label, true), $row), $reply);
        Assert::assertSame($wanted, $labels, 'The reply keyboard differs.');

        foreach ($markup['keyboard'] as $r => $row) {
            foreach ($row as $b => $button) {
                Assert::assertSame($reply[$r][$b] === 'bot.owner.share_number', ($button['request_contact'] ?? false) === true, 'The button that requests the contact differs.');
            }
        }

        return $this;
    }

    /**
     * A card sent with its cover (WP-53): `sendPhoto` whose caption's first line is the text (the card's lines below it
     * are the renderer's tests' business) and whose keyboard is the one given.
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $firstLine
     * @param  list<string|array<array-key, mixed>>  $contains  texts (keys or literals) the whole caption holds
     * @param  list<string|array<array-key, mixed>>  $excludes  texts it must not hold
     */
    public function expectPhoto(string|array $firstLine, ?array $keyboard = null, array $contains = [], array $excludes = []): self
    {
        $params = $this->next('sendPhoto');
        $caption = (string) ($params['caption'] ?? '');
        $this->assertText($firstLine, explode("\n", $caption)[0], false);
        $this->assertKeyboard($keyboard, $params['reply_markup'] ?? null);

        $this->assertCaptionHolds($caption, $contains, $excludes);

        return $this;
    }

    /**
     * The re-render of a pressed photo copy (WP-53): `editMessageCaption` of that message whose caption's first line is
     * the text, with the keyboard given.
     *
     * @param  string|array{0: string, 1: array<string, mixed>}  $firstLine
     * @param  list<string|array<array-key, mixed>>  $contains  texts (keys or literals) the whole caption holds
     * @param  list<string|array<array-key, mixed>>  $excludes  texts it must not hold
     */
    public function expectCaptionEdit(string|array $firstLine, ?array $keyboard = null, array $contains = [], array $excludes = []): self
    {
        $params = $this->next('editMessageCaption');
        Assert::assertSame($this->pressed, $params['message_id'] ?? null, 'The caption of another message was edited.');
        $caption = (string) ($params['caption'] ?? '');
        $this->assertText($firstLine, explode("\n", $caption)[0], false);
        $this->assertKeyboard($keyboard, $params['reply_markup'] ?? null);
        $this->assertCaptionHolds($caption, $contains, $excludes);

        return $this;
    }

    /**
     * @param  list<string|array<array-key, mixed>>  $contains
     * @param  list<string|array<array-key, mixed>>  $excludes
     */
    private function assertCaptionHolds(string $caption, array $contains, array $excludes): void
    {
        $caption = self::normalise($caption);

        foreach ($contains as $text) {
            Assert::assertStringContainsString($this->render($text, false), $caption, 'The caption lacks a text it should hold.');
        }

        foreach ($excludes as $text) {
            Assert::assertStringNotContainsString($this->render($text, false), $caption, 'The caption holds a text it must not.');
        }
    }

    /** The keyboard of the pressed message replaced by the one given (WP-53: the submenus and their restore). */
    public function expectKeyboardEdit(array $keyboard): self
    {
        $params = $this->next('editMessageReplyMarkup');
        Assert::assertSame($this->pressed, $params['message_id'] ?? null, 'The keyboard of another message was edited.');
        $this->assertKeyboard($keyboard, $params['reply_markup'] ?? null);

        return $this;
    }

    /** A venue replying to the pressed message (WP-53, `📍 На карте`). */
    public function expectVenue(): self
    {
        $params = $this->next('sendVenue');
        Assert::assertSame($this->pressed, $params['reply_parameters']['message_id'] ?? null, 'The venue does not reply to the card.');

        return $this;
    }

    /** An album of this many photos replying to the pressed message (WP-53, `📷 Ещё N фото`). */
    public function expectAlbum(int $count): self
    {
        $params = $this->next('sendMediaGroup');
        Assert::assertCount($count, is_array($params['media'] ?? null) ? $params['media'] : [], 'The album has another number of photos.');
        Assert::assertSame($this->pressed, $params['reply_parameters']['message_id'] ?? null, 'The album does not reply to the card.');

        return $this;
    }

    /**
     * @param  string|array{0: string, 1: array<string, mixed>}|null  $text  null only with `$contains`
     * @param  list<string|array<array-key, mixed>>  $contains
     */
    public function expectEdit(string|array|null $text, ?array $keyboard = null, array $contains = []): self
    {
        $params = $this->next('editMessageText');

        if ($text !== null || $contains === []) {
            $this->assertText($text, $params['text'] ?? null, false);
        }

        $this->assertCaptionHolds((string) ($params['text'] ?? ''), $contains, []);
        $this->assertKeyboard($keyboard, $params['reply_markup'] ?? null);

        return $this;
    }

    /** @param  string|array{0: string, 1: array<string, mixed>}  $key */
    public function expectToast(string|array $key): self
    {
        $params = $this->answer();
        Assert::assertArrayNotHasKey('show_alert', $params, 'The answer is an alert, not a toast.');
        $this->assertText($key, $params['text'] ?? null, true);

        return $this;
    }

    /** @param  string|array{0: string, 1: array<string, mixed>}  $key */
    public function expectAlert(string|array $key): self
    {
        $params = $this->answer();
        Assert::assertTrue(($params['show_alert'] ?? false) === true, 'The answer is not an alert.');
        $this->assertText($key, $params['text'] ?? null, true);

        return $this;
    }

    public function expectSilent(): self
    {
        Assert::assertSame(['callback_query_id'], array_keys($this->answer()), 'The answer is not silent.');

        return $this;
    }

    public function expectSticker(string $name): self
    {
        $params = $this->next('sendSticker');
        $cached = Cache::get('bot:asset:'.app(TelegramBotIdentity::class)->id().':'.$name);
        Assert::assertContains($params['sticker'] ?? null, array_filter([$cached, '@file:'.$name.'.webp']), "The sticker sent is not {$name}.");

        return $this;
    }

    /** One `setMyCommands` for this user's chat with the command menu of the conversation's locale. */
    public function expectCommandMenu(): self
    {
        $params = $this->next('setMyCommands');
        Assert::assertSame(app(BotCommandList::class)->for($this->locale), $params['commands'] ?? null, 'The command menu differs.');
        Assert::assertSame(['type' => 'chat', 'chat_id' => $this->userId], $params['scope'] ?? null, 'The menu is not for this chat.');

        return $this;
    }

    /** One `deleteMyCommands` for this user's chat: the menu back to the default scopes (WP-56, the erasure). */
    public function expectCommandMenuReset(): self
    {
        $params = $this->next('deleteMyCommands');
        Assert::assertSame(['scope' => ['type' => 'chat', 'chat_id' => $this->userId]], $params, 'The reset is not for this chat.');

        return $this;
    }

    public function expectReaction(string $emoji): self
    {
        $params = $this->next('setMessageReaction');
        Assert::assertSame([['type' => 'emoji', 'emoji' => $emoji]], $params['reaction'] ?? null);

        return $this;
    }

    /** The keyboard of the pressed message removed; after a text input, of a message the bot sent (WP-54's amount prompt). */
    public function expectKeyboardRemoved(): self
    {
        $params = $this->next('editMessageReplyMarkup');
        Assert::assertSame(['inline_keyboard' => []], $params['reply_markup'] ?? null, 'The keyboard was not removed.');

        if ($this->pressed === null) {
            Assert::assertArrayHasKey((int) ($params['message_id'] ?? 0), $this->messages, 'The keyboard of a message the bot did not send was removed.');
        } else {
            Assert::assertSame($this->pressed, $params['message_id'] ?? null, 'The keyboard of another message was removed.');
        }

        return $this;
    }

    /** @param  list<string>  $methods */
    public function expectMethods(array $methods): void
    {
        foreach ($methods as $method) {
            $this->next($method);
        }

        $this->expectNothing();
    }

    public function expectNothing(): self
    {
        $pending = array_map(fn (array $call): string => $call[0], $this->pending());
        Assert::assertSame([], $pending, 'The bot made calls no expectation consumed: '.implode(', ', $pending).'.');

        return $this;
    }

    /**
     * One expected call of a transcript: `call` and, by method, `text`, `keyboard`, `reply_keyboard` (WP-56, see
     * `expectNewWithReplyKeyboard()`), `show_alert`, `sticker`, `emoji`
     * (`deleteMyCommands`, WP-56: the chat's menu reset;
     * `sendPhoto` and `editMessageCaption`: `text` is the caption's first line; both may add `caption_contains` and
     * `caption_excludes`, lists of texts — keys or literals; `editMessageReplyMarkup` with a keyboard is a new keyboard, without one
     * the keyboard removed; `sendMediaGroup` takes `count`).
     *
     * @param  array<string, mixed>  $out
     */
    public function expectCall(array $out): self
    {
        $text = $out['text'] ?? null;
        $keyboard = array_key_exists('keyboard', $out) ? $out['keyboard'] : null;

        return match ($out['call'] ?? null) {
            'sendMessage' => array_key_exists('reply_keyboard', $out) ? $this->expectNewWithReplyKeyboard($text, $out['reply_keyboard']) : $this->expectNew($text, $keyboard, $out['text_contains'] ?? []),
            'sendPhoto' => $this->expectPhoto($text, $keyboard, $out['caption_contains'] ?? [], $out['caption_excludes'] ?? []),
            'editMessageText' => $this->expectEdit($text, $keyboard, $out['text_contains'] ?? []),
            'editMessageCaption' => $this->expectCaptionEdit($text, $keyboard, $out['caption_contains'] ?? [], $out['caption_excludes'] ?? []),
            'editMessageReplyMarkup' => is_array($keyboard) && $keyboard !== [] ? $this->expectKeyboardEdit($keyboard) : $this->expectKeyboardRemoved(),
            'sendVenue' => $this->expectVenue(),
            'sendMediaGroup' => $this->expectAlbum((int) ($out['count'] ?? 0)),
            'answerCallbackQuery' => match (true) {
                $text === null => $this->expectSilent(),
                ($out['show_alert'] ?? false) === true => $this->expectAlert($text),
                default => $this->expectToast($text),
            },
            'sendSticker' => $this->expectSticker((string) $out['sticker']),
            'setMessageReaction' => $this->expectReaction((string) $out['emoji']),
            'setMyCommands' => $this->expectCommandMenu(),
            'deleteMyCommands' => $this->expectCommandMenuReset(),
            default => Assert::fail('A transcript expects an unknown call: '.json_encode($out)),
        };
    }

    // Internals.

    /** @param  string|array{0: string, 1: array<string, mixed>}  $label */
    private function pressIn(int $messageId, string|array $label): self
    {
        $wanted = $this->render($label, true);

        foreach ($this->messages[$messageId]['keyboard'] as $row) {
            foreach ($row as $button) {
                if (self::normalise((string) ($button['text'] ?? '')) === $wanted && isset($button['callback_data'])) {
                    return $this->postCallback((string) $button['callback_data'], $messageId);
                }
            }
        }

        Assert::fail("No button «{$wanted}» in the message {$messageId}.");
    }

    private function postCallback(string $data, int $messageId): self
    {
        $this->pressed = $messageId;
        $update = $this->factory->callback($data, $messageId);

        if ($this->messages[$messageId]['photo'] ?? false) {
            unset($update['callback_query']['message']['text']);
            $update['callback_query']['message']['photo'] = [['file_id' => 'photo-'.$messageId, 'file_unique_id' => 'u'.$messageId, 'width' => 800, 'height' => 600]];
            $update['callback_query']['message']['caption'] = $this->messages[$messageId]['text'];
        }
        $this->query = (string) $update['callback_query']['id'];
        $this->post($update);

        $answers = array_filter(array_slice($this->api->calls(), $this->cursor), fn (array $call): bool => $call[0] === 'answerCallbackQuery' && ($call[1]['callback_query_id'] ?? null) === $this->query);
        Assert::assertCount(1, $answers, 'A pressed button must be answered exactly once.');

        return $this;
    }

    /** @param  array<string, mixed>  $update */
    private function post(array $update): self
    {
        $this->expectNothing();

        if ($this->languageCode === null) {
            foreach (['message', 'callback_query', 'my_chat_member'] as $type) {
                unset($update[$type]['from']['language_code']);
            }
        }

        if (! isset($update['callback_query'])) {
            $this->pressed = null;
            $this->query = null;
        }

        $before = count($this->api->calls());
        $response = $this->factory->post($update);
        $this->api->assertNoViolations();
        $response->assertOk();

        foreach (array_slice($this->api->calls(), $before, null, true) as $index => [$method, $params]) {
            $this->capture($index, $method, $params);
        }

        return $this;
    }

    /** @param  array<string, mixed>  $params */
    private function capture(int $index, string $method, array $params): void
    {
        $keyboard = fn (): array => is_array($params['reply_markup']['inline_keyboard'] ?? null) ? $params['reply_markup']['inline_keyboard'] : [];

        if ($method === 'sendMessage' || $method === 'sendPhoto') {
            $result = $this->api->result($index);
            $this->messages[(int) ($result['message_id'] ?? 0)] = ['text' => (string) ($params['text'] ?? $params['caption'] ?? ''), 'keyboard' => $keyboard(), 'photo' => $method === 'sendPhoto'];

            return;
        }

        if (in_array($method, ['editMessageText', 'editMessageCaption', 'editMessageReplyMarkup'], true)) {
            $id = (int) ($params['message_id'] ?? 0);
            Assert::assertTrue(isset($this->messages[$id]) || $id === $this->pressed, "An edit targets the message {$id}, which the bot did not send in this conversation.");
            $this->messages[$id] = [
                'text' => match ($method) {
                    'editMessageText' => (string) ($params['text'] ?? ''),
                    'editMessageCaption' => (string) ($params['caption'] ?? ''),
                    default => $this->messages[$id]['text'] ?? '',
                },
                'keyboard' => $keyboard(),
                'photo' => $this->messages[$id]['photo'] ?? false,
            ];
        }
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function pending(): array
    {
        $calls = array_slice($this->api->calls(), $this->cursor);

        return array_values(array_filter($calls, fn (array $call): bool => ! in_array($call[0], self::READS, true)));
    }

    /** @return array<string, mixed> */
    private function next(string $method): array
    {
        $calls = $this->api->calls();

        while (isset($calls[$this->cursor]) && in_array($calls[$this->cursor][0], self::READS, true)) {
            $this->cursor++;
        }

        Assert::assertArrayHasKey($this->cursor, $calls, "Expected {$method}, but the bot made no further call.");
        [$called, $params] = $calls[$this->cursor++];
        Assert::assertSame($method, $called, "Expected {$method}, but the bot called {$called}.");

        return $params;
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        $params = $this->next('answerCallbackQuery');
        Assert::assertSame($this->query, $params['callback_query_id'] ?? null, 'The answer is not for the last pressed button.');

        return $params;
    }

    /** @param  string|array{0: string, 1: array<string, mixed>}  $expected */
    private function assertText(string|array|null $expected, mixed $actual, bool $plain): void
    {
        Assert::assertNotNull($expected, 'An expectation needs a text.');
        Assert::assertSame($this->render($expected, $plain), self::normalise((string) $actual));
    }

    /**
     * A row of an expected keyboard: its labels (each a key or literal, `[key, params]` or `{selected: label}` — the
     * label with `✅ `), `@languages` — the language buttons other than the conversation's locale, in the fixed order
     * ru, uz, en (the welcome's third row) — or `@languages_selected`: all three, the conversation's locale with `✅ `
     * (the `/settings` panel, WP-56).
     *
     * @param  list<string|array{0: string, 1: array<string, mixed>}>|string  $row
     * @return list<string|array<array-key, mixed>>
     */
    private function row(array|string $row): array
    {
        if ($row === '@languages') {
            return array_values(array_map(fn (string $code): string => 'bot.buttons.lang_'.$code, array_diff(['ru', 'uz', 'en'], [$this->locale])));
        }

        if ($row === '@languages_selected') {
            return array_map(fn (string $code): string|array => $code === $this->locale ? ['selected' => 'bot.buttons.lang_'.$code] : 'bot.buttons.lang_'.$code, ['ru', 'uz', 'en']);
        }

        Assert::assertIsArray($row, 'A keyboard row is a list of labels or "@languages".');

        return $row;
    }

    /** @param  list<list<string>|string>|null  $expected  rows of labels, or `@languages` (see `row()`) */
    private function assertKeyboard(?array $expected, mixed $markup): void
    {
        if ($expected === null) {
            return;
        }

        $rows = is_array($markup) && is_array($markup['inline_keyboard'] ?? null) ? $markup['inline_keyboard'] : [];
        $labels = array_map(fn (array $row): array => array_map(fn (array $button): string => self::normalise((string) ($button['text'] ?? '')), $row), $rows);
        $wanted = array_map(fn (array|string $row): array => array_map(fn (string|array $label): string => $this->render($label, true), $this->row($row)), $expected);

        Assert::assertSame($wanted, $labels, 'The keyboard differs.');
    }

    /**
     * A text of an expectation: a key or literal, `[key, params]`, `{by_locale: {ru, uz, en}}` (a literal per locale: a
     * text the spec words outside the catalogue, such as a radar title), `{selected: text}` (`✅ ` and the text), or
     * `{parts: [...]}` — parts joined by line breaks, each one of those, `{b: part}` (bold) or `{i: part}` (italic). A
     * parameter is a literal or `{b: value}`, `{language: true}` (the label of the conversation's language, WP-56),
     * `{number: n}` (`BotFormat::number()`
     * in the conversation's locale), `{city_names: [codes]}` (the catalogue names, comma-separated) or `{key: text}` (a
     * key rendered in the conversation's locale).
     *
     * @param  string|array<array-key, mixed>  $text
     */
    private function render(string|array $text, bool $plain): string
    {
        if (is_array($text) && is_array($text['by_locale'] ?? null)) {
            $literal = $text['by_locale'][$this->locale] ?? Assert::fail("The text has no wording in {$this->locale}.");

            return self::normalise((string) $literal);
        }

        if (is_array($text) && array_key_exists('selected', $text)) {
            return self::normalise(InlineKeyboard::SELECTED.$this->render($text['selected'], $plain));
        }

        if (is_array($text) && is_array($text['parts'] ?? null)) {
            return self::normalise(implode("\n", array_map(fn (mixed $part): string => $this->part($part, $plain), $text['parts'])));
        }

        [$key, $params] = is_array($text) ? [$text[0], array_map(fn (mixed $value): mixed => $this->param($value), $text[1])] : [$text, []];

        if (preg_match('/^TXT-BOT-\d{3}$/D', $key) === 1) {
            $key = self::txtKeys()[$key][0] ?? Assert::fail("{$key} has no key in txt-keys.json.");
        }

        if (str_starts_with($key, 'bot.')) {
            $key = substr($key, 4);

            return self::normalise($plain ? BotText::plain($key, $params, $this->locale) : BotText::get($key, $params, $this->locale));
        }

        return self::normalise($key);
    }

    private function part(mixed $part, bool $plain): string
    {
        if (is_array($part) && array_key_exists('b', $part)) {
            return '<b>'.$this->part($part['b'], $plain).'</b>';
        }

        if (is_array($part) && array_key_exists('i', $part)) {
            return '<i>'.$this->part($part['i'], $plain).'</i>';
        }

        Assert::assertTrue(is_string($part) || is_array($part), 'A part of a text is a key, a literal or [key, params].');

        return $this->render($part, $plain);
    }

    private function param(mixed $value): mixed
    {
        return match (true) {
            is_array($value) && array_key_exists('by_locale', $value) => $this->render($value, true),
            is_array($value) && array_key_exists('b', $value) => Html::bold((string) $this->param($value['b'])),
            is_array($value) && is_string($value['key'] ?? null) => $this->render($value['key'], true),
            is_array($value) && ($value['language'] ?? null) === true => BotText::plain('buttons.lang_'.$this->locale, [], $this->locale),
            is_array($value) && is_int($value['number'] ?? null) => BotFormat::number($value['number'], $this->locale),
            is_array($value) && is_array($value['city_names'] ?? null) => implode(', ', array_map(fn (string $code): string => CityNames::name($code, $code, $this->locale), $value['city_names'])),
            default => $value,
        };
    }

    private static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function userId(string $user): int
    {
        Assert::assertMatchesRegularExpression('/^[A-Z]$/D', $user, 'A user is one capital letter.');

        return UpdateFactory::FIRST_USER_ID + ord($user) - ord('A');
    }

    /** @return array<string, list<string>> */
    private static function txtKeys(): array
    {
        if (self::$txtKeys === null) {
            $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Bot/txt-keys.json'), true);
            self::$txtKeys = is_array($decoded['texts'] ?? null) ? $decoded['texts'] : [];
        }

        return self::$txtKeys;
    }
}
