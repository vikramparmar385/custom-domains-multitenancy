<?php

/*
 * Finds the tenant for a request that arrives on a custom domain.
 *
 * Apache sends every domain to the same application, so the Host header is the
 * only clue to whose site is being visited. Only active domains are served. A
 * domain that is unfinished, failed or removed gets a plain 404.
 */

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\Hostname;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantByHost
{
    private const CACHE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $host = Hostname::normalize($request->getHost());

        // The dashboard and platform subdomains are not custom domains.
        if (Hostname::isSameOrUnder($host, config('custom-domains.platform_domain'))) {
            return $next($request);
        }

        $tenantId = $this->tenantIdFor($host);

        abort_if($tenantId === null, 404);

        // Tenant is your application's own model. If tenants can be suspended,
        // check that here as well.
        $tenant = Tenant::query()->findOrFail($tenantId);

        // Being signed in to one tenant must not open another tenant's site.
        // This needs the session, so run this middleware after the "web" group.
        $user = $request->user();

        abort_if($user !== null && (string) $user->tenant_id !== (string) $tenantId, 403);

        // Anything later in the request can now type-hint or resolve Tenant.
        app()->instance(Tenant::class, $tenant);

        return $next($request);
    }

    /**
     * Cached because this runs on every request. TenantDomain::transitionTo()
     * clears the entry when a status changes, and the short lifetime limits the
     * damage if a request happens to store an old value at that moment.
     *
     * Unknown hosts are not cached. Anyone can send any Host header, and that
     * would let them fill the cache.
     */
    private function tenantIdFor(string $host): int|string|null
    {
        $key = TenantDomain::hostCacheKey($host);
        $tenantId = Cache::get($key);

        if ($tenantId === null) {
            $tenantId = TenantDomain::query()->active()->where('domain', $host)->value('tenant_id');

            if ($tenantId !== null) {
                Cache::put($key, $tenantId, self::CACHE_SECONDS);
            }
        }

        return $tenantId;
    }
}
