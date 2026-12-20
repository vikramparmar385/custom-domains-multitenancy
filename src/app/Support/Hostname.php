<?php

/*
 * The single definition of an acceptable hostname.
 *
 * A tenant's domain ends up in a file name, an Apache config and a command
 * line. The form request, VhostManager and CommandRunner all check it here, so
 * each stays safe even if it is called from somewhere unexpected.
 */

namespace App\Support;

final class Hostname
{
    /**
     * Lowercase labels of letters, digits and hyphens, separated by dots. The
     * last label starts with a letter, which rules out IP addresses.
     */
    private const PATTERN = '/\A(?=.{4,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z/';

    public static function isValid(string $host): bool
    {
        return preg_match(self::PATTERN, $host) === 1;
    }

    /**
     * Tidies harmless differences only. A protocol or path is left in place so
     * that validation can reject it instead of guessing what was meant.
     */
    public static function normalize(string $host): string
    {
        $host = rtrim(trim($host), '.');

        // Store international names in the ASCII form that DNS uses.
        if (preg_match('/[^\x00-\x7F]/', $host) === 1) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }

        return strtolower($host);
    }

    /**
     * True for the parent itself and for anything below it. The leading dot
     * matters: notplatform.example is unrelated to platform.example.
     */
    public static function isSameOrUnder(string $host, string $parent): bool
    {
        return $host === $parent || str_ends_with($host, '.'.$parent);
    }
}
