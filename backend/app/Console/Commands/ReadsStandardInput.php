<?php

namespace App\Console\Commands;

use Symfony\Component\Console\Input\StreamableInputInterface;

/**
 * The `--stdin` of the operators' commands: a phone number or a Telegram id is read from standard input and never from
 * an argument, so it lands neither in the shell history nor in the process list nor in Telescope's command entries.
 */
trait ReadsStandardInput
{
    /** The first line of standard input, trimmed. */
    private function lineOfStdin(): string
    {
        return trim((string) fgets($this->stdin()));
    }

    /** Whether somebody types at standard input, so that a question after the first line can be answered. */
    private function stdinIsTerminal(): bool
    {
        return stream_isatty($this->stdin());
    }

    /**
     * The input's own stream when one is set (a test feeds it through `setStream()`), else the process's standard input.
     *
     * @return resource
     */
    private function stdin(): mixed
    {
        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;

        return is_resource($stream) ? $stream : STDIN;
    }
}
