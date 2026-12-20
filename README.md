# Custom domains for a multi-tenant app

How to let each tenant of a SaaS application connect their own domain, with DNS
verification, web server configuration and SSL handled automatically.

> **This is a write-up of an architecture, not runnable code.** It contains
> diagrams, decision logic and pseudocode. All names, hosts and paths are
> generic examples. It describes a recommended design, not a specific
> deployment.

## The problem

Tenants usually start on a platform subdomain such as `tenant.example.com`.
Sooner or later they ask for their own: `app.tenant-domain.example`.

Done by hand, each request means an engineer explaining DNS records, waiting
for them to propagate, writing a virtual host, requesting a certificate,
reloading the web server and remembering to renew. The waiting and
back-and-forth turn it into a multi-day task, and it repeats for every client.

## What the system does instead

A tenant admin types a domain into the dashboard and is shown the DNS records to
create. The system checks those records in the background. Once they are right,
a queued job writes the Apache virtual host, connects it to the application,
obtains a certificate, confirms the site answers over HTTPS and marks the domain
active. Failures are retried when retrying can help, and shown to the tenant in
plain language when it cannot. Renewal and cleanup are automatic too.

```mermaid
flowchart TD
    A[Tenant submits a domain] --> B[Show the required DNS records]
    B --> C{Ownership and routing<br/>records correct?}
    C -- Not yet --> D[Wait and check again]
    D --> C
    C -- Deadline passed --> X[Failed, with a reason<br/>and a retry button]
    C -- Yes --> E[Queue the provisioning job]
    E --> F[Write the HTTP virtual host<br/>and test the config]
    F --> G[Request the certificate]
    G --> H[Write the HTTPS virtual host<br/>and test the config]
    H --> I{HTTPS health check passes?}
    I -- Yes --> J[Domain active]
    I -- No, retries exhausted --> X
    F -- Config rejected --> R[Restore previous config]
    H -- Config rejected --> R
    R --> X
    J --> K[Scheduled renewal]
```

## The stack it assumes

| Piece | Role |
|---|---|
| Laravel | Dashboard API, domain records, jobs, scheduler |
| A database | The source of truth for domain state |
| A queue and worker | Runs slow provisioning work outside the web request |
| Apache | Terminates TLS, one virtual host per custom domain |
| PHP-FPM or an HTTP upstream | Runs the application behind Apache |
| Let's Encrypt, or any ACME CA | Issues certificates |

The pattern carries over to other frameworks, web servers and CAs.

## How you'd build this yourself

1. **Model the state first.** Give each domain an explicit status and store the
   last error. Everything else reads or changes that record.
2. **Resolve tenants by host.** Map the request's host to an active domain, then
   to a tenant. Test it with a hosts-file entry before automating anything.
3. **Verify two things separately:** that the tenant *controls* the domain (a
   TXT record) and that it *routes* to you (an A, AAAA or CNAME record).
4. **Provision by hand once.** Write the virtual host and issue a certificate
   manually, against the CA's staging environment, so you know what you are
   automating.
5. **Move those steps into a queued job.** Make every step safe to run twice.
6. **Isolate root access.** Let the worker call one small privileged helper, not
   a general shell.
7. **Add rollback, renewal and removal** before launch, not after.
8. **Build the dashboard last:** records to copy, live status, useful errors.

## Before you run this in production

The flow depends on background processes. If they are not running, domains stay
in a waiting state with no obvious error.

- [ ] A real queue connection is configured, not the synchronous driver.
- [ ] A queue worker runs under a process supervisor such as Supervisor or
      systemd, and restarts on crash and on boot.
- [ ] Workers restart on every deploy, so they do not keep running old code.
- [ ] The worker's job timeout is longer than a slow certificate request, and
      the queue's re-delivery timeout is longer than the job timeout.
- [ ] The framework scheduler is triggered every minute. It drives DNS
      re-checks and renewals.
- [ ] Ports 80 and 443 are open to the internet.
- [ ] The required Apache modules are enabled.
- [ ] The privileged helper is the only elevated command the worker can run.
- [ ] Alerts cover failed jobs, queue age and certificates close to expiry.

## Read more

- [Architecture](docs/architecture.md): components, states and boundaries
- [Flow](docs/flow.md): sequence diagram, walkthrough and retries
- [Pseudocode](docs/pseudocode.md): decision logic for each stage
- [Failure modes](docs/failure-modes.md): what breaks and how to handle it
