<?php

/*
 * The outcome of one DNS check.
 *
 * A plain true or false could not tell the tenant which record is wrong. This
 * carries a message they can act on, plus the values we actually saw.
 */

namespace App\Services\Dns;

final readonly class DnsCheckResult
{
    /** @param  list<string>  $found */
    private function __construct(
        public bool $passed,
        public string $message,
        public array $found,
    ) {}

    /** @param  list<string>  $found */
    public static function pass(array $found): self
    {
        return new self(true, '', $found);
    }

    /** @param  list<string>  $found */
    public static function fail(string $message, array $found = []): self
    {
        return new self(false, $message, $found);
    }
}
