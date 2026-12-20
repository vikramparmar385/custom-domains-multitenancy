# Failure modes

Most of the work in this feature is here, not in the happy path. One question
helps with every case: **can waiting fix it, can the tenant fix it, or does it
need an engineer?**

| Failure | Who can fix it | Response |
|---|---|---|
| DNS not propagated | Time | Keep checking |
| Wrong record | Tenant | Show found and expected values |
| Domain not owned by the tenant | Nobody | Never provision it |
| Config test fails | Engineer | Roll back, alert |
| CA rate limit | Time | Wait, do not hammer |
| Renewal fails | Depends on the cause | Alert early, keep serving |
| Removal fails partway | System | Retry until clean |
| Worker or scheduler stopped | Engineer | Alert on queue age |

## DNS not propagated

Resolvers cache old answers until the TTL runs out, including "does not exist"
answers. Different resolvers can disagree for a while.

- Treat this as a normal waiting state, not an error.
- Check often at first, then less often, and stop at a deadline.
- Consider querying the domain's authoritative name servers to avoid stale
  caches.
- Keep "the lookup failed" apart from "the record does not exist". The first says
  nothing about the tenant's setup.

## Wrong record type or value

Common mistakes:

- **CNAME on a root domain.** Standard DNS does not allow it alongside the
  records a root must have. Offer an A record. Some providers have an ALIAS or
  flattened CNAME, so check the final address instead of insisting on a type.
- **A leftover AAAA record.** The A record is right, but IPv6 visitors, and
  possibly the CA, go to the old server. Check both address types.
- **Several A records, one still old.** Traffic is split. Require every address
  to be yours, not just one.
- **A CDN in front.** Lookups return the CDN's addresses. Ask the tenant to turn
  proxying off, or support that setup on purpose.
- **The domain added twice.** Some DNS panels append it automatically, creating
  `tenant-domain.example.tenant-domain.example`. Show the short name as well.
- **Missing `www`.** If the certificate request includes a name with no DNS, the
  whole request can fail. The reference implementation requests exactly one name
  per certificate, so a tenant who also wants `www` adds it as a second domain.
- **A restrictive CAA record.** It can forbid your CA from issuing. Check for it
  and name it in the error.

## A tenant points a domain they do not own

There are two separate risks.

**Claiming someone else's domain.** All tenants share the same address, so a
routing record alone lets the first tenant to submit a domain take it. Require a
TXT token tied to that tenant's claim.

**Blocking a name.** A tenant can submit a domain they do not own just to
reserve it. Expire unverified claims. To be stricter, allow several pending
claims and enforce uniqueness only once one is verified.

When a claimed name is submitted again, do not reveal which tenant holds it.

## Apache config test fails

Apache tests its configuration as a whole. One bad file left enabled means later
reloads fail for everyone, and a full restart could take every site down.

- Validate hostnames strictly: letters, digits, hyphens and dots, with length
  limits. This also prevents config injection and path tricks.
- Use a fixed template. Tenants supply a hostname and nothing else.
- Test before every reload, and remove the new file if the test fails.
- Test once *before* making a change too. If it is already broken, the new
  domain is not to blame.
- Do not retry a rejected new file. The same input gives the same result, so
  alert an engineer.

## Certificate issuance fails

| Cause | Handling |
|---|---|
| Port 80 blocked | Engineer. Check it from outside at deploy time |
| Challenge path redirected or sent to the app | Keep it outside redirects and proxy rules |
| DNS changed after verification | Fail with a reason, so the tenant can fix it and resubmit |
| CA outage or timeout | Retry with growing delays |
| CAA record forbids the CA | Tenant |

### Rate limits

CAs limit certificates per domain, repeated certificates for the same names,
failed validations and orders per account. The values change, so read your CA's
current documentation.

- Use the staging environment for development and tests.
- Check DNS before requesting, since failures count too.
- Reuse a valid certificate instead of requesting a new one.
- Back off for a long time. If your ACME client exposes the CA's retry time, use
  it. The reference implementation waits a fixed hour.
- Limit your own request rate, so a bulk import cannot use up the account.

## Renewal

Renewal fails quietly: nothing looks wrong until the certificate expires.

- Choose candidates by **expiry date**, never by creation date.
- Do not assume a fixed lifetime, as CAs are shortening them. Renew at a fraction
  of the lifetime or follow the CA's suggested window.
- Do not force renewal of certificates that are not due. It uses up quota.
- Renew exactly the names on the live certificate. A different list can create a
  second certificate that the web server never uses.
- Use one renewal mechanism. If the ACME client installs its own timer, choose
  between it and your scheduler.
- Reload the web server afterwards. A new file on disk does nothing until then.
- Check the certificate the live site **presents**, not only the file.
- Expect tenants to move their DNS away without telling you. Tell them, and
  eventually stop trying.

## Cleanup on domain removal

Deleting only the database row leaves a virtual host, a certificate and renewal
attempts that will eventually fail.

- Stop serving the tenant first, then clean up in the background.
- Delete the site file before the certificate, because an HTTPS site whose
  certificate is missing normally fails the config test.
- Delete the record last, so a failed cleanup can be retried.
- Run the same cleanup when a whole tenant is deleted.
- Require fresh verification if the domain is added again. Its DNS may still
  point at you, and a different tenant may be asking.
- Compare the sites on disk with the database regularly and report leftovers.

## Background processing stops

If a worker stops, the dashboard keeps accepting domains and nothing happens to
them. If the scheduler stops, certificates quietly run towards expiry.

- Run the worker under a supervisor and restart it on each deploy.
- Alert on the age of the oldest job, not only on failed jobs.
- Alert when a domain stays in `provisioning` too long.
- Have the scheduler report a heartbeat to outside monitoring.
- Keep the job timeout shorter than the queue's re-delivery timeout, or a second
  worker may start the same job while the first is still running.

## Authorization mistakes

Domain endpoints are an easy place to miss a check, because the record ID comes
from the client.

- Load records through the current tenant, not by ID alone.
- Apply the same rule to list, check, retry and remove.
- Enforce it on the server. A hidden or disabled button is not a control.
- Test that one tenant cannot read or remove another tenant's domain.

## What the tenant should see

Show a short reason and one next step. Keep command output in the logs.

| Instead of | Show |
|---|---|
| Challenge failed: unauthorized | We could not reach your domain. Check that the A record is `203.0.113.10`. |
| Lookup returned no data | We cannot see your TXT record yet. New records can take a few hours. |
| Config test exited with 1 | Something went wrong on our side. Our team has been notified. |
