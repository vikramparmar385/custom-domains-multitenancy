<?php

/*
 * Renews certificates before they expire. Scheduled daily.
 *
 * Failed renewals are invisible until the day a certificate runs out. So this
 * chooses domains by expiry date, confirms what the live site is serving
 * afterwards, and returns a failing exit code if anything went wrong.
 *
 * A failed renewal does not change the domain's status. The site still works on
 * its current certificate, and tomorrow's run tries again.
 */

namespace App\Console\Commands;

use App\Exceptions\ProvisioningFailed;
use App\Models\TenantDomain;
use App\Services\Apache\VhostManager;
use App\Services\Certificates\CertbotClient;
use App\Services\Certificates\HttpsHealthCheck;
use App\Services\Dns\DnsVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RenewTenantCertificates extends Command
{
    protected $signature = 'tenant-domains:renew-certificates';

    protected $description = 'Renew certificates for custom domains that are close to expiry';

    public function handle(
        DnsVerifier $dns,
        CertbotClient $certbot,
        VhostManager $vhosts,
        HttpsHealthCheck $health,
    ): int {
        $failures = 0;

        TenantDomain::query()
            ->active()
            ->certificateExpiringWithin(config('custom-domains.certbot.renew_within_days'))
            ->eachById(function (TenantDomain $domain) use ($dns, $certbot, $vhosts, $health, &$failures) {
                // One broken domain must not stop the others from renewing.
                try {
                    $this->renew($domain, $dns, $certbot, $vhosts, $health);
                    $this->info("Checked {$domain->domain}");
                } catch (Throwable $e) {
                    $failures++;
                    $this->recordFailure($domain, $e);
                }
            });

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function renew(
        TenantDomain $domain,
        DnsVerifier $dns,
        CertbotClient $certbot,
        VhostManager $vhosts,
        HttpsHealthCheck $health,
    ): void {
        // Tenants move their DNS away without telling anyone. A request that is
        // bound to fail would still count against the CA's limits.
        $routing = $dns->verifyRouting($domain->domain);

        if (! $routing->passed) {
            throw ProvisioningFailed::temporary($routing->message);
        }

        $certbot->renew($domain->domain);

        // Apache keeps serving the old certificate until it is reloaded.
        $vhosts->exclusively(function () use ($vhosts) {
            $test = $vhosts->configTest();
            $result = $test->successful() ? $vhosts->reload() : $test;

            if ($result->failed()) {
                throw ProvisioningFailed::temporary(
                    'The renewed certificate could not be loaded.',
                    $result->output,
                );
            }
        });

        $domain->update([
            'certificate_expires_at' => $health->check($domain->domain),
            'last_error' => null,
        ]);
    }

    private function recordFailure(TenantDomain $domain, Throwable $e): void
    {
        $domain->update(['last_error' => ProvisioningFailed::messageForTenant($e)]);

        // Point an alert at this log entry. The days left show how urgent it is.
        Log::error('Custom domain certificate renewal failed.', [
            'domain' => $domain->domain,
            'days_left' => $domain->certificate_expires_at === null
                ? null
                : (int) now()->diffInDays($domain->certificate_expires_at),
            'detail' => ProvisioningFailed::detailForLog($e),
        ]);

        $this->error("Failed to renew {$domain->domain}");
    }
}
