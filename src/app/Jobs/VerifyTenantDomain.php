<?php

/*
 * Checks a domain's DNS until both records are right, or gives up.
 *
 * DNS changes take anywhere from seconds to days to spread, so "not yet" is a
 * normal answer here and not an error. The job puts itself back on the queue
 * with growing delays: 73 checks over about three days.
 */

namespace App\Jobs;

use App\Enums\TenantDomainStatus;
use App\Exceptions\ProvisioningFailed;
use App\Models\TenantDomain;
use App\Services\Dns\DnsVerifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class VerifyTenantDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 73;

    public int $timeout = 60;

    /** If the domain is deleted while a check is waiting, drop the check. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public TenantDomain $tenantDomain) {}

    /**
     * Seconds before each retry. The last value repeats, so checks are frequent
     * while the tenant is probably still watching, and hourly after that.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 120, 300, 600, 1800, 3600];
    }

    public function handle(DnsVerifier $dns): void
    {
        $domain = $this->tenantDomain;

        $domain->transitionTo(TenantDomainStatus::Verifying, from: [TenantDomainStatus::Pending]);

        // The tenant may have removed the domain since the last check.
        if ($domain->status !== TenantDomainStatus::Verifying) {
            return;
        }

        // Always run both, so a tenant with two mistakes hears about both.
        $ownership = $dns->verifyOwnership($domain->domain, $domain->verification_token);
        $routing = $dns->verifyRouting($domain->domain);

        if ($ownership->passed && $routing->passed) {
            $this->startProvisioning($domain);

            return;
        }

        $problems = implode(' ', array_filter([$ownership->message, $routing->message]));
        $domain->update(['last_error' => $problems]);

        if ($this->attempts() >= $this->tries) {
            $this->fail(ProvisioningFailed::permanent($problems));

            return;
        }

        $delays = $this->backoff();
        $this->release($delays[$this->attempts() - 1] ?? end($delays));
    }

    /** Runs when the last attempt is used up or the job crashes for good. */
    public function failed(?Throwable $e): void
    {
        $this->tenantDomain->transitionTo(
            TenantDomainStatus::Failed,
            from: [TenantDomainStatus::Pending, TenantDomainStatus::Verifying],
            attributes: ['last_error' => ProvisioningFailed::messageForTenant($e)],
        );
    }

    /**
     * Save the result and queue the next job in one transaction. Otherwise a
     * crash between the two would leave a verified domain that never moves on.
     */
    private function startProvisioning(TenantDomain $domain): void
    {
        DB::transaction(function () use ($domain) {
            $verified = $domain->transitionTo(
                TenantDomainStatus::Verified,
                from: [TenantDomainStatus::Verifying],
                attributes: ['verified_at' => now(), 'last_error' => null],
            );

            if ($verified) {
                ProvisionTenantDomain::dispatch($domain);
            }
        });
    }
}
