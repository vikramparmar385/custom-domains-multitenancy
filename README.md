# Custom domains for a multi-tenant app

How to let each tenant of a SaaS application connect their own domain, with DNS
verification, web server configuration and SSL handled automatically.

> **This is teaching material, not a deployable package.** It explains a
> recommended design and illustrates it with Laravel code in [src/](src/). All
> names, hosts and paths are generic examples, and it does not describe a
> specific deployment.

## How it works

```mermaid
flowchart TD
    A[Tenant enters their domain<br/>in the dashboard] --> B[App shows them two<br/>DNS records to create]
    B --> C[Tenant adds the records<br/>at their DNS provider]
    C --> D{Have the records<br/>appeared yet?}
    D -->|Not yet| E[Wait, then check again<br/>DNS takes time to spread]
    E --> D
    D -->|Yes| F{Do they prove both things?<br/>1 - the tenant owns the domain<br/>2 - it points at our server}
    F -->|No| G[Tell the tenant which check<br/>failed and how to fix it]
    F -->|Yes| H[Write the web server config<br/>for this domain]
    H --> I{Is the new config valid?}
    I -->|No| J[Discard it<br/>the live server is untouched]
    I -->|Yes| K[Reload the web server]
    K --> L[Request an SSL certificate]
    L --> M{Does the site answer<br/>correctly over HTTPS?}
    M -->|No| N[Undo every step<br/>and report the failure]
    M -->|Yes| O[Domain is live]
```

Everything from the DNS check onwards runs in the background, so the tenant
submits a form and gets told when it is ready. No engineer is involved at any
point.

For the engineer's version, with every class and job, see
[docs/flow.md](docs/flow.md).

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
6. **Isolate root access.** Let the worker run a short list of fixed commands,
   not a general shell.
7. **Add rollback, renewal and removal** before launch, not after.
8. **Build the dashboard last:** records to copy, live status, useful errors.

## Reference implementation

[src/](src/) shows the design as Laravel 11 code, laid out so you can see where
each file belongs in your own project. **It is teaching code that illustrates a
pattern, not a deployable package.** It has no test suite and has not been run
against a live server. It also expects your application to provide the `Tenant`
and `User` models and the base controller.

Start with
[ProvisionTenantDomain.php](src/app/Jobs/ProvisionTenantDomain.php). The rest of
the code exists to support it.

**Taking the request**

| File | What it does |
|---|---|
| [routes/web.php](src/routes/web.php) | The routes to merge into your own |
| [StoreTenantDomainRequest.php](src/app/Http/Requests/StoreTenantDomainRequest.php) | Rejects anything that is not a claimable hostname |
| [TenantDomainController.php](src/app/Http/Controllers/TenantDomainController.php) | Submit, poll and remove a domain |
| [TenantDomainPolicy.php](src/app/Policies/TenantDomainPolicy.php) | Decides who may manage a tenant's domains |

**Storing the state**

| File | What it does |
|---|---|
| [create_tenant_domains_table.php](src/database/migrations/2024_01_01_000000_create_tenant_domains_table.php) | The table that drives the flow |
| [TenantDomainStatus.php](src/app/Enums/TenantDomainStatus.php) | The states a domain can be in |
| [TenantDomain.php](src/app/Models/TenantDomain.php) | The model, with safe status changes |

**Background work**

| File | What it does |
|---|---|
| [VerifyTenantDomain.php](src/app/Jobs/VerifyTenantDomain.php) | Checks DNS until it is right or time runs out |
| [ProvisionTenantDomain.php](src/app/Jobs/ProvisionTenantDomain.php) | Takes a verified domain live, undoing its work on failure |
| [DeprovisionTenantDomain.php](src/app/Jobs/DeprovisionTenantDomain.php) | Removes everything created for a domain |
| [RenewTenantCertificates.php](src/app/Console/Commands/RenewTenantCertificates.php) | Renews certificates that are close to expiry |
| [routes/console.php](src/routes/console.php) | The schedule, and the workers to keep running |

**Talking to the outside world**

| File | What it does |
|---|---|
| [DnsVerifier.php](src/app/Services/Dns/DnsVerifier.php) | Checks ownership and routing separately |
| [DnsCheckResult.php](src/app/Services/Dns/DnsCheckResult.php) | Says which DNS check failed and why |
| [VhostManager.php](src/app/Services/Apache/VhostManager.php) | The only class that changes or reloads Apache |
| [vhost.conf.stub](src/resources/stubs/vhost.conf.stub) | The Apache template for one domain |
| [CertbotClient.php](src/app/Services/Certificates/CertbotClient.php) | Issues, renews and deletes certificates |
| [HttpsHealthCheck.php](src/app/Services/Certificates/HttpsHealthCheck.php) | Confirms the live site works over HTTPS |
| [CommandRunner.php](src/app/Services/Shell/CommandRunner.php) | Runs commands from a fixed allowlist |
| [CommandResult.php](src/app/Services/Shell/CommandResult.php) | A command's exit code and output |

**Serving visitors, and shared pieces**

| File | What it does |
|---|---|
| [ResolveTenantByHost.php](src/app/Http/Middleware/ResolveTenantByHost.php) | Finds the tenant for a custom domain |
| [Hostname.php](src/app/Support/Hostname.php) | The one definition of a valid hostname |
| [ProvisioningFailed.php](src/app/Exceptions/ProvisioningFailed.php) | Separates retryable failures from permanent ones |
| [config/custom-domains.php](src/config/custom-domains.php) | Every host, address and path in one place |

## Before you run this in production

The flow depends on background processes. If they are not running, domains stay
in a waiting state with no obvious error.

- [ ] A real queue connection is configured, not the synchronous driver.
- [ ] A queue worker runs under a process supervisor such as Supervisor or
      systemd, and restarts on crash and on boot.
- [ ] Workers restart on every deploy, so they do not keep running old code.
- [ ] A separate worker handles the `provisioning` queue, as its own system user.
- [ ] The job timeout is longer than a slow certificate request, and the queue's
      `retry_after` is longer than the job timeout. Laravel's default of 90
      seconds is too short here.
- [ ] The framework scheduler is triggered every minute. It drives renewals.
- [ ] The cache is shared by every worker and supports locks.
- [ ] Ports 80 and 443 are open to the internet.
- [ ] The required Apache modules are enabled.
- [ ] Apache loads the tenant sites folder, and the provisioning user can write to
      it and to the certbot folders.
- [ ] The only commands that user can run as root are the Apache config test and
      reload.
- [ ] Certbot points at the production CA. The config defaults to staging.
- [ ] Alerts cover failed jobs, queue age and certificates close to expiry.

## Read more

- [Architecture](docs/architecture.md): components, states and boundaries
- [Flow](docs/flow.md): sequence diagram, walkthrough and retries
- [Stage index](docs/pseudocode.md): which file implements each stage
- [Failure modes](docs/failure-modes.md): what breaks and how to handle it

## License

[MIT](LICENSE)
