<?php

declare(strict_types=1);

namespace AdminBolt\PluginCli\Command;

use AdminBolt\Plugin\Manifest;
use AdminBolt\PluginCli\Console\Input;
use AdminBolt\PluginCli\Console\Output;
use AdminBolt\PluginCli\Docker\Docker;

/**
 * A test AdminBolt panel on the developer's own machine, in Docker.
 *
 * One container plays a whole AdminBolt server: AlmaLinux 9 with systemd,
 * and the panel installed by the public installer on first start, the same
 * one administrators run. The plugin is copied in rather than mounted, so
 * the panel can own and run it exactly as on a server without touching the
 * developer's files; `panel sync` copies it again after a change.
 */
final class PanelCommand extends Command
{
    public const CONTAINER = 'bolt-plugin-panel';

    public const IMAGE = 'bolt-plugin-panel:local';

    public const INSTALLER = 'https://get.adminbolt.com/install.sh';

    public const PLUGINS = '/usr/local/bolt/plugins';

    /**
     * Top-level names never copied into the panel: secrets, state, and what
     * the panel writes there itself. Only at the plugin's root: vendor/ can
     * hold a var/ of its own.
     */
    public const NEVER_COPY = ['.git', 'var', 'runtime.json', '.env', 'build', 'node_modules', '.DS_Store', '.phpunit.result.cache'];

    private const SUBCOMMANDS = [
        'up' => 'Create the panel if needed, start it, and copy the plugin in',
        'sync' => 'Copy the plugin into the panel again after a change',
        'login' => 'Print a one-time sign-in link to the admin panel',
        'logs' => "Follow the plugin's own log in the panel",
        'shell' => 'Open a root shell on the panel server',
        'status' => 'Say whether the panel exists, runs and is installed',
        'stop' => 'Stop the panel; up starts it again as it was',
        'destroy' => 'Delete the panel and everything in it',
    ];

    public function __construct(private readonly Docker $docker = new Docker())
    {
    }

    public static function name(): string
    {
        return 'panel';
    }

    public static function description(): string
    {
        return 'Run a test AdminBolt panel in Docker with your plugin in it';
    }

    public static function valueOptions(): array
    {
        return ['path', 'email', 'port', 'source'];
    }

    public function run(Input $input, Output $output): int
    {
        $sub = $input->argument(0) ?? 'up';

        if (!isset(self::SUBCOMMANDS[$sub])) {
            $output->failure(sprintf('Unknown panel command "%s".', $sub));
            $output->heading('Panel commands');

            foreach (self::SUBCOMMANDS as $name => $what) {
                $output->line(sprintf('  bolt-plugin panel %-8s %s', $name, $what));
            }

            return self::FAILURE;
        }

        if ($this->docker->capture(['version', '--format', '{{.Server.Version}}'])['code'] !== 0) {
            $output->failure('Docker is not running. Start Docker Desktop (or your Docker engine) and try again.');

            return self::FAILURE;
        }

        return match ($sub) {
            'up' => $this->up($input, $output),
            'sync' => $this->requireRunning($output) ?? $this->sync($input, $output),
            'login' => $this->requireRunning($output) ?? $this->login($input, $output),
            'logs' => $this->requireRunning($output) ?? $this->logs($input, $output),
            'shell' => $this->requireRunning($output) ?? $this->docker->stream(['exec', '-it', self::CONTAINER, 'bash', '-l']),
            'status' => $this->status($output),
            'stop' => $this->docker->stream(['stop', self::CONTAINER]),
            'destroy' => $this->destroy($output),
        };
    }

