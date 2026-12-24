<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;

/**
 * The `tap` of every log channel (`config/logging.php`, WP-70): pushes `RedactSecrets` and wraps the formatter of each
 * handler in `RedactingFormatter`. A tap, because only the `monolog` driver reads a channel's `processors`. The `stack`
 * channel shares the handlers and processors of its channels, so what already carries the redaction is left alone.
 *
 * Slack's handler writes the context as attachments with a formatter of its own, so it also gets the redaction as a
 * processor of the handler, over the normalised record.
 */
final readonly class AddRedaction
{
    public function __construct(private RedactSecrets $redact) {}

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof Monolog) {
            return;
        }

        if (array_filter($monolog->getProcessors(), fn (callable $processor): bool => $processor instanceof RedactSecrets) === []) {
            $monolog->pushProcessor($this->redact);
        }

        foreach ($monolog->getHandlers() as $handler) {
            if (! $handler instanceof FormattableHandlerInterface || $handler->getFormatter() instanceof RedactingFormatter) {
                continue;
            }

            $handler->setFormatter(new RedactingFormatter($handler->getFormatter(), $this->redact));

            if ($handler instanceof SlackWebhookHandler) {
                $handler->pushProcessor(fn (LogRecord $record): LogRecord => $this->redact->normalised($record));
            }
        }
    }
}
