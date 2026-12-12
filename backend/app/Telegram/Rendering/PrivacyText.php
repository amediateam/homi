<?php

namespace App\Telegram\Rendering;

use App\Features\LlmVoiceQueries;
use App\Services\Parsing\LlmGateway;
use App\Services\Parsing\LlmTask;
use App\Services\Parsing\QueryParser;
use App\Support\Brand;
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
 * `:llm` is `brand.llm_vendor`, or, while that is blank, the configuration name of the provider the gateway routes the
 * task to (`ai.default` for the text task, `ai.default_for_transcription` for the voice task). The text is sent as
 * several messages when it is longer than Telegram's 4 096 characters, cut only between paragraphs (`split()`).
 */
final readonly class PrivacyText
{
    public function __construct(private LlmGateway $gateway) {}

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
            'privacy_url' => Brand::privacyUrl() ?? Brand::site(),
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

        if ($text) {
            $sentences[] = BotText::get('privacy.llm', ['llm' => $this->vendor('ai.default', QueryParser::task())], $locale);
        }

        if ($voice) {
            $sentences[] = BotText::get('privacy.llm_voice', ['llm' => $this->vendor('ai.default_for_transcription', LlmTask::voice())], $locale);
        }

        return Html::raw(implode(' ', $sentences));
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

    /** `brand.llm_vendor`, else the configuration name of the task's provider. */
    private function vendor(string $default, LlmTask $task): string
    {
        $vendor = Config::get('brand.llm_vendor');

        if (is_string($vendor) && trim($vendor) !== '') {
            return trim($vendor);
        }

        $provider = $task->provider ?? Config::get($default);

        return is_string($provider) ? trim($provider) : '';
    }
}
