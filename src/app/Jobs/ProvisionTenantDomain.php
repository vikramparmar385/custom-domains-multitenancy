<?php

/*
 * Takes a verified domain all the way to live. The centre of the whole flow.
 *
 *   1. Write the virtual host, test the config, reload Apache
 *   2. Request the certificate
 *   3. Reload Apache again, which switches HTTPS on
 *   4. Check the live site over HTTPS
 *   5. Mark the domain active
 *
 * Retrying is safe because each attempt starts from a clean slate and undoes
 * its own Apache changes if it fails. No attempt depends on what an earlier one
 * left behind.
 *
 * The certificate is the one thing kept between attempts. It does nothing
 * without a virtual host, and requesting it again would use up CA quota. It is
 * deleted if the job gives up for good, so nothing is left over at the end.
 */

namespace App\Jobs;

use App\Enums\TenantDomainStatus;
use App\Exceptions\ProvisioningFailed;
use App\Models\TenantDomain;
use App\Services\Apache\VhostManager;
use App\Services\Certificates\CertbotClient;
use App\Services\Certificates\HttpsHealthCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProvisionTenantDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Longer than the slowest realistic run. The queue connection's retry_after
     * must be longer still, for example 480, or a second worker could pick the
     * job up while the first is busy. Laravel's default of 90 is too short.
     */
    public int $timeout = 420;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public TenantDomain $tenantDomain)
    {
        // A separate queue, so its worker can run as the one system user that
        // is allowed to change Apache.
        $this->onQueue('provisioning');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    /**
     * Provisioning and removal share this lock, so they never work on the same
     * domain at once. A duplicate of this job is dropped, not requeued. The lock
     * expires with the timeout, so a killed worker does not block the retry.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-domain:'.$this->tenantDomain->getKey()))
                ->shared()
                ->dontRelease()
                ->expireAfter($this->timeout),
        ];
    }

    public function handle(VhostManager $vhosts, CertbotClient $certbot, HttpsHealthCheck $health): void
    {
        $domain = $this->tenantDomain;

        $domain->transitionTo(TenantDomainStatus::Provisioning, from: [TenantDomainStatus::Verified]);

        // Already finished, or removed by the tenant in the meantime.
        if ($domain->status !== TenantDomainStatus::Provisioning) {
            return;
        }

        try {
            $this->installVirtualHost($vhosts, $domain->domain);
            $certbot->issue($domain->domain);
            $this->switchOnHttps($vhosts);
            $expiresAt = $health->check($domain->domain);
        } catch (Throwable $e) {
            $this->undoVirtualHost($vhosts, $domain->domain);
            $this->retryOrGiveUp($domain, $e);

            return;
        }

        // If the tenant removed the domain while we were working, this changes
        // nothing. DeprovisionTenantDomain is waiting for our lock and cleans up.
        $domain->transitionTo(
            TenantDomainStatus::Active,
            from: [TenantDomainStatus::Provisioning],
            attributes: ['certificate_expires_at' => $expiresAt, 'last_error' => null],
        );
    }

    /**
     * Runs once, after the last attempt. It cleans up again because a worker
     * that was killed never reached the catch block in handle().
     */
    public function failed(?Throwable $e): void
    {
        $domain = $this->tenantDomain->refresh();
        $unfinished = [TenantDomainStatus::Verified, TenantDomainStatus::Provisioning];

        // Never tear down a domain that is live or already being removed.
        if (! in_array($domain->status, $unfinished, true)) {
            return;
        }

        $this->undoVirtualHost(app(VhostManager::class), $domain->domain);

        // Remove the certificate too. rescue() reports an error and carries on,
        // because the tenant must see the failure even if cleanup has problems.
        rescue(fn () => app(CertbotClient::class)->delete($domain->domain));

        $domain->transitionTo(
            TenantDomainStatus::Failed,
            from: $unfinished,
            attributes: ['last_error' => ProvisioningFailed::messageForTenant($e)],
        );

        Log::error('Custom domain provisioning failed.', [
            'domain' => $domain->domain,
            'detail' => ProvisioningFailed::detailForLog($e),
        ]);
    }

    /** Step 1. Visitors to other domains are unaffected if this fails. */
    private function installVirtualHost(VhostManager $vhosts, string $domain): void
    {
        $vhosts->exclusively(function () use ($vhosts, $domain) {
            // Clear anything a killed attempt left, then make sure the config is
            // healthy before we touch it. Otherwise we would blame this domain
            // for a problem that was already there.
            $vhosts->remove($domain);

            $before = $vhosts->configTest();

            if ($before->failed()) {
                throw ProvisioningFailed::temporary(
                    'Something is wrong on our side. We will try again shortly.',
                    "Apache config was already broken: {$before->output}",
                );
            }

            $vhosts->write($domain);

            $after = $vhosts->configTest();

            if ($after->failed()) {
                // Discard the file before releasing the lock, so the next worker
                // never sees it. Apache has not been reloaded, so the live
                // server is untouched.
                $vhosts->remove($domain);

                throw ProvisioningFailed::permanent(
                    'Something went wrong on our side while setting up this domain.',
                    "Apache rejected the new config: {$after->output}",
                );
            }

            $this->reload($vhosts);
        });
    }

    /**
     * Step 3. The file does not change. Now that the certificate exists, its
     * IfFile blocks apply, so test again before loading them.
     */
    private function switchOnHttps(VhostManager $vhosts): void
    {
        $vhosts->exclusively(function () use ($vhosts) {
            $test = $vhosts->configTest();

            if ($test->failed()) {
                throw ProvisioningFailed::temporary(
                    'Something went wrong on our side while switching on HTTPS.',
                    "Apache rejected the HTTPS config: {$test->output}",
                );
            }

            $this->reload($vhosts);
        });
    }

    private function reload(VhostManager $vhosts): void
    {
        $result = $vhosts->reload();

        if ($result->failed()) {
            throw ProvisioningFailed::temporary(
                'Something went wrong on our side while updating the web server.',
                "Apache reload failed: {$result->output}",
            );
        }
    }

    /**
     * Put Apache back as it was. Errors are reported but not thrown, so they
     * cannot hide the original reason for the failure.
     */
    private function undoVirtualHost(VhostManager $vhosts, string $domain): void
    {
        rescue(fn () => $vhosts->exclusively(function () use ($vhosts, $domain) {
            $vhosts->remove($domain);

            if ($vhosts->configTest()->successful()) {
                $this->reload($vhosts);
            }
        }));
    }

    private function retryOrGiveUp(TenantDomain $domain, Throwable $e): void
    {
        $domain->update(['last_error' => ProvisioningFailed::messageForTenant($e)]);

        $isPermanent = $e instanceof ProvisioningFailed && ! $e->retryable;

        if ($isPermanent || $this->attempts() >= $this->tries) {
            $this->fail($e);

            return;
        }

        Log::warning('Custom domain provisioning will be retried.', [
            'domain' => $domain->domain,
            'attempt' => $this->attempts(),
            'detail' => ProvisioningFailed::detailForLog($e),
        ]);

        $requestedDelay = $e instanceof ProvisioningFailed ? $e->retryAfter : null;

        $this->release($requestedDelay ?? $this->backoff()[$this->attempts() - 1]);
    }
}
