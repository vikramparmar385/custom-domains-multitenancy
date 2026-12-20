<?php

/*
 * The only part of the flow a tenant talks to directly.
 *
 * Each action records what the tenant wants, queues the work and returns at
 * once. DNS, Apache and the certificate authority are far too slow and
 * unpredictable to wait for inside a web request.
 */

namespace App\Http\Controllers;

use App\Enums\TenantDomainStatus;
use App\Http\Requests\StoreTenantDomainRequest;
use App\Jobs\DeprovisionTenantDomain;
use App\Jobs\VerifyTenantDomain;
use App\Models\TenantDomain;
use App\Services\Dns\DnsVerifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantDomainController extends Controller
{
    public function __construct(private readonly DnsVerifier $dns) {}

    /**
     * Claim a domain, or start again with one of our own that failed.
     *
     * Submitting the same domain twice is harmless: the existing record is
     * returned, and a second check is not queued while one is in progress.
     */
    public function store(StoreTenantDomainRequest $request): JsonResponse
    {
        $name = $request->validated('domain');
        $tenantId = $request->user()->tenant_id;

        try {
            // With the database queue, the row and its job commit together, so a
            // domain can never be saved without the check that moves it forward.
            // With any other queue driver, add ->afterCommit() to the dispatch.
            $tenantDomain = DB::transaction(function () use ($name, $tenantId) {
                TenantDomain::query()
                    ->where('domain', $name)
                    ->where('tenant_id', '!=', $tenantId)
                    ->abandoned()
                    ->delete();

                $tenantDomain = TenantDomain::query()->firstOrCreate(
                    ['domain' => $name, 'tenant_id' => $tenantId],
                    ['status' => TenantDomainStatus::Pending, 'verification_token' => Str::random(40)],
                );

                // The token stays the same on a retry, so a TXT record that is
                // already in place keeps working.
                $shouldVerify = $tenantDomain->wasRecentlyCreated || $tenantDomain->transitionTo(
                    TenantDomainStatus::Pending,
                    from: [TenantDomainStatus::Failed],
                    attributes: ['verified_at' => null, 'last_error' => null],
                );

                if ($shouldVerify) {
                    VerifyTenantDomain::dispatch($tenantDomain);
                }

                return $tenantDomain;
            });
        } catch (UniqueConstraintViolationException) {
            // Another tenant submitted it between our validation and insert.
            throw ValidationException::withMessages([
                'domain' => 'This domain cannot be added. Contact support if you own it.',
            ]);
        }

        return response()->json($this->present($tenantDomain), 202);
    }

    /** Polled by the dashboard until the status is active or failed. */
    public function show(Request $request, int $tenantDomain): JsonResponse
    {
        return response()->json($this->present($this->findForUser($request, $tenantDomain)));
    }

    /** Stops serving the domain immediately and cleans up in the background. */
    public function destroy(Request $request, int $tenantDomain): JsonResponse
    {
        $domain = $this->findForUser($request, $tenantDomain);

        $domain->transitionTo(TenantDomainStatus::Removing, from: [
            TenantDomainStatus::Pending,
            TenantDomainStatus::Verifying,
            TenantDomainStatus::Verified,
            TenantDomainStatus::Provisioning,
            TenantDomainStatus::Active,
            TenantDomainStatus::Failed,
        ]);

        // Dispatched even if it was already being removed, so asking again
        // restarts a cleanup that gave up. The job itself is unique per domain.
        DeprovisionTenantDomain::dispatch($domain);

        return response()->json($this->present($domain), 202);
    }

    /**
     * Search within the user's tenant, so another tenant's ID is simply not
     * found, then confirm that this user may manage domains at all.
     */
    private function findForUser(Request $request, int $id): TenantDomain
    {
        $tenantDomain = TenantDomain::query()
            ->forTenant($request->user()->tenant_id)
            ->findOrFail($id);

        Gate::authorize('manage', $tenantDomain);

        return $tenantDomain;
    }

    /** @return array<string, mixed> */
    private function present(TenantDomain $tenantDomain): array
    {
        return [
            'id' => $tenantDomain->getKey(),
            'domain' => $tenantDomain->domain,
            'status' => $tenantDomain->status->value,
            'last_error' => $tenantDomain->last_error,
            'verified_at' => $tenantDomain->verified_at?->toIso8601String(),
            'certificate_expires_at' => $tenantDomain->certificate_expires_at?->toIso8601String(),
            'dns_records' => $this->dns->requiredRecords(
                $tenantDomain->domain,
                $tenantDomain->verification_token,
            ),
        ];
    }
}
