<?php

/*
 * The routes this feature adds. Merge them into your own routes/web.php.
 */

use App\Http\Controllers\TenantDomainController;
use App\Http\Middleware\ResolveTenantByHost;
use App\Models\Tenant;
use App\Services\Certificates\HttpsHealthCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Called during provisioning, before the domain is active, so it must stay
// outside ResolveTenantByHost.
Route::get(HttpsHealthCheck::PATH, fn (Request $request) => response(
    HttpsHealthCheck::signature($request->getHost()),
    200,
    ['Content-Type' => 'text/plain'],
))->middleware('throttle:60,1');

// The tenant's dashboard, available only on the platform's own host.
Route::domain(config('custom-domains.platform_host'))
    ->middleware(['auth', 'throttle:60,1'])
    ->group(function () {
        Route::post('/tenant-domains', [TenantDomainController::class, 'store']);
        Route::get('/tenant-domains/{tenantDomain}', [TenantDomainController::class, 'show'])->whereNumber('tenantDomain');
        Route::delete('/tenant-domains/{tenantDomain}', [TenantDomainController::class, 'destroy'])->whereNumber('tenantDomain');
    });

// Everything visitors see on a custom domain goes in this group.
Route::middleware(ResolveTenantByHost::class)->group(function () {
    Route::get('/', fn (Request $request) => response()->json([
        'host' => $request->getHost(),
        'tenant' => app()->bound(Tenant::class) ? app(Tenant::class)->getKey() : null,
    ]));
});
