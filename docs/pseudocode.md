# Pseudocode

Language-neutral, showing shape and decisions only. It is not meant to run.

Conventions: `RETRY` puts the job back on the queue with a delay. `FAIL` stores a
reason, sets the status to `failed` and stops.

## 1. Submit a domain

```text
ON submit(user, tenant, raw_name):
    IF user is not an admin of tenant:
        REJECT "not allowed"

    name = normalize(raw_name)      // trimmed, lowercase, no trailing dot

    IF name is not a strictly valid hostname:
        REJECT "enter a domain such as tenant-domain.example"
    IF name is a platform host or sits under the platform base domain:
        REJECT "use the subdomain setting instead"

    claim = find existing record for name
    IF claim belongs to this tenant:
        RETURN its status and DNS instructions
    IF claim belongs to another tenant:
        REJECT "this domain cannot be added, contact support"

    CREATE record:
        tenant, name, random token
        status      = pending_dns
        next_check  = now
        deadline    = now + verification window

    IF the unique constraint rejects it:    // two requests at once
        REJECT "this domain cannot be added, contact support"

    RETURN DNS instructions for the record
```

## 2. Verify DNS

```text
EVERY minute:
    FOR EACH pending_dns record with next_check in the past:
        queue verify(record), at most one per record

JOB verify(record):
    IF record.status is not pending_dns:
        STOP

    owned  = TXT answers at the verification name include record.token
    routed = there is at least one address for the name
             AND every A and AAAA answer is a platform address

    IF the lookup itself failed:
        save "DNS lookup failed, will try again"
    ELSE:
        save found and expected values for the dashboard

    IF owned AND routed:
        change status from pending_dns to provisioning
        IF that change was made by this job:
            queue provision(record)
        STOP

    IF now is past record.deadline:
        FAIL with whichever record is missing or wrong

    record.next_check = now + delay that grows with record age
```

## 3. Generate the virtual host

```text
HELPER install_site(name, phase):
    IF name is not a strictly valid hostname:
        EXIT with "invalid name"        // never trust the caller

    content = fill fixed template for phase with name
    path    = sites directory + name    // built here, never passed in

    WITH server-wide config lock:
        IF the enabled file already equals content:
            EXIT success

        previous = keep copy of the current file, if any
        write content to a temporary file
        move it into place in one step
        enable the site

        IF the config test fails:
            IF previous exists: put previous back
            ELSE: disable the site and delete the file
            EXIT with "config rejected" and the test output

        reload the web server gracefully
        IF the reload fails:
            restore as above, reload again
            EXIT with "reload failed"

    EXIT success
```

## 4. Configure the proxy

```text
FUNCTION site_rules(name, phase, backend):
    rules = [server name is name]
    add: serve the ACME challenge path from a shared folder

    IF phase is HTTP_ONLY:
        add: answer everything else with a short "being set up" page
        RETURN rules

    on port 80, add: redirect all but the challenge path to HTTPS
    on port 443, add: certificate and key for name

    IF backend is FASTCGI:
        add: serve static files from the public folder
        add: send PHP requests to the local FPM socket
    ELSE IF backend is HTTP_UPSTREAM:
        add: forward every request to the upstream
        add: keep the original Host header
        add: overwrite forwarded scheme and client address headers
        add: connect and read timeouts

    RETURN rules
```

## 5. Issue the certificate

```text
FUNCTION ensure_certificate(record):
    names = [record.name]
    IF record.name is a root domain AND its www name routes to the platform:
        add the www name

    current = certificate on disk for record.name
    IF current covers names AND is not close to expiry:
        RETURN current                  // a retry costs no CA quota

    IF DNS no longer routes to the platform:
        FAIL "DNS changed, please check your records"

    result = helper.issue(names, HTTP challenge)

    ON result:
        success:
            save expiry date
            RETURN certificate
        rate limited:
            RETRY at the time given by the CA, and alert
        validation refused:
            FAIL with a readable reason     // repeating will not help
        network or CA outage:
            RETRY with a growing delay
            IF attempts are used up: FAIL "certificate service unavailable"
```

## 6. Provision and activate

```text
JOB provision(record), one at a time per record:
    IF record.status is not provisioning:
        STOP                            // removed or already finished

    IF no HTTPS site is installed yet:
        helper.install_site(record.name, HTTP_ONLY)
            ON "config rejected": FAIL and alert an engineer
            ON "reload failed":   RETRY

    ensure_certificate(record)

    helper.install_site(record.name, HTTPS)
        ON "config rejected": FAIL and alert an engineer
        ON "reload failed":   RETRY

    response = request the health endpoint at https://record.name
    IF the certificate is invalid OR the response is not ours:
        RETRY shortly
        IF attempts are used up: FAIL "site did not respond over HTTPS"

    change status from provisioning to active
    IF that change was not made:        // removed while we were working
        queue remove(record)
        STOP

    clear the cached host lookup for record.name
    notify the tenant
```

## 7. Resolve the tenant for a request

```text
ON request:
    host = normalize(request host)

    IF the path is the health endpoint:
        RETURN a fixed, non-sensitive response
    IF host is a platform host:
        serve the central application
        STOP

    record = cached lookup of an active domain for host
    IF no record OR its tenant is disabled:
        RETURN neutral not-found page

    set current tenant = record.tenant

    IF a user is signed in AND does not belong to the current tenant:
        RETURN "not allowed"

    continue to the application
```

## 8. Renew certificates

```text
EVERY day, at a randomized time:
    FOR EACH active record whose certificate is due for renewal:
        queue renew(record)             // based on expiry, not creation date

JOB renew(record):
    IF record.status is not active:
        STOP

    IF DNS no longer routes to the platform:
        save the reason and tell the tenant
        STOP                            // tomorrow's run looks again

    result = helper.renew(record.name)  // same names as the live certificate
    IF result is success:
        reload the web server under the config lock
        check that the live site presents the new certificate
        save new expiry date and clear the last error
    ELSE:
        save the error, leave status active
        IF expiry is close:
            alert an engineer and tell the tenant
```

## 9. Remove a domain

```text
ON remove(user, record):
    IF user is not an admin of record.tenant:
        REJECT "not allowed"
    IF record is the tenant's default platform address:
        REJECT "the default address cannot be removed"

    status = removing                   // stops serving the tenant at once
    clear the cached host lookup
    queue remove(record)

JOB remove(record), never alongside provision for the same record:
    WITH server-wide config lock:
        disable the site and delete its file, if present
        IF the config test fails:
            restore the file, alert, RETRY
        reload the web server

    delete the certificate, if present  // after nothing refers to it
    delete the record                   // last, so a failure can be retried
    write an audit entry
```
