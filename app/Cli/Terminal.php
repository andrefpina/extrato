<?php

namespace App\Cli;

/**
 * Whether someone is at a terminal to answer a prompt. Resolved from the
 * container, so tests can bind one that is or is not there.
 */
class Terminal
{
    public function isInteractive(): bool
    {
        return stream_isatty(STDIN);
    }
}
