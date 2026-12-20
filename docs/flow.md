# Flow

This is the engineer's view, using the class and job names from
[src/](../src/). For the plain-language version, see the
[README](../README.md#how-it-works).

```mermaid
sequenceDiagram
    autonumber
    actor T as Tenant admin
    participant C as TenantDomainController
    participant M as TenantDomain
    participant V as VerifyTenantDomain
    participant D as DnsVerifier
    participant P as ProvisionTenantDomain
    participant A as VhostManager
    participant B as CertbotClient
    participant H as HttpsHealthCheck

    T->>C: POST /tenant-domains
    C->>C: StoreTenantDomainRequest validates
    C->>M: firstOrCreate, status pending
    C->>V: dispatch on the default queue
    C-->>T: 202 with dns_records

    V->>M: transitionTo verifying
    loop Until both checks pass, up to 73 attempts
        V->>D: verifyOwnership
        D-->>V: DnsCheckResult
        V->>D: verifyRouting
        D-->>V: DnsCheckResult
        V->>M: save last_error, then release with backoff
    end
    V->>M: transitionTo verified
    V->>P: dispatch on the provisioning queue

    P->>M: transitionTo provisioning
    rect rgba(128, 128, 128, 0.12)
        Note over P,A: VhostManager exclusively() lock
        P->>A: configTest, confirm a healthy start
        P->>A: write, from vhost.conf.stub
        P->>A: configTest
        P->>A: reload, HTTP only
    end
    P->>B: issue
    Note over B: CommandRunner runs certbot.issue
    B-->>P: Certificate on disk
    rect rgba(128, 128, 128, 0.12)
        Note over P,A: VhostManager exclusively() lock
        P->>A: configTest
        P->>A: reload, IfFile blocks switch HTTPS on
    end
    P->>H: check
    H-->>P: Certificate expiry date

    alt Every step succeeded
        P->>M: transitionTo active
    else Any step threw
        P->>A: remove, configTest, reload
        P->>M: save last_error
        Note over P: release() if ProvisioningFailed is retryable, otherwise fail()
        Note over P: failed() also calls CertbotClient delete and sets status failed
    end

    T->>C: GET /tenant-domains/{id}
    C-->>T: Current status and last_error
```

## Walkthrough

### 1. Domain submitted

`StoreTenantDomainRequest` normalizes the hostname: trimmed, lowercased, trailing
dot removed, international names converted to their ASCII form. It rejects IP
addresses, URLs, the platform's own domain and anything below it, and domains
claimed by another tenant.

`TenantDomainController::store()` creates the record with a random token, queues
`VerifyTenantDomain` and returns the DNS records to add: the TXT record, plus one
routing record.

| Type | Name | Value | Proves |
|---|---|---|---|
| TXT | `_domain-verify.tenant-domain.example` | the token | Ownership |
| A | `tenant-domain.example` | `203.0.113.10` | Routing, for a root domain |
| CNAME | `app.tenant-domain.example` | `ingress.example.com` | Routing, for a subdomain |

For a subdomain, the TXT name sits under that subdomain instead.

Submitting a failed domain again starts over with the same token. If the previous
claim belonged to another tenant and never passed verification, it is replaced.

### 2. DNS verification

`VerifyTenantDomain` always runs both `DnsVerifier` checks, so a tenant with two
mistakes hears about both. Until both pass, it saves the reason in `last_error`
and puts itself back on the queue with a longer delay.

When they pass, the move to `verified` and the dispatch of
`ProvisionTenantDomain` happen in one database transaction. A crash cannot leave
a verified domain that never moves on.

### 3. Virtual host generation

`ProvisionTenantDomain` takes the lock in `VhostManager::exclusively()`, removes
anything a killed attempt left behind and confirms that Apache's config is
healthy. Then `VhostManager` fills in `vhost.conf.stub`, writes it to a path such
as `/etc/apache2/tenant-sites/tenant-domain.example.conf`, tests the whole
configuration and reloads only if the test passes.

If the test fails, the file is removed before the lock is released. Apache was
never reloaded, so the live server is untouched.

### 4. Proxy configuration

The same template connects the site to the application through the PHP-FPM socket.
Its comments show the HTTP upstream variant. The original host must reach the
application, since that is how `ResolveTenantByHost` finds the tenant.

### 5. SSL issuance

`CertbotClient::issue()` uses the HTTP challenge. Certbot keeps a certificate that
is still valid, so a retried job does not spend CA quota. Each certificate covers
exactly one name. A tenant who also wants `www` adds it as a second domain.

The job then tests and reloads Apache once more. The certificate now exists, so
the `IfFile` blocks in the template switch on the HTTPS site and the redirect.

### 6. Activation

`HttpsHealthCheck` requests a health path on the real domain. It checks that the
certificate is trusted and that the response is one only this application could
produce. Then the domain becomes `active`, and `ResolveTenantByHost` starts
serving it.

The health route sits outside `ResolveTenantByHost`, because it has to answer
before the domain is active.

### 7. Renewal and removal

`RenewTenantCertificates` runs daily. It picks active domains by expiry date,
checks that their DNS still points here, renews, reloads Apache and reads the new
expiry date from the live site.

`DeprovisionTenantDomain` deletes the virtual host, then the certificate, then the
database row. It shares a per-domain lock with `ProvisionTenantDomain`, so the
two never work on the same domain at once.

## Where each step is retried

The numbers match the code in `src/`. Treat them as starting points.

| Step | Retried by | Policy | When it gives up |
|---|---|---|---|
| Submission | The tenant | None, errors show at once | Nothing is saved |
| DNS verification | `VerifyTenantDomain` | 73 checks over about three days: minutes apart at first, then hourly | `failed`, tenant can resubmit |
| New config rejected | Not retried | The same file would fail again | File removed, `failed`, error logged |
| Busy lock, failed reload, config already broken | `ProvisionTenantDomain` | 5 attempts, 30 seconds to 30 minutes apart | `failed`, error logged |
| Certificate, CA unavailable | `ProvisionTenantDomain` | Same 5 attempts | `failed`, with the reason |
| Certificate, rate limited | `ProvisionTenantDomain` | Same 5 attempts, waiting an hour | `failed`, with the reason |
| Certificate, validation refused | Not retried | Tenant must fix DNS first | `failed`, with the reason |
| Health check | `HttpsHealthCheck`, then the job | 3 quick tries within each of the 5 attempts | `failed`, error logged |
| Renewal | Scheduler | Daily until it succeeds | Stays `active`, logged on every failure |
| Removal | `DeprovisionTenantDomain` | 50 attempts, up to 15 minutes apart | Stays `removing`, critical log entry |

Retries are only safe if each step can run twice. Every provisioning attempt
starts by clearing what an earlier one may have left, and undoes its own Apache
changes if it fails. The certificate is kept between attempts to save quota, and
deleted when the job gives up.

## What has to be running

Production needs three things, described in
[console.php](../src/routes/console.php):

- a supervised worker for the **default** queue, which checks DNS
- a supervised worker for the **provisioning** queue, under its own system user
- the **scheduler**, which renews certificates

Without the workers, jobs pile up and domains never go live. Without the
scheduler, certificates expire. See the
[production checklist](../README.md#before-you-run-this-in-production).
