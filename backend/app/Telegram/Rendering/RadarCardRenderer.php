<?php

namespace App\Telegram\Rendering;

use App\Enums\Radar\HideRuleKind;
use App\Enums\RadarMode;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Services\Telegram\WizardReference;
use Illuminate\Support\HtmlString;

/**
 * The text of a radar card (WP-55, TXT-BOT-060, `tb:698–708`): the title (`RadarTitle`), one status line
 * (BR-BOT-066: paused wins over digest, else active), a blank line, the summary rows of WP-54 (with the extra-filters
 * line for a radar made in the Mini App) and, when the radar has hide rules, `🙈 скрыто: <@канал · район>`.
 *
 * The rules are named without their secrets: a channel as `@name`, a district by its reference name (its code when the
 * reference no longer has it), and an author rule only as `subs.card.hidden_author` — its target is an author key
 * (personal data) and never leaves the server. A reference that is down leaves the summary rows out and names
 * districts by code, so a card is always drawn and a press's replies keep their shape.
 */
final class RadarCardRenderer
{
    /** @param  iterable<RadarHideRule>  $rules  the radar's rules, oldest first */
    public static function text(Radar $radar, iterable $rules, string $locale, WizardReference $reference): HtmlString
    {
        $lines = [...self::rows($radar, $locale, $reference)];
        $hidden = self::hidden($radar, $rules, $locale, $reference);

        if ($hidden !== null) {
            $lines[] = $hidden;
        }

        $head = Html::escape(RadarTitle::of($radar, $locale))."\n".self::status($radar, $locale);

        return Html::raw($lines === [] ? $head : $head."\n\n".implode("\n", $lines));
    }

    /** The status line (BR-BOT-066), catalogue HTML: paused wins over digest. */
    public static function status(Radar $radar, string $locale): string
    {
        return BotText::get(self::statusKey($radar), [], $locale);
    }

    /** The catalogue key of the status line (BR-BOT-066). */
    public static function statusKey(Radar $radar): string
    {
        return match (true) {
            ! $radar->active => 'subs.card.status_paused',
            $radar->mode === RadarMode::Digest => 'subs.card.status_digest',
            default => 'subs.card.status_active',
        };
    }

    /**
     * The summary rows of WP-54, or none while the reference is down.
     *
     * @return list<string>
     */
    public static function rows(Radar $radar, string $locale, WizardReference $reference): array
    {
        try {
            return RadarSummaryRenderer::rows($radar->searchFilters(), $locale, $reference);
        } catch (SourceUnavailable) {
            return [];
        }
    }

    /** @param  iterable<RadarHideRule>  $rules */
    private static function hidden(Radar $radar, iterable $rules, string $locale, WizardReference $reference): ?string
    {
        $names = [];

        foreach ($rules as $rule) {
            $names[] = self::ruleName($radar, $rule, $locale, $reference);
        }

        $names = array_values(array_unique($names));

        return $names === [] ? null : BotText::get('subs.card.hidden', ['rules' => implode(' · ', $names)], $locale);
    }

    /**
     * A hide rule as the card and DEV-033's rule list name it, plain text: `@channel`, the district's reference name
     * (its code while the reference is down or no longer has it), or `subs.card.hidden_author` — never an author key.
     */
    public static function ruleName(Radar $radar, RadarHideRule $rule, string $locale, WizardReference $reference): string
    {
        return match ($rule->kind) {
            HideRuleKind::Channel => '@'.$rule->target,
            HideRuleKind::District => self::district($radar->city, $rule->target, $reference),
            HideRuleKind::Author => BotText::plain('subs.card.hidden_author', [], $locale),
        };
    }

    private static function district(string $city, string $code, WizardReference $reference): string
    {
        try {
            foreach ($reference->districts($city) as $district) {
                if ($district->code === $code) {
                    return $district->name;
                }
            }
        } catch (SourceUnavailable) {
            return $code;
        }

        return $code;
    }
}
