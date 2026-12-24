<?php

namespace App\Telegram\Rendering;

use App\Enums\Telegram\TelegramBotKey;
use App\Features\LlmVoiceQueries;
use App\Services\Ads\MetaAds;
use App\Services\Parsing\LlmGateway;
use App\Services\Parsing\LlmTask;
use App\Services\Parsing\QueryParser;
use App\Support\Brand;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\HtmlString;
use Laravel\Pennant\Feature;

/**
 * The policy of `/privacy` (WP-56, BOT-020, TXT-BOT-083): `bot.privacy.text` of the user's language with the brand
 * placeholders, the privacy page (`:privacy_url`) and the language-model sentence (`:llm_text`, decision L1):
 *
 * - `privacy.llm` while `LlmGateway` reports the text task of `QueryParser` configured: phones, handles, links and
 *   e-mails are masked before a text goes to `:llm`;
 * - `privacy.llm_voice` as well while `App\Features\LlmVoiceQueries` is active and the transcription is configured: a
 *   voice goes to speech recognition as recorded (WP-55 B4); with the switch on and no transcription provider no audio
 *   can leave, and the sentence would name no one;
 * - `privacy.llm_none` when neither applies, so the text never says "none" while text or audio can leave.
 *
 * `brand.llm_vendor` names the provider of the text task (`QueryParser::task()->provider ?? ai.default`); while it is
 * blank, `:llm` is that provider's configuration name. The voice sentence names the transcription provider
 * (`LlmTask::voice()->provider ?? ai.default_for_transcription`): `brand.llm_vendor` when both tasks route to the same
 * provider, else the transcription provider's configuration name (security review S1).
 *
 * `:analytics_text` follows `analytics.posthog.host` (S4): an EU host (`eu.posthog.com`, `eu.i.posthog.com`) gives
 * `privacy.analytics_eu` («серверы в ЕС»), any other host `privacy.analytics` without a region, a blank host
 * `privacy.analytics_none` — nothing is sent. The privacy page is `Brand::privacyUrl($locale)`; it stands in the text
 * as written, no link target, so it counts towards the length of the last message.
 *
 * `privacy.ads`, the paragraph on the Meta ads (WP-63, DEC-122, DEC-123), follows the one `:analytics_text` ends, only
 * while `MetaAds::disclosed()`: the switch is on, or a click recorded before is still held.
 *
 * `:contact_text`, the paragraph on support (WP-70), follows the support bot of WP-59: `privacy.support` («обычный
 * аккаунт Telegram») while it is not configured, `privacy.support_bot` once its token, webhook address and secret
 * are set — Telegram delivers the message, the bot passes it to the operators' own accounts, HOMI keeps the thread for
 * the periods of `telegram:support-prune` and `config/retention.php`.
 *
 * The text is sent as several messages when it is longer than Telegram's 4 096 characters, cut only between
 * paragraphs (`split()`).
 */
final readonly class PrivacyText
{
    public function __construct(private LlmGateway $gateway, private MetaAds $ads) {}

    /** @return non-empty-list<HtmlString> the messages of the policy, in order; the delete button goes under the last */
    public function messages(string $locale): array
    {
        return self::split($this->full($locale));
    }

    /** The policy as one text. */
    public function full(string $locale): string
    {
        return BotText::get('privacy.text', [
            'llm_text' => $this->llmSentence($locale),
            'analytics_text' => Html::raw($this->analyticsSentence($locale)->toHtml().$this->adsParagraph($locale)),
            'contact_text' => $this->supportParagraph($locale),
            'privacy_url' => Brand::privacyUrl($locale) ?? Brand::site(),
        ], $locale);
    }

    /** The language-model sentence of decision L1. */
    public function llmSentence(string $locale): HtmlString
    {
        $text = $this->gateway->configured(QueryParser::task());
        $voice = Feature::globally()->active(LlmVoiceQueries::class) && $this->gateway->configured(LlmTask::voice(), 'transcription');

        if (! $text && ! $voice) {
            return Html::raw(BotText::get('privacy.llm_none', [], $locale));
        }

        $sentences = [];

        $textProvider = self::provider(QueryParser::task(), 'ai.default');
        $voiceProvider = self::provider(LlmTask::voice(), 'ai.default_for_transcription');

        if ($text) {
            $sentences[] = BotText::get('privacy.llm', ['llm' => self::vendor($textProvider)], $locale);
        }

        if ($voice) {
            $sentences[] = BotText::get('privacy.llm_voice', ['llm' => $voiceProvider === $textProvider ? self::vendor($voiceProvider) : $voiceProvider], $locale);
        }

        return Html::raw(implode(' ', $sentences));
    }

    /** The analytics sentence of security review S4, by the PostHog host. */
    public function analyticsSentence(string $locale): HtmlString
    {
        $host = Config::get('analytics.posthog.host');
        $host = is_string($host) ? trim($host) : '';

        if ($host === '') {
            return Html::raw(BotText::get('privacy.analytics_none', [], $locale));
        }

        $name = parse_url(str_contains($host, '://') ? $host : 'https://'.$host, PHP_URL_HOST);
        $eu = in_array(is_string($name) ? strtolower($name) : '', ['eu.posthog.com', 'eu.i.posthog.com'], true);

        return Html::raw(BotText::get($eu ? 'privacy.analytics_eu' : 'privacy.analytics', [], $locale));
    }

    /** The paragraph on support, by whether the support bot is configured. */
    public function supportParagraph(string $locale): HtmlString
    {
        $bot = TelegramBotIdentity::for(TelegramBotKey::Support)->isConfigured();

        return Html::raw(BotText::get($bot ? 'privacy.support_bot' : 'privacy.support', [], $locale));
    }

    /** The paragraph on the Meta ads with the blank line before it, or nothing while there is nothing to disclose. */
    private function adsParagraph(string $locale): string
    {
        return $this->ads->disclosed() ? "\n\n".BotText::get('privacy.ads', [], $locale) : '';
    }

    /**
     * Cuts the HTML into messages of at most `$limit` visible characters, only between paragraphs (`\n\n`). A single
     * paragraph longer than the limit is truncated, which no text of the catalogue is.
     *
     * @return non-empty-list<HtmlString>
     */
    public static function split(string $html, int $limit = Html::TEXT_LIMIT): array
    {
        $messages = [];
        $current = null;

        foreach (explode("\n\n", $html) as $paragraph) {
            $joined = $current === null ? $paragraph : $current."\n\n".$paragraph;

            if (Html::length($joined) <= $limit) {
                $current = $joined;

                continue;
            }

            if ($current !== null) {
                $messages[] = $current;
            }

            $current = Html::length($paragraph) <= $limit ? $paragraph : Html::truncate($paragraph, $limit);
        }

        $messages[] = (string) $current;

        return array_map(fn (string $message): HtmlString => Html::raw($message), $messages);
    }

    /** The configuration name of the provider the gateway routes the task to. */
    private static function provider(LlmTask $task, string $default): string
    {
        $provider = $task->provider ?? Config::get($default);

        return is_string($provider) ? trim($provider) : '';
    }

    /** `brand.llm_vendor` (the name of the text task's provider), else the configuration name `$provider`. */
    private static function vendor(string $provider): string
    {
        $vendor = Config::get('brand.llm_vendor');

        return is_string($vendor) && trim($vendor) !== '' ? trim($vendor) : $provider;
    }
}
