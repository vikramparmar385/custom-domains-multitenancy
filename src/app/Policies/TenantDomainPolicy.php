<?php

/*
 * Who may manage custom domains.
 *
 * Domain IDs come from the client, so hiding a button is not protection. The
 * controller also looks records up through the tenant; this is the second lock.
 *
 * Both methods assume your User model has a tenant_id and an isTenantAdmin()
 * method. Replace those with however your application models membership.
 */

namespace App\Policies;

use App\Models\TenantDomain;
use App\Models\User;

class TenantDomainPolicy
{
    public function create(User $user): bool
    {
        return $user->tenant_id !== null && $user->isTenantAdmin();
    }

    public function manage(User $user, TenantDomain $tenantDomain): bool
    {
        return $user->isTenantAdmin()
            && (string) $user->tenant_id === (string) $tenantDomain->tenant_id;
    }
}
