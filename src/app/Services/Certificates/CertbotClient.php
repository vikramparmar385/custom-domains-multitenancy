<?php

/*
 * Issues, renews and deletes certificates with certbot.
 *
 * Certbot's exit code says that something failed, but not what. This class
 * reads the output and decides whether waiting might help, so the jobs do not
 * have to.
 */

namespace App\Services\Certificates;

use App\Exceptions\ProvisioningFailed;
use App\Services\Shell\CommandResult;
use App\Services\Shell\CommandRunner;
use Illuminate\Support\Str;

class CertbotClient
{
    /** Seconds to wait after the CA tells us to slow down. */
    private const RATE_LIMIT_DELAY = 3600;

    public function __construct(private readonly CommandRunner $commands) {}

    /**
     * Get a certificate using the HTTP challenge. Safe to repeat: certbot keeps
     * a certificate that is still valid, so a retry does not spend CA quota.
     */
    public function issue(string $domain): void
    {
        $result = $this->commands->run('certbot.issue', [
            'domain' => $domain,
            'webroot' => config('custom-domains.certbot.webroot'),
            'server' => config('custom-domains.certbot.server'),
            'email' => config('custom-domains.certbot.email'),
            'base_path' => config('custom-domains.certbot.base_path'),
        ]);

        $this->throwIfFailed($result);
    }

    /** Certbot does nothing, successfully, if the certificate is not due yet. */
    public function renew(string $domain): void
    {
        $this->throwIfFailed($this->commands->run('certbot.renew', $this->named($domain)));
    }

    /** Deleting a certificate that does not exist counts as success. */
    public function delete(string $domain): void
    {
        $result = $this->commands->run('certbot.delete', $this->named($domain));

        if (Str::contains($result->output, 'No certificate found with name', ignoreCase: true)) {
            return;
        }

        $this->throwIfFailed($result);
    }

    /** @return array<string, string> */
    private function named(string $domain): array
    {
        return [
            'domain' => $domain,
            'base_path' => config('custom-domains.certbot.base_path'),
        ];
    }

    private function throwIfFailed(CommandResult $result): void
    {
        if ($result->successful()) {
            return;
        }

        // Check rate limits first. "Too many failed authorizations" mentions
        // both problems, and waiting is the right answer to that one.
        if (Str::contains($result->output, ['rateLimited', 'too many'], ignoreCase: true)) {
            throw ProvisioningFailed::temporary(
                'The certificate service is limiting requests. We will try again later.',
                $result->output,
                self::RATE_LIMIT_DELAY,
            );
        }

        if (Str::contains($result->output, 'CAA')) {
            throw ProvisioningFailed::permanent(
                'A CAA record on this domain may be blocking our certificate provider. Update or remove it, then try again.',
                $result->output,
            );
        }

        if (Str::contains($result->output, ['Some challenges have failed', 'unauthorized'], ignoreCase: true)) {
            throw ProvisioningFailed::permanent(
                'The certificate service could not reach this domain on our server. Check its DNS records, then try again.',
                $result->output,
            );
        }

        throw ProvisioningFailed::temporary(
            'The certificate service is not available right now.',
            $result->output,
        );
    }
}
