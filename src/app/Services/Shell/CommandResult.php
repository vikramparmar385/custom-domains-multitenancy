<?php

/*
 * What came back from a command: its exit code and everything it printed.
 *
 * Returned instead of throwing, because for a config test a failure is an
 * answer, not an exception.
 */

namespace App\Services\Shell;

final readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }
}
