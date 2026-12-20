<?php

/*
 * Thrown when a step in the domain flow fails for a known reason.
 *
 * It answers the two questions the jobs need answered: is retrying worthwhile,
 * and what may we tell the tenant? The message is always safe to display.
 * Anything technical goes in $detail, which is only logged.
 */

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class ProvisioningFailed extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly string $detail = '',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** Time may fix it: an outage, a busy lock, a rate limit. */
    public static function temporary(string $message, string $detail = '', ?int $retryAfter = null): self
    {
        return new self($message, true, $detail, $retryAfter);
    }

    /** The same input will fail the same way, so do not retry. */
    public static function permanent(string $message, string $detail = ''): self
    {
        return new self($message, false, $detail);
    }

    /** Unexpected exceptions can contain paths or credentials, so hide them. */
    public static function messageForTenant(?Throwable $e): string
    {
        return $e instanceof self
            ? $e->getMessage()
            : 'Something went wrong on our side while setting up this domain.';
    }

    /** What belongs in the log rather than on the tenant's screen. */
    public static function detailForLog(?Throwable $e): string
    {
        return $e instanceof self && $e->detail !== ''
            ? $e->detail
            : (string) $e?->getMessage();
    }
}
