<?php

namespace App\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * The channel's own formatter with `RedactSecrets` over the text it writes (WP-70): an exception in the context becomes
 * text only here, with its message, its previous exceptions and its trace. The form of a line does not change, since
 * `homi-metrics` counts the lines by it.
 */
final readonly class RedactingFormatter implements FormatterInterface
{
    public function __construct(private FormatterInterface $formatter, private RedactSecrets $redact) {}

    public function format(LogRecord $record): mixed
    {
        return $this->clean($this->formatter->format($record));
    }

    public function formatBatch(array $records): mixed
    {
        return $this->clean($this->formatter->formatBatch($records));
    }

    private function clean(#[\SensitiveParameter] mixed $formatted): mixed
    {
        return is_string($formatted) ? $this->redact->text($formatted) : $formatted;
    }
}
