<?php

namespace Tests\Support;

use App\Logging\RedactingFormatter;
use App\Logging\RedactSecrets;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;

/**
 * What each channel of `config/logging.php` writes (WP-70), without a write to the developer's log, a system log or the
 * network. A channel that writes to a file writes to a temporary one and the file is read. The handler of any other
 * channel is replaced by one that keeps the line, behind the channel's own processors and formatter; for Slack, which
 * builds its message from the record itself, the line is the body its handler would post.
 */
final class LeakLogChannels
{
    /** The channels of the application and the handler each must resolve to (a channel that cannot be built falls back). */
    public const array HANDLERS = [
        'stack' => 'StreamHandler',
        'single' => 'StreamHandler',
        'daily' => 'RotatingFileHandler',
        'monthly' => 'RotatingFileHandler',
        'slack' => 'SlackWebhookHandler',
        'papertrail' => 'SyslogUdpHandler',
        'stderr' => 'StreamHandler',
        'syslog' => 'SyslogHandler',
        'errorlog' => 'ErrorLogHandler',
    ];

    private const array FILES = ['stack', 'single', 'daily', 'monthly'];

    private static ?string $directory = null;

    /**
     * Points every channel at a temporary directory or a synthetic address and forgets the channels already built. Call
     * it after the last change of a configured secret: a channel reads them with its first line.
     */
    public static function isolate(): string
    {
        self::$directory ??= sys_get_temp_dir().'/homi-leak-'.Str::lower((string) Str::ulid());
        File::ensureDirectoryExists(self::$directory);

        foreach (array_keys(config('logging.channels')) as $channel) {
            if (config("logging.channels.{$channel}.path") !== null) {
                config(["logging.channels.{$channel}.path" => self::$directory."/{$channel}.log"]);
            }

            if (config("logging.channels.{$channel}.level") !== null) {
                config(["logging.channels.{$channel}.level" => 'debug']);
            }

            Log::forgetChannel($channel);
        }

        config([
            'logging.channels.stack.channels' => ['single'],
            'logging.channels.slack.url' => 'https://slack.invalid/hook',
            'logging.channels.papertrail.handler_with' => ['host' => '127.0.0.1', 'port' => 9],
            'logging.channels.papertrail.handler' => 'Monolog\Handler\SyslogUdpHandler',
            'logging.channels.stderr.formatter' => null,
        ]);

        return self::$directory;
    }

    /** Removes the temporary directory. */
    public static function clean(): void
    {
        if (self::$directory !== null) {
            File::deleteDirectory(self::$directory);
            self::$directory = null;
        }
    }

    /**
     * Everything the channel writes while the closure logs to it.
     *
     * @param  Closure(LoggerInterface): void  $log
     */
    public static function written(string $channel, Closure $log): string
    {
        $logger = Log::channel($channel);
        $monolog = $logger->getLogger();
        Assert::assertInstanceOf(Monolog::class, $monolog);
        $handler = $monolog->getHandlers()[0];
        Assert::assertSame(self::HANDLERS[$channel], class_basename($handler), "The channel {$channel} was not built as configured.");

        if (in_array($channel, self::FILES, true)) {
            Assert::assertInstanceOf(StreamHandler::class, $handler);
            Assert::assertStringStartsWith((string) self::$directory, (string) $handler->getUrl());
            $log($logger);
            $lines = file_exists((string) $handler->getUrl()) ? (string) file_get_contents((string) $handler->getUrl()) : '';
            File::delete((string) $handler->getUrl());

            return $lines;
        }

        Assert::assertInstanceOf(FormattableHandlerInterface::class, $handler);
        $kept = (new TestHandler)->setFormatter($handler->getFormatter());
        Assert::assertInstanceOf(TestHandler::class, $kept);
        $monolog->setHandlers([$kept]);

        try {
            $log($logger);
        } finally {
            $monolog->setHandlers([$handler]);
        }

        $lines = '';

        foreach ($kept->getRecords() as $record) {
            $lines .= $handler instanceof SlackWebhookHandler
                ? json_encode($handler->getSlackRecord()->getSlackData(self::processed($handler, $record)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n"
                : (is_string($record->formatted) ? $record->formatted : '');
        }

        return $lines;
    }

    /** The record as the handler's own processors leave it before the handler writes it (`AbstractProcessingHandler::handle()`). */
    private static function processed(SlackWebhookHandler $handler, LogRecord $record): LogRecord
    {
        return (fn (LogRecord $record): LogRecord => $this->processRecord($record))->call($handler, $record);
    }

    /** The class names of the redaction a built channel carries, as `[processors, formatters]`. */
    public static function redactionOf(string $channel): array
    {
        $monolog = Log::channel($channel)->getLogger();
        Assert::assertInstanceOf(Monolog::class, $monolog);

        return [
            count(array_filter($monolog->getProcessors(), fn (callable $processor): bool => $processor instanceof RedactSecrets)),
            count(array_filter($monolog->getHandlers(), fn (object $handler): bool => $handler instanceof FormattableHandlerInterface && $handler->getFormatter() instanceof RedactingFormatter)),
        ];
    }
}
