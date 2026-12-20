<?php

/*
 * The only class in this flow that runs system commands.
 *
 * Why an allowlist instead of a run(string $command) method?
 *
 * These commands work with values that began as tenant input, and two of them
 * run as root. If callers could pass any string, every caller would have to get
 * escaping right every time, and one mistake would hand over the server. Here
 * callers can only name a command listed below and fill in its blanks. They
 * cannot add a flag, chain a second command or choose another program. To see
 * everything the application can execute, read one array.
 *
 * Only the two Apache commands need root. An example sudoers entry:
 *
 *     provisioner ALL=(root) NOPASSWD: /usr/sbin/apachectl configtest, /usr/bin/systemctl reload apache2
 *
 * Run the provisioning worker as that dedicated user, not as the web user. It
 * can write Apache config, which is a powerful permission in its own right.
 */

namespace App\Services\Shell;

use App\Support\Hostname;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

class CommandRunner
{
    private const CERTBOT_DIRECTORIES = [
        '--config-dir', '{base_path}/config',
        '--work-dir', '{base_path}/work',
        '--logs-dir', '{base_path}/logs',
    ];

    /** @var array<string, array{timeout: int, command: list<string>}> */
    private const ALLOWED = [
        'apache.configtest' => [
            'timeout' => 15,
            'command' => ['sudo', '-n', '/usr/sbin/apachectl', 'configtest'],
        ],
        'apache.reload' => [
            'timeout' => 15,
            'command' => ['sudo', '-n', '/usr/bin/systemctl', 'reload', 'apache2'],
        ],
        'certbot.issue' => [
            'timeout' => 150,
            'command' => [
                '/usr/bin/certbot', 'certonly', '--webroot',
                '--webroot-path', '{webroot}',
                '--cert-name', '{domain}',
                '--domain', '{domain}',
                '--server', '{server}',
                '--email', '{email}',
                '--agree-tos', '--non-interactive', '--keep-until-expiring',
                ...self::CERTBOT_DIRECTORIES,
            ],
        ],
        'certbot.renew' => [
            'timeout' => 150,
            // Without the last flag, a non-interactive renewal first sleeps for
            // up to several minutes, which would run into our timeout.
            'command' => [
                '/usr/bin/certbot', 'renew',
                '--cert-name', '{domain}',
                '--non-interactive',
                ...self::CERTBOT_DIRECTORIES,
                '--no-random-sleep-on-renew',
            ],
        ],
        'certbot.delete' => [
            'timeout' => 30,
            'command' => [
                '/usr/bin/certbot', 'delete',
                '--cert-name', '{domain}',
                '--non-interactive',
                ...self::CERTBOT_DIRECTORIES,
            ],
        ],
    ];

    /** @param  array<string, string>  $arguments  Values for the {blanks}. */
    public function run(string $name, array $arguments = []): CommandResult
    {
        $allowed = self::ALLOWED[$name]
            ?? throw new InvalidArgumentException("Command [{$name}] is not on the allowlist.");

        $blanks = [];

        foreach ($arguments as $key => $value) {
            $this->assertSafe($key, $value);
            $blanks['{'.$key.'}'] = $value;
        }

        $command = array_map(fn (string $part) => strtr($part, $blanks), $allowed['command']);

        if (preg_grep('/\{[a-z_]+\}/', $command) !== []) {
            throw new InvalidArgumentException("Command [{$name}] is missing an argument.");
        }

        try {
            // Passing an array, not a string, means every element is escaped and
            // reaches the program as one argument. No shell interprets it.
            $process = Process::timeout($allowed['timeout'])->run($command);
        } catch (ProcessTimedOutException) {
            // 124 is the conventional exit code for a timeout.
            return new CommandResult(124, "Command [{$name}] timed out after {$allowed['timeout']} seconds.");
        }

        return new CommandResult(
            $process->exitCode() ?? 1,
            trim($process->output()."\n".$process->errorOutput()),
        );
    }

    /**
     * Escaping stops a value from becoming a second command, but not from being
     * read as an option if it starts with a dash. So each value must also look
     * like the kind of thing it claims to be.
     */
    private function assertSafe(string $key, string $value): void
    {
        $safe = match ($key) {
            'domain' => Hostname::isValid($value),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false && ! str_starts_with($value, '-'),
            'server' => str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false,
            'webroot', 'base_path' => preg_match('#\A(?:/[A-Za-z0-9._-]+)+\z#', $value) === 1 && ! str_contains($value, '..'),
            default => false,
        };

        if (! $safe) {
            throw new InvalidArgumentException("Unsafe value for command argument [{$key}].");
        }
    }
}
