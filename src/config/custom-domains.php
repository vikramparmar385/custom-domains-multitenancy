<?php

/*
 * Settings for the custom domain flow.
 *
 * Everything that differs between environments lives here, so no class contains
 * a hard-coded host, address or path. The defaults are documentation values.
 */

return [

    // The platform's own domain. Tenants cannot claim it or anything under it.
    'platform_domain' => env('PLATFORM_DOMAIN', 'example.com'),

    // The host that serves the tenant dashboard.
    'platform_host' => env('PLATFORM_HOST', 'app.example.com'),

    // Where custom domains must point. Subdomains use the host through a CNAME;
    // root domains cannot, so they use the addresses. Separate IPs with commas.
    'ingress_host' => env('INGRESS_HOST', 'ingress.example.com'),
    'ingress_ips' => array_filter(array_map('trim', explode(',', (string) env('INGRESS_IPS', '203.0.113.10')))),

    'apache' => [
        // A directory used only for tenant sites. Apache's main config loads it:
        //     IncludeOptional /etc/apache2/tenant-sites/*.conf
        'sites_path' => env('APACHE_SITES_PATH', '/etc/apache2/tenant-sites'),
        'document_root' => env('APACHE_DOCUMENT_ROOT', '/var/www/app/public'),
        'fpm_socket' => env('APACHE_FPM_SOCKET', '/run/php/php-fpm.sock'),
    ],

    'certbot' => [
        // Certbot keeps its state here instead of in the system-wide directory.
        // The worker can then run it without root, and the operating system's
        // own certbot timer does not compete with our renewal command.
        'base_path' => env('CERTBOT_BASE_PATH', '/var/lib/custom-domains/certbot'),

        // Shared folder that answers the HTTP challenge for every domain.
        'webroot' => env('CERTBOT_WEBROOT', '/var/lib/custom-domains/acme'),

        // Contact address for the ACME account.
        'email' => env('CERTBOT_EMAIL', 'ops@example.com'),

        // Defaults to the staging CA: its certificates are not trusted by
        // browsers, but mistakes cost no production quota. The HTTPS health
        // check will therefore fail until this is set to the production URL.
        'server' => env('CERTBOT_SERVER', 'https://acme-staging-v02.api.letsencrypt.org/directory'),

        // Ask certbot to consider a renewal once this many days remain.
        'renew_within_days' => (int) env('CERTBOT_RENEW_WITHIN_DAYS', 30),
    ],

];
