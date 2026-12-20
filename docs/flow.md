# Flow

```mermaid
sequenceDiagram
    autonumber
    actor T as Tenant admin
    participant API as Domain API
    participant DB as Database
    participant S as Scheduler
    participant W as Queue worker
    participant DNS as DNS
    participant H as Privileged helper
    participant A as Apache
    participant CA as ACME CA

    T->>API: Submit tenant-domain.example
    API->>API: Authorize, normalize, validate
    API->>DB: Create record as pending_dns
    API-->>T: TXT and routing records to create
    T->>DNS: Add the records at the DNS provider

    loop Until verified or deadline passed
        S->>W: Queue a check for each due domain
        W->>DNS: Look up TXT and routing records
        DNS-->>W: Answers
        W->>DB: Save result and next check time
    end

    W->>DB: Set status to provisioning
    W->>H: Install HTTP site
    H->>A: Test config, then reload
    W->>H: Issue certificate
    H->>CA: Request certificate
    CA->>A: Fetch challenge over HTTP
    A-->>CA: Challenge response
    CA-->>H: Certificate
    W->>H: Install HTTPS site
    H->>A: Test config, then reload
    W->>A: HTTPS health check
    A-->>W: Expected response
    W->>DB: Set status to active
    T->>API: Refresh status
    API-->>T: Active
```

## Walkthrough

### 1. Domain submitted

The API checks that the user is an admin of the tenant, then normalizes the
hostname: trimmed, lowercased, trailing dot removed, international names
converted to their ASCII form. It rejects IP addresses, URLs, platform hosts and
domains that are already claimed. It then creates a record with a random token
and returns the DNS records to add: the TXT record, plus one routing record.

| Type | Name | Value | Proves |
|---|---|---|---|
| TXT | `_domain-verify.tenant-domain.example` | the token | Ownership |
| A | `tenant-domain.example` | `203.0.113.10` | Routing, for a root domain |
| CNAME | `app.tenant-domain.example` | `ingress.example.com` | Routing, for a subdomain |

For a subdomain, the TXT name sits under that subdomain instead.

### 2. DNS verification

The scheduler regularly picks up domains whose next check is due and queues one
check each. The dashboard's "Check now" button queues the same job, with a rate
limit. Both records must be right. If they are not, the dashboard shows what was
found beside what was expected.

### 3. Virtual host generation

The worker asks the helper to install the HTTP site. The helper renders the file
from a fixed template, puts it in place (for example
`/etc/apache2/sites-available/example.conf`), enables it, tests the whole
configuration and reloads only if the test passes.

### 4. Proxy configuration

The same template connects the site to the application, through the PHP-FPM
socket or an HTTP upstream. The original host must reach the application, since
that is how it finds the tenant.

### 5. SSL issuance

The worker first checks whether a valid certificate already covers the names. If
so, it reuses it, so a retried job does not spend CA quota. Otherwise it requests
one using the HTTP challenge. The `www` name is included only if it also
resolves to the platform.

### 6. Activation

The helper installs the HTTPS site and the redirect. The worker then requests a
health endpoint on the real domain and checks the certificate and the response.
Only then does the domain become active and start resolving to the tenant.

Because tenant pages are not served until activation, the health endpoint has to
work without resolving a tenant.

## Where each step is retried

The numbers are starting points, not rules.

| Step | Retried by | Suggested policy | When it gives up |
|---|---|---|---|
| Submission | The tenant | None, errors show at once | Nothing is saved |
| DNS verification | Scheduler | Every few minutes at first, then hourly, for up to 72 hours | `failed`, tenant can restart |
| HTTP site | Queue | 3 attempts for lock or reload problems | Config error: roll back, alert an engineer |
| Certificate, temporary error | Queue | A few attempts with growing delays | `failed`, with the reason |
| Certificate, rate limited | Queue | Wait for the time the CA gives | Stay in `provisioning`, alert |
| Certificate, validation refused | Not retried automatically | Tenant restarts after fixing DNS | `failed`, with the reason |
| HTTPS site | Queue | 3 attempts for lock or reload problems | Config error: restore the HTTP site, alert |
| Health check | Queue | Several short attempts | `failed`, alert an engineer |
| Renewal | Scheduler | Daily until it succeeds | Alert well before expiry |
| Removal | Queue | Until it succeeds | Alert, keep the record |

Retries are only safe if each step can run twice. Each one checks what already
exists and does only what is missing.

## What has to be running

A supervised **queue worker** and the **scheduler** are both required in
production. Without the worker, jobs pile up. Without the scheduler, DNS is
never re-checked and certificates are never renewed. See the
[production checklist](../README.md#before-you-run-this-in-production).
