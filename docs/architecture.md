# Architecture

## Components

```mermaid
flowchart LR
    subgraph App[Application]
        UI[Tenant dashboard] --> API[Domain API]
        API --> DB[(Domain records)]
        S[Scheduler] --> Q[Queue]
        API --> Q
        Q --> W[Worker]
        W --> DB
    end
    subgraph Host[Web server host]
        H[Command allowlist] --> AP[Apache]
        V[Virtual host files] --> AP
        AP --> F[PHP-FPM or HTTP upstream]
    end
    W --> DNS[DNS resolvers]
    W --> V
    W --> H
    H --> CA[ACME certificate authority]
    CA -. HTTP challenge .-> AP
    B[Visitor browser] --> AP
```

| Component | Responsible for | Must not do |
|---|---|---|
| Domain API | Validation, authorization, recording intent | Run provisioning in the request |
| Scheduler | Starting the daily renewal run | Change a domain's status |
| Worker | Moving a domain from one state to the next | Run arbitrary commands as root |
| Command allowlist | Running a few fixed commands | Accept free-form commands |
| Apache | TLS, redirects, passing requests on | Decide which tenant a request is for |
| Application | Mapping host to tenant | Serve hosts that are not active |

## The domain record

A useful record holds:

- the tenant it belongs to
- the normalized hostname, with a unique constraint
- a random verification token
- the status, plus the last error as a readable message
- when ownership was verified
- the certificate's expiry date

## States

```mermaid
stateDiagram-v2
    [*] --> pending: submitted
    pending --> verifying: first DNS check starts
    verifying --> verifying: records not ready
    verifying --> verified: ownership and routing confirmed
    verifying --> failed: attempts used up
    verified --> provisioning: worker picks it up
    provisioning --> active: HTTPS check passed
    provisioning --> failed: permanent error or attempts used up
    failed --> pending: tenant submits it again
    active --> removing: tenant removes it
    removing --> [*]: config and certificate removed
```

A tenant can remove a domain from any state. Only the arrow from `active` is
drawn, to keep the diagram readable.

Use one status field instead of several booleans. Separate "connected" and
"SSL ready" flags can disagree, and then nobody knows which one is right.
Make sure the database accepts every status the code can write, `failed`
included: that path gets the least testing.

A renewal problem does not change the status. The site still works on its
current certificate, so record the error and raise an alert.

## Key decisions

### Provision in a queue, not in the request

Certificate issuance depends on an outside service and can take a while. A web
request could time out halfway and leave things partly configured. A job can be
retried, locked and monitored. The API only records intent and returns.

### Prove ownership as well as routing

An A record pointing at your server shows that traffic will arrive. It does not
show *which tenant* controls the domain, since every tenant is given the same
address. A TXT record with a token unique to that claim closes the gap.

### Load the virtual host in two phases

The HTTPS host needs a certificate that does not exist yet, and the CA needs a
working HTTP host to issue it. So:

1. Load an HTTP host that answers the ACME challenge.
2. Issue the certificate.
3. Reload with the HTTPS host and the redirect switched on.

The reference implementation does this with a single file. Its HTTPS section sits
inside an Apache `IfFile` block that is ignored until the certificate exists, so
the second phase is only a reload.

Keep the challenge path outside the redirect so renewals are not affected.

### Keep the privileged surface small

The provisioning worker runs as its own system user, separate from the web user.
That user can write to one config folder and run two exact commands as root: the
Apache config test and the reload. Certbot needs no root access, because it keeps
its files in a folder that the same user owns.

Commands come from a fixed list in the code, and callers can only fill in
validated values.

Be aware that writing Apache config is itself a powerful permission, since Apache
starts as root. For stricter isolation, put the write, test and reload steps in a
small root-owned program that accepts only a hostname.

### Change Apache config under one lock

Every site shares the same Apache process, so one broken file can block reloads
for all of them. Hold a server-wide lock while writing, testing and reloading.
If the test fails, remove the new file before releasing the lock. Do not hold the
lock while waiting on the CA.

## Connecting Apache to the application

| Option | How it works | Choose it when |
|---|---|---|
| PHP-FPM handler | Apache serves static files and passes PHP to a FastCGI socket | The app lives on the same host |
| HTTP reverse proxy | Apache forwards every request to an upstream | The app runs in containers or on other hosts |

With an HTTP proxy, preserve the original host, or the application cannot tell
which tenant is being requested. Pass the original scheme as well, and have the
application trust forwarded headers only from the proxy's address.

## Resolving the tenant

1. Normalize the request host.
2. If it is a platform host, serve the central application.
3. Otherwise look for an **active** domain record and load its tenant.
4. If none exists, return a neutral not-found page.

If you cache this lookup, clear the entry whenever a domain changes state. For
signed-in users, also check that the user belongs to the resolved tenant.

Platform subdomains skip this whole provisioning flow, since a wildcard record
and certificate already cover them. To detect one, require a dot before the base
domain: `notplatform.example` ends with `platform.example` but is not a subdomain of it.

## Running more than one web server

Writing files on one machine stops being enough behind a load balancer. You can
terminate TLS on a shared edge tier, distribute certificates and config to each
node, or use a server that issues certificates on demand. Whichever you choose,
the HTTP challenge must be answerable by whichever node the CA reaches.
