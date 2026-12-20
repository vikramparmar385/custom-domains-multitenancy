<?php

/*
 * The states a custom domain can be in.
 *
 * One status replaces several booleans such as "connected" and "ssl ready",
 * which can contradict each other. The usual path is:
 *
 *     pending -> verifying -> verified -> provisioning -> active
 *
 * Any state before active can end in failed, and any state can move to removing.
 */

namespace App\Enums;

enum TenantDomainStatus: string
{
    /** Submitted. The first DNS check has not run yet. */
    case Pending = 'pending';

    /** DNS is being checked, repeatedly if necessary. */
    case Verifying = 'verifying';

    /** Both DNS checks passed. Waiting for a provisioning worker. */
    case Verified = 'verified';

    /** The virtual host and certificate are being set up. */
    case Provisioning = 'provisioning';

    /** Live. This is the only state in which tenant pages are served. */
    case Active = 'active';

    /** Stopped, with a reason in last_error. The tenant can submit it again. */
    case Failed = 'failed';

    /** The tenant removed it and cleanup is in progress. */
    case Removing = 'removing';
}
