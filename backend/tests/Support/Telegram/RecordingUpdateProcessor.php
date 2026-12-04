<?php

namespace Tests\Support\Telegram;

use App\Models\TelegramUpdate;
use App\Telegram\Updates\UpdateProcessor;
use RuntimeException;
use Throwable;

/**
 * An `UpdateProcessor` for the ledger's tests (WP-50): records every update it is given, in order, and throws on the
 * next `$failures` calls of `process()`; `failed()` records its call and throws when `$failedThrows` is set.
 */
final class RecordingUpdateProcessor implements UpdateProcessor
{
    /** @var list<array<array-key, mixed>> */
    public array $processed = [];

    /** @var list<array{update: array<array-key, mixed>, exception: Throwable}> */
    public array $failedCalls = [];

    public function __construct(public int $failures = 0, public bool $failedThrows = false, public string $message = 'The synthetic handler failed.') {}

    public function process(array $update, TelegramUpdate $row): void
    {
        $this->processed[] = $update;

        if ($this->failures > 0) {
            $this->failures--;

            throw new RuntimeException($this->message);
        }
    }

    public function failed(array $update, TelegramUpdate $row, Throwable $e): void
    {
        $this->failedCalls[] = ['update' => $update, 'exception' => $e];

        if ($this->failedThrows) {
            throw new RuntimeException('The synthetic failure notice failed too.');
        }
    }

    /** @return list<int> the `update_id`s processed, in order */
    public function updateIds(): array
    {
        return array_map(fn (array $update): int => (int) $update['update_id'], $this->processed);
    }
}
