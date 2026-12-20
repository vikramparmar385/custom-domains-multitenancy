<?php

/*
 * Confirms that a domain really works over HTTPS.
 *
 * Every earlier step can succeed while the site is still broken. This makes the
 * request a visitor would make and answers three questions at once: is the
 * certificate trusted, did the request reach our application, and did the
 * original host name survive the trip?
 */

namespace App\Services\Certificates;

use App\Exceptions\ProvisioningFailed;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class HttpsHealthCheck
{
    public const PATH = '/.well-known/tenant-domain-health';

    /**
     * Returned by the health route. Only this application can compute it, so a
     * different server that happens to answer 200 will not pass.
     */
    public static function signature(string $host): string
    {
        return hash_hmac('sha256', 'tenant-domain-health:'.strtolower($host), config('app.key'));
    }

    /**
     * Returns the expiry date of the certificate being served.
     *
     * @throws ProvisioningFailed
     */
    public function check(string $domain): CarbonImmutable
    {
        try {
            // Retries cover the moment after a reload when old Apache processes
            // may still be answering. Redirects are not followed, so the answer
            // has to come from this domain.
            $response = Http::connectTimeout(5)
                ->timeout(10)
                ->withoutRedirecting()
                ->retry(3, 2000, throw: false)
                ->get('https://'.$domain.self::PATH);
        } catch (ConnectionException $e) {
            throw ProvisioningFailed::temporary('The site did not answer over HTTPS.', $e->getMessage());
        }

        if (! $response->successful() || ! hash_equals(self::signature($domain), trim($response->body()))) {
            throw ProvisioningFailed::temporary(
                'The site answered over HTTPS, but not with the expected response.',
                "Health check for {$domain} returned HTTP {$response->status()}.",
            );
        }

        return $this->servedCertificateExpiry($domain);
    }

    /**
     * Read the expiry from the live connection, not from the file on disk. A
     * renewed file changes nothing until Apache has actually loaded it.
     */
    private function servedCertificateExpiry(string $domain): CarbonImmutable
    {
        $context = stream_context_create([
            'ssl' => ['capture_peer_cert' => true, 'peer_name' => $domain],
        ]);

        $socket = @stream_socket_client(
            "ssl://{$domain}:443",
            $errorCode,
            $errorMessage,
            timeout: 10,
            flags: STREAM_CLIENT_CONNECT,
            context: $context,
        );

        if ($socket === false) {
            throw ProvisioningFailed::temporary('The site did not answer over HTTPS.', (string) $errorMessage);
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'];
        fclose($socket);

        return CarbonImmutable::createFromTimestamp(openssl_x509_parse($certificate)['validTo_time_t']);
    }
}
