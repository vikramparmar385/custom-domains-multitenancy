# Stage index

Which file in [src/](../src/) implements each stage of the [flow](flow.md).

| Stage | Where to look |
|---|---|
| 1. Submit a domain | [StoreTenantDomainRequest](../src/app/Http/Requests/StoreTenantDomainRequest.php), then `store()` in [TenantDomainController](../src/app/Http/Controllers/TenantDomainController.php) |
| 2. Verify DNS | [VerifyTenantDomain](../src/app/Jobs/VerifyTenantDomain.php), using [DnsVerifier](../src/app/Services/Dns/DnsVerifier.php) |
| 3. Generate the virtual host | `installVirtualHost()` in [ProvisionTenantDomain](../src/app/Jobs/ProvisionTenantDomain.php), using [VhostManager](../src/app/Services/Apache/VhostManager.php) |
| 4. Connect Apache to the app | [vhost.conf.stub](../src/resources/stubs/vhost.conf.stub) |
| 5. Issue the certificate | `issue()` in [CertbotClient](../src/app/Services/Certificates/CertbotClient.php) |
| 6. Check and activate | `handle()` in [ProvisionTenantDomain](../src/app/Jobs/ProvisionTenantDomain.php), using [HttpsHealthCheck](../src/app/Services/Certificates/HttpsHealthCheck.php) |
| 7. Serve visitors | [ResolveTenantByHost](../src/app/Http/Middleware/ResolveTenantByHost.php) |
| 8. Renew certificates | [RenewTenantCertificates](../src/app/Console/Commands/RenewTenantCertificates.php), scheduled in [console.php](../src/routes/console.php) |
| 9. Remove a domain | `destroy()` in [TenantDomainController](../src/app/Http/Controllers/TenantDomainController.php), then [DeprovisionTenantDomain](../src/app/Jobs/DeprovisionTenantDomain.php) |

These support every stage:

| Concern | File |
|---|---|
| Changing status safely | `transitionTo()` in [TenantDomain](../src/app/Models/TenantDomain.php) |
| Running system commands | [CommandRunner](../src/app/Services/Shell/CommandRunner.php) |
| Deciding whether to retry | [ProvisioningFailed](../src/app/Exceptions/ProvisioningFailed.php) |
| Validating hostnames | [Hostname](../src/app/Support/Hostname.php) |
