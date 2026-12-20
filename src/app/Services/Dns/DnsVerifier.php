<?php

/*
 * Checks the two DNS facts that must be true before provisioning.
 *
 *   Ownership: a TXT record contains this claim's verification token.
 *   Routing:   the domain leads to our server.
 *
 * Routing alone is not enough. Every tenant is given the same address, so it
 * shows that traffic will arrive but not which tenant controls the domain.
 */

namespace App\Services\Dns;

class DnsVerifier
{
    private const TXT_PREFIX = '_domain-verify.';

    public function verifyOwnership(string $domain, string $token): DnsCheckResult
    {
        $name = self::TXT_PREFIX.$domain;
        $records = $this->lookup($name, DNS_TXT);

        if ($records === null) {
            return $this->lookupFailed($name);
        }

        $found = array_column($records, 'txt');

        if ($found === []) {
            return DnsCheckResult::fail("We cannot see a TXT record at {$name} yet. New records can take a few hours to appear.");
        }

        // Other TXT records at the same name are allowed. One exact match is enough.
        return in_array($token, array_map('trim', $found), true)
            ? DnsCheckResult::pass($found)
            : DnsCheckResult::fail("The TXT record at {$name} does not contain the expected value.", $found);
    }

    public function verifyRouting(string $domain): DnsCheckResult
    {
        $cname = $this->lookup($domain, DNS_CNAME);
        $ipv4 = $this->lookup($domain, DNS_A);
        $ipv6 = $this->lookup($domain, DNS_AAAA);

        if ($cname === null || $ipv4 === null || $ipv6 === null) {
            return $this->lookupFailed($domain);
        }

        // A CNAME to our ingress host is right whatever addresses sit behind it.
        $aliases = array_map(
            fn (string $target) => strtolower(rtrim($target, '.')),
            array_column($cname, 'target'),
        );

        if (in_array(config('custom-domains.ingress_host'), $aliases, true)) {
            return DnsCheckResult::pass($aliases);
        }

        $found = [...array_column($ipv4, 'ip'), ...array_column($ipv6, 'ipv6')];

        if ($found === []) {
            return DnsCheckResult::fail("{$domain} does not point anywhere yet. New records can take a few hours to appear.");
        }

        // Every address must be ours. One leftover A or AAAA record would send
        // some visitors, and possibly the certificate check, to another server.
        // inet_pton() compares IPv6 addresses however they are written.
        $ours = array_map('inet_pton', config('custom-domains.ingress_ips'));
        $strangers = array_filter($found, fn (string $ip) => ! in_array(inet_pton($ip), $ours, true));

        return $strangers === []
            ? DnsCheckResult::pass($found)
            : DnsCheckResult::fail(sprintf(
                '%s points to %s. It should point only to %s.',
                $domain,
                implode(', ', $strangers),
                implode(' or ', config('custom-domains.ingress_ips')),
            ), $found);
    }

    /**
     * The records to show in the dashboard: the TXT record, plus whichever
     * routing record suits the domain.
     *
     * @return array{ownership: array<string, string>, routing_options: list<array<string, string>>}
     */
    public function requiredRecords(string $domain, string $token): array
    {
        $routing = [[
            'type' => 'CNAME',
            'name' => $domain,
            'value' => config('custom-domains.ingress_host'),
            'use_when' => 'The domain is a subdomain',
        ]];

        foreach (config('custom-domains.ingress_ips') as $ip) {
            $routing[] = [
                'type' => str_contains($ip, ':') ? 'AAAA' : 'A',
                'name' => $domain,
                'value' => $ip,
                'use_when' => 'The domain is a root domain, where a CNAME is not allowed',
            ];
        }

        return [
            'ownership' => ['type' => 'TXT', 'name' => self::TXT_PREFIX.$domain, 'value' => $token],
            'routing_options' => $routing,
        ];
    }

    /**
     * An empty list means "no such record". Null means the lookup itself broke,
     * which says nothing about the tenant's setup, so the two stay separate.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function lookup(string $name, int $type): ?array
    {
        // dns_get_record() emits a warning as well as returning false.
        $records = @dns_get_record($name, $type);

        return $records === false ? null : $records;
    }

    private function lookupFailed(string $name): DnsCheckResult
    {
        return DnsCheckResult::fail("We could not look up {$name} just now. We will try again.");
    }
}