    private function up(Input $input, Output $output): int
    {
        $port = $this->port($input);

        if ($this->docker->capture(['image', 'inspect', self::IMAGE])['code'] !== 0) {
            $output->info('Building the panel server image (once)...');

            // The panel's release packages are x86_64 only; on Apple Silicon
            // Docker Desktop runs them under emulation.
            if ($this->docker->stream(['build', '--platform', 'linux/amd64', '-t', self::IMAGE, self::stubDirectory()]) !== 0) {
                $output->failure('The image did not build.');

                return self::FAILURE;
            }
        }

        $state = $this->state();

        if ($state === null) {
            $output->info(sprintf('Creating the panel server on https://localhost:%d ...', $port));

            $created = $this->docker->capture([
                'run', '-d',
                '--name', self::CONTAINER,
                '--platform', 'linux/amd64',
                '--hostname', 'panel.bolt.test',
                // systemd as PID 1, as on Docker Desktop with cgroup v2.
                '--privileged', '--cgroupns=host',
                '-v', '/sys/fs/cgroup:/sys/fs/cgroup:rw',
                '--tmpfs', '/run', '--tmpfs', '/run/lock',
                '--stop-signal', 'SIGRTMIN+3',
                '-p', sprintf('127.0.0.1:%d:8443', $port),
                '--label', 'adminbolt.port=' . $port,
                self::IMAGE,
            ]);

            if ($created['code'] !== 0) {
                $output->failure('The panel server did not start:');
                $output->line(trim($created['out']));

                return self::FAILURE;
            }
        } elseif ($state !== 'running') {
            $this->docker->capture(['start', self::CONTAINER]);
        }

        if (!$this->waitForSystemd()) {
            $output->failure('The panel server started, but systemd inside it did not come up. `bolt-plugin panel shell` and `systemctl --failed` show why.');

            return self::FAILURE;
        }

        if (!$this->installed()) {
            $installed = $this->install($input, $output);

            if ($installed !== self::SUCCESS) {
                return $installed;
            }
        }

        if (is_file($this->manifestPath($this->directory($input)))) {
            $synced = $this->sync($input, $output);

            if ($synced !== self::SUCCESS) {
                return $synced;
            }
        } else {
            $output->warn('No plugin.json here, so no plugin was copied in. Run `bolt-plugin panel sync` from your plugin directory.');
        }

        return $this->login($input, $output);
    }

    private function install(Input $input, Output $output): int
    {
        $email = $input->option('email');

        if ($email === null || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $output->failure('The first start installs AdminBolt, which needs a trial license. Give your email address:');
            $output->line('  bolt-plugin panel up --email=you@example.com');
            $output->dim('  The license server sends a link that turns the 24-hour trial into the full trial.');

            return self::FAILURE;
        }

        $args = ['--email=' . $email];
        $source = $input->option('source');

        if ($source !== null) {
            if (!in_array($source, ['stable', 'staging', 'testing'], true)) {
                $output->failure('--source is stable, staging or testing.');

                return self::FAILURE;
            }

            $args[] = '--source=' . $source;
        }

        $output->info('Installing AdminBolt with the public installer. This takes a while the first time...');

        $script = sprintf('curl -fsSL %s -o /root/install.sh && bash /root/install.sh %s', escapeshellarg(self::INSTALLER), implode(' ', array_map('escapeshellarg', $args)));

        if ($this->docker->stream(['exec', self::CONTAINER, 'bash', '-lc', $script]) !== 0 || !$this->installed()) {
            $output->failure('The installer did not finish. Its output is above; `bolt-plugin panel destroy` and `up` start again from a clean server.');

            return self::FAILURE;
        }

        $output->success('AdminBolt is installed.');

        return self::SUCCESS;
    }

    /**
     * The plugin directory, copied over what an earlier sync left, keeping
     * what the panel wrote there itself: its runtime.json and the plugin's
     * own data and logs in var/.
     */
    private function sync(Input $input, Output $output): int
    {
        $directory = $this->directory($input);
        $manifestPath = $this->manifestPath($directory);

        if (!is_file($manifestPath)) {
            $output->failure(sprintf('No %s in %s.', Manifest::FILENAME, $directory));

            return self::FAILURE;
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);
        $errors = is_array($decoded) ? Manifest::validate($decoded) : ['plugin.json is not valid JSON.'];

        if ($errors !== []) {
            $output->failure('Not copying an invalid plugin; the panel would refuse it too:');

            foreach ($errors as $error) {
                $output->bullet($error);
            }

            return self::FAILURE;
        }

        $id = (string) $decoded['id'];
        $target = self::PLUGINS . '/' . $id;

        if (!is_dir($directory . '/vendor') && is_file($directory . '/composer.json')) {
            $output->warn('There is no vendor/ directory. Run `composer install` first, or the plugin cannot start in the panel.');
        }

        $clear = sprintf(
            'mkdir -p %1$s && find %1$s -mindepth 1 -maxdepth 1 ! -name var ! -name runtime.json -exec rm -rf {} + && tar -xf - -C %1$s --no-same-owner',
            escapeshellarg($target),
        );

        $entries = array_values(array_filter(
            (array) scandir($directory),
            static fn ($name): bool => is_string($name) && !in_array($name, ['.', '..', ...self::NEVER_COPY], true) && !str_starts_with($name, '._'),
        ));

        if ($this->docker->pipeDirectory($directory, $entries, self::CONTAINER, ['sh', '-c', $clear]) !== 0) {
            $output->failure('The plugin could not be copied into the panel.');

            return self::FAILURE;
        }

        $output->success(sprintf('%s is in the panel at %s.', $id, $target));
        $output->dim('  Open Plugins in the admin panel to review what it asks for and install it, as an administrator would.');
        $output->dim('  After a change: `bolt-plugin panel sync`. Anything new in plugin.json waits on Plugins for your approval.');

        return self::SUCCESS;
    }

