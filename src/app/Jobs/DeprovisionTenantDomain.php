<?php

/*
 * Removes everything that was created for a domain.
 *
 * The order matters. The virtual host goes first, so nothing uses the
 * certificate when it is deleted. The database row goes last, so if any step
 * fails there is still a record of what needs cleaning up. Each step also
 * succeeds when its work is already done, which makes the job safe to repeat.
 */

namespace App\Jobs;

use App\Enums\TenantDomainStatus;
use App\Exceptions\ProvisioningFailed;
use App\Models\TenantDomain;
use App\Services\Apache\VhostManager;
use App\Services\Certificates\CertbotClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeprovisionTenantDomain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** High, because waiting for provisioning to finish also uses attempts. */
    public int $tries = 50;

    public int $timeout = 180;

    /** Drops the uniqueness lock after a day if a worker never released it. */
    public int $uniqueFor = 86400;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public TenantDomain $tenantDomain)
    {
        $this->onQueue('provisioning');
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantDomain->getKey();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    /**
     * The same lock as ProvisionTenantDomain. If that job is running, wait for
     * it to finish and then remove whatever it created.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-domain:'.$this->tenantDomain->getKey()))
                ->shared()
                ->releaseAfter(30)
                ->expireAfter($this->timeout),
        ];
    }

    /** Anything thrown here makes the queue retry after the backoff. */
    public function handle(VhostManager $vhosts, CertbotClient $certbot): void
    {
        $domain = $this->tenantDomain;

        if ($domain->status !== TenantDomainStatus::Removing) {
            return;
        }

        $vhosts->exclusively(function () use ($vhosts, $domain) {
            $vhosts->remove($domain->domain);

            $test = $vhosts->configTest();

            // Removing a site cannot break the config, so this is some other
            // problem. Reloading now would fail, so leave it for a later attempt.
            if ($test->failed()) {
                throw ProvisioningFailed::temporary('Cleanup is delayed.', "Apache config is broken: {$test->output}");
            }

            $reload = $vhosts->reload();

            if ($reload->failed()) {
                throw ProvisioningFailed::temporary('Cleanup is delayed.', "Apache reload failed: {$reload->output}");
            }
        });

        $certbot->delete($domain->domain);

        $domain->delete();

        Log::info('Custom domain removed.', [
            'domain' => $domain->domain,
            'tenant_id' => $domain->tenant_id,
        ]);
    }

    /**
     * The row stays in "removing", so the domain is not served and the leftovers
     * can still be found. Removing it again in the dashboard restarts this job.
     */
    public function failed(?Throwable $e): void
    {
        $this->tenantDomain->update(['last_error' => ProvisioningFailed::messageForTenant($e)]);

        Log::critical('Custom domain cleanup failed and needs attention.', [
            'domain' => $this->tenantDomain->domain,
            'detail' => ProvisioningFailed::detailForLog($e),
        ]);
    }
}
