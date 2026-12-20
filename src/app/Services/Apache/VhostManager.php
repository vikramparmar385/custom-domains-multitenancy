<?php

/*
 * The only class that writes Apache config or reloads Apache.
 *
 * All tenant sites share one Apache process, so one bad file can block reloads
 * for everybody. Keeping that risk in one class makes the rule easy to follow:
 * write, test, and reload only if the test passed.
 */

namespace App\Services\Apache;

use App\Exceptions\ProvisioningFailed;
use App\Services\Shell\CommandResult;
use App\Services\Shell\CommandRunner;
use App\Support\Hostname;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class VhostManager
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly CommandRunner $commands,
    ) {}

    /**
     * Run a write, test and reload sequence with no other worker in between.
     *
     * Without the lock, one worker's config test could fail because of another
     * worker's half-finished change. The lock expires by itself after 90
     * seconds in case a worker dies. Do not call the certificate authority
     * while holding it, or one slow request would hold up every other domain.
     */
    public function exclusively(Closure $callback): void
    {
        try {
            Cache::lock('tenant-domains:apache-config', 90)->block(30, $callback);
        } catch (LockTimeoutException $e) {
            throw ProvisioningFailed::temporary('The server is busy. We will try again shortly.', $e->getMessage());
        }
    }

    /**
     * Write this domain's virtual host. Nothing changes for visitors until
     * reload() is called.
     */
    public function write(string $domain): void
    {
        $path = $this->path($domain);
        $config = config('custom-domains');

        $contents = strtr($this->files->get(resource_path('stubs/vhost.conf.stub')), [
            '{{ domain }}' => $domain,
            '{{ acme_webroot }}' => $config['certbot']['webroot'],
            '{{ certificate_path }}' => $config['certbot']['base_path'].'/config/live/'.$domain,
            '{{ document_root }}' => $config['apache']['document_root'],
            '{{ fpm_socket }}' => $config['apache']['fpm_socket'],
        ]);

        // replace() writes a temporary file and renames it into place, so
        // Apache can never read a half-written config.
        $this->files->replace($path, $contents, 0644);
    }

    /** Safe to call when the file is already gone. */
    public function remove(string $domain): void
    {
        $path = $this->path($domain);

        if ($this->files->exists($path) && ! $this->files->delete($path)) {
            throw ProvisioningFailed::temporary(
                'Something went wrong on our side while updating the web server.',
                "Could not delete {$path}.",
            );
        }
    }

    /** Tests Apache's whole configuration, not only this domain's file. */
    public function configTest(): CommandResult
    {
        return $this->commands->run('apache.configtest');
    }

    /** A graceful reload: requests already in progress are allowed to finish. */
    public function reload(): CommandResult
    {
        return $this->commands->run('apache.reload');
    }

    /** The path is built here from a checked name and never passed in. */
    private function path(string $domain): string
    {
        if (! Hostname::isValid($domain)) {
            throw new InvalidArgumentException('Refusing to build a config path from an invalid hostname.');
        }

        return config('custom-domains.apache.sites_path').'/'.$domain.'.conf';
    }
}