    private function login(Input $input, Output $output): int
    {
        $answer = $this->docker->capture(['exec', self::CONTAINER, 'bolt-cli', 'admin-sso-generate']);

        if ($answer['code'] !== 0 || preg_match_all('#https?://\S+#', $answer['out'], $matches) === 0) {
            $output->failure('No sign-in link came back:');
            $output->line(trim($answer['out']));

            return self::FAILURE;
        }

        // The link names the server's own hostname; the browser reaches it
        // through the port published on localhost.
        $link = (string) preg_replace('#^https?://[^/]+#', 'https://localhost:' . $this->publishedPort($input), (string) end($matches[0]));

        $output->heading('Admin panel');
        $output->line('  ' . $link);
        $output->dim('  One-time link. `bolt-plugin panel login` prints a new one. The certificate is self-signed.');

        return self::SUCCESS;
    }

    private function logs(Input $input, Output $output): int
    {
        $manifestPath = $this->manifestPath($this->directory($input));
        $decoded = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;

        if (!is_array($decoded) || !is_string($decoded['id'] ?? null)) {
            $output->failure('Run this from your plugin directory, or give --path.');

            return self::FAILURE;
        }

        $logs = self::PLUGINS . '/' . $decoded['id'] . '/var/logs';

        return $this->docker->stream(['exec', '-it', self::CONTAINER, 'sh', '-c', sprintf('mkdir -p %1$s; tail -n 50 -F %1$s/*.log', escapeshellarg($logs))]);
    }

    private function status(Output $output): int
    {
        $state = $this->state();

        if ($state === null) {
            $output->line('No panel yet. `bolt-plugin panel up --email=you@example.com` creates one.');

            return self::SUCCESS;
        }

        $output->line(sprintf('Panel server: %s, on https://localhost:%d', $state, $this->publishedPort(null)));

        if ($state === 'running') {
            $output->line('AdminBolt: ' . ($this->installed() ? 'installed' : 'not installed yet'));
        }

        return self::SUCCESS;
    }

    private function destroy(Output $output): int
    {
        if ($this->state() === null) {
            $output->line('There is no panel to delete.');

            return self::SUCCESS;
        }

        $this->docker->capture(['rm', '-f', self::CONTAINER]);
        $output->success('The panel is deleted. `bolt-plugin panel up` makes a new one.');

        return self::SUCCESS;
    }

    private function requireRunning(Output $output): ?int
    {
        if ($this->state() === 'running' && $this->installed()) {
            return null;
        }

        $output->failure('The panel is not running. `bolt-plugin panel up` starts it.');

        return self::FAILURE;
    }

    /** The container's state (running, exited...), or null when there is none. */
    private function state(): ?string
    {
        $answer = $this->docker->capture(['inspect', '-f', '{{.State.Status}}', self::CONTAINER]);

        return $answer['code'] === 0 ? trim($answer['out']) : null;
    }

    private function installed(): bool
    {
        return $this->docker->capture(['exec', self::CONTAINER, 'test', '-e', '/usr/local/bolt/web/artisan'])['code'] === 0;
    }

    private function waitForSystemd(): bool
    {
        for ($i = 0; $i < 60; $i++) {
            $answer = $this->docker->capture(['exec', self::CONTAINER, 'systemctl', 'is-system-running']);

            if (in_array(trim($answer['out']), ['running', 'degraded'], true)) {
                return true;
            }

            usleep(500_000);
        }

        return false;
    }

    private function port(Input $input): int
    {
        $port = (int) ($input->option('port') ?? 8443);

        return $port > 0 && $port < 65536 ? $port : 8443;
    }

    /** The port the existing container was created with, else --port. */
    private function publishedPort(?Input $input): int
    {
        $answer = $this->docker->capture(['inspect', '-f', '{{index .Config.Labels "adminbolt.port"}}', self::CONTAINER]);
        $port = (int) trim($answer['out']);

        return $answer['code'] === 0 && $port > 0 ? $port : ($input === null ? 8443 : $this->port($input));
    }

    /** Only --path: the first argument here is the panel command. */
    private function directory(Input $input): string
    {
        return rtrim($input->option('path') ?? (getcwd() ?: '.'), '/');
    }

    private static function stubDirectory(): string
    {
        return dirname(__DIR__, 2) . '/stubs/panel';
    }
}
