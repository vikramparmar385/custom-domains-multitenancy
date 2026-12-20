<?php

/*
 * One custom domain belonging to one tenant.
 *
 * Besides the usual casts and scopes it owns transitionTo(), the only way the
 * rest of the code changes a status. That keeps two processes from moving the
 * same domain in different directions.
 */

namespace App\Models;

use App\Enums\TenantDomainStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class TenantDomain extends Model
{
    protected $fillable = [
        'domain',
        'tenant_id',
        'status',
        'verification_token',
        'verified_at',
        'certificate_expires_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantDomainStatus::class,
            'verified_at' => 'immutable_datetime',
            'certificate_expires_at' => 'immutable_datetime',
        ];
    }

    /** Tenant is your application's own model. */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeForTenant(Builder $query, int|string|null $tenantId): void
    {
        $query->where('tenant_id', $tenantId);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', TenantDomainStatus::Active->value);
    }

    /** Includes rows with no recorded expiry, so none are silently skipped. */
    public function scopeCertificateExpiringWithin(Builder $query, int $days): void
    {
        $query->where(function (Builder $query) use ($days) {
            $query->whereNull('certificate_expires_at')
                ->orWhere('certificate_expires_at', '<=', now()->addDays($days));
        });
    }

    /**
     * Claims that failed without ever proving ownership. Another tenant may
     * replace them, so nobody can reserve a domain just by typing it in.
     */
    public function scopeAbandoned(Builder $query): void
    {
        $query->where('status', TenantDomainStatus::Failed->value)
            ->whereNull('verified_at');
    }

    /**
     * Change status only if the row is still in one of the expected states.
     *
     * The check and the write are a single UPDATE. If a tenant removes a domain
     * while a worker is provisioning it, the worker's move to "active" matches
     * no rows and returns false instead of bringing the domain back.
     *
     * @param  list<TenantDomainStatus>  $from
     * @param  array<string, mixed>  $attributes  Saved together with the status.
     */
    public function transitionTo(TenantDomainStatus $to, array $from, array $attributes = []): bool
    {
        $changed = static::query()
            ->whereKey($this->getKey())
            ->whereIn('status', array_map(fn (TenantDomainStatus $status) => $status->value, $from))
            ->update(['status' => $to->value, ...$attributes]) === 1;

        // Any change of state can affect whether this host should be served.
        Cache::forget(static::hostCacheKey($this->domain));

        $this->refresh();

        return $changed;
    }

    /** Shared by this model and ResolveTenantByHost. */
    public static function hostCacheKey(string $host): string
    {
        return 'tenant-domain:host:'.$host;
    }
}
