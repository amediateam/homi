<?php

namespace App\Telegram\Rendering;

/**
 * The one place that names the fields of a Bot API rich message (WP-66; `sendRichMessage` since Bot API 10.1, its
 * `blocks` since 10.2). Every text is plain: `blocks` are typed, so nothing here is HTML and nothing is escaped.
 *
 * - The flags of a table are of the type `True`: sent as `true` or left out, never `false`.
 * - A table cell always carries `align` and `valign`, which the documentation does not mark optional.
 * - `skip_entity_detection` keeps numbers and names of an author's text from turning into links.
 *
 * @phpstan-type RichText string|array<array-key, mixed>
 * @phpstan-type Block array<string, mixed>
 * @phpstan-type RichMessage array{blocks: list<array<string, mixed>>, skip_entity_detection: true}
 */
final class RichBlocks
{
    /**
     * @param  list<Block>  $blocks
     * @return RichMessage
     */
    public static function message(array $blocks): array
    {
        return ['blocks' => $blocks, 'skip_entity_detection' => true];
    }

    /**
     * The photos as one block: a slideshow, a plain photo for a single one, nothing for none.
     *
     * @param  list<string>  $media  a `file_id`, an address or `attach://<name>` each
     * @return list<Block>
     */
    public static function photos(array $media): array
    {
        $photos = array_map(static fn (string $item): array => ['type' => 'photo', 'photo' => ['type' => 'photo', 'media' => $item]], $media);

        return count($photos) > 1 ? [['type' => 'slideshow', 'blocks' => $photos]] : $photos;
    }

    /** @return Block */
    public static function heading(string $text): array
    {
        return ['type' => 'heading', 'text' => $text, 'size' => 2];
    }

    /**
     * @param  RichText  $text
     * @return Block
     */
    public static function paragraph(string|array $text): array
    {
        return ['type' => 'paragraph', 'text' => $text];
    }

    /** @return array{type: 'bold', text: string} */
    public static function bold(string $text): array
    {
        return ['type' => 'bold', 'text' => $text];
    }

    /** @return array{type: 'italic', text: string} */
    public static function italic(string $text): array
    {
        return ['type' => 'italic', 'text' => $text];
    }

    /**
     * A bordered table of names (bold) and values.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     * @return Block
     */
    public static function table(array $rows): array
    {
        $cell = static fn (string|array $text): array => ['text' => $text, 'align' => 'left', 'valign' => 'middle'];

        return [
            'type' => 'table',
            'cells' => array_map(static fn (array $row): array => [$cell(self::bold($row[0])), $cell($row[1])], $rows),
            'is_bordered' => true,
        ];
    }

    /**
     * A block that opens on a tap.
     *
     * @param  list<Block>  $blocks
     * @return Block
     */
    public static function details(string $summary, array $blocks): array
    {
        return ['type' => 'details', 'summary' => $summary, 'blocks' => $blocks];
    }

    /**
     * The plain texts of the top-level paragraphs of a `RichMessage` Telegram gave.
     *
     * @param  array<array-key, mixed>  $rich
     * @return list<string>
     */
    public static function paragraphs(array $rich): array
    {
        $found = [];

        foreach (is_array($rich['blocks'] ?? null) ? $rich['blocks'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'paragraph') {
                $found[] = self::plain($block['text'] ?? null);
            }
        }

        return $found;
    }

    /** The text of a `RichText` without its formatting: a string, a list of them, or an object with a `text`. */
    private static function plain(mixed $text): string
    {
        return match (true) {
            is_string($text) => $text,
            ! is_array($text) => '',
            array_is_list($text) => implode('', array_map(self::plain(...), $text)),
            default => self::plain($text['text'] ?? null),
        };
    }

    /**
     * The sizes (`PhotoSize`) of each photo of a sent rich message, in the order of its blocks: a photo block or the
     * photo blocks of a slideshow.
     *
     * @param  array<array-key, mixed>  $message  the Message Telegram answered
     * @return list<array<array-key, mixed>>
     */
    public static function photoSizes(array $message): array
    {
        $rich = $message['rich_message'] ?? null;
        $blocks = is_array($rich) && is_array($rich['blocks'] ?? null) ? $rich['blocks'] : [];
        $found = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            $photos = ($block['type'] ?? null) === 'slideshow' && is_array($block['blocks'] ?? null) ? $block['blocks'] : [$block];

            foreach ($photos as $photo) {
                if (is_array($photo) && ($photo['type'] ?? null) === 'photo' && is_array($photo['photo'] ?? null)) {
                    $found[] = $photo['photo'];
                }
            }
        }

        return $found;
    }
}
