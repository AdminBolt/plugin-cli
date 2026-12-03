<?php

declare(strict_types=1);

namespace AdminBolt\PluginCli\Tests;

use AdminBolt\PluginCli\Command\PanelCommand;
use AdminBolt\PluginCli\Console\Input;
use AdminBolt\PluginCli\Console\Output;
use AdminBolt\PluginCli\Docker\Docker;
use PHPUnit\Framework\TestCase;

/**
 * `bolt-plugin panel`, against a Docker that records what it was asked and
 * answers like an engine would. What matters is the docker invocations: the
 * container has to be one systemd can run in, the installer has to be the
 * public one, and the plugin has to land where the panel looks, without its
 * secrets.
 */
final class PanelTest extends TestCase
{
    private string $directory;

    /** @var resource */
    private $out;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/bolt-plugin-panel-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/vendor/acme/var', 0o755, true);
        mkdir($this->directory . '/var/logs', 0o755, true);
        mkdir($this->directory . '/.git', 0o755, true);
        file_put_contents($this->directory . '/runtime.json', '{"api":{"secret":"s"}}');
        file_put_contents($this->directory . '/.env', 'SECRET=1');
        file_put_contents($this->directory . '/plugin.json', json_encode([
            'id' => 'acme-dns',
            'name' => 'Acme DNS',
            'version' => '1.0.0',
            'runtime' => ['entrypoint' => 'public/index.php', 'transport' => 'http'],
        ]));
        $this->out = fopen('php://memory', 'w+b');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    private function panel(FakeDocker $docker, array $argv): int
    {
        return (new PanelCommand($docker))->run(
            new Input([...$argv, '--path', $this->directory], PanelCommand::valueOptions()),
            new Output($this->out, $this->out, decorated: false),
        );
    }

    private function printed(): string
    {
        rewind($this->out);

        return (string) stream_get_contents($this->out);
    }

    public function test_without_docker_it_says_so(): void
    {
        $docker = new FakeDocker(engine: false);

        $this->assertSame(1, $this->panel($docker, ['up']));
        $this->assertStringContainsString('Docker is not running', $this->printed());
    }

    public function test_the_first_start_needs_an_email_for_the_trial_license(): void
    {
        $docker = new FakeDocker();

        $this->assertSame(1, $this->panel($docker, ['up']));
        $this->assertStringContainsString('--email=you@example.com', $this->printed());
        $this->assertNull($docker->streamed('install.sh'));
    }

    public function test_up_builds_runs_installs_copies_the_plugin_and_prints_a_local_link(): void
    {
        $docker = new FakeDocker();

        $this->assertSame(0, $this->panel($docker, ['up', '--email=dev@example.test', '--port=9443']));

        // The image, for x86_64: the panel's packages exist only for it.
        $this->assertNotNull($docker->streamed('build'));
        $this->assertContains('linux/amd64', $docker->streamed('build'));

        // A container systemd can run as PID 1 in, on localhost only.
        $run = $docker->captured('run');
        $this->assertNotNull($run);
        foreach (['--privileged', '--cgroupns=host', '/sys/fs/cgroup:/sys/fs/cgroup:rw', '127.0.0.1:9443:8443', 'adminbolt.port=9443'] as $expected) {
            $this->assertContains($expected, $run, $expected);
        }

        // The public installer, with the trial license email.
        $install = implode(' ', (array) $docker->streamed('exec'));
        $this->assertStringContainsString(PanelCommand::INSTALLER, $install);
        $this->assertStringContainsString("'--email=dev@example.test'", $install);

        // The plugin where the panel looks, without what must not travel.
        [$directory, $entries, $container, $exec] = $docker->piped;
        $this->assertSame($this->directory, $directory);
        $this->assertSame(PanelCommand::CONTAINER, $container);
        $this->assertSame(['plugin.json', 'vendor'], $entries);
        $this->assertStringContainsString("'/usr/local/bolt/plugins/acme-dns'", $exec[2]);
        // What the panel wrote there itself survives a sync.
        $this->assertStringContainsString('! -name var ! -name runtime.json', $exec[2]);

        $this->assertStringContainsString('https://localhost:9443/sso/abc', $this->printed());
    }

    public function test_an_invalid_plugin_is_not_copied(): void
    {
        file_put_contents($this->directory . '/plugin.json', json_encode(['id' => 'Not Valid']));
        $docker = new FakeDocker(installed: true, state: 'running');

        $this->assertSame(1, $this->panel($docker, ['sync']));
        $this->assertNull($docker->piped);
        $this->assertStringContainsString('Not copying an invalid plugin', $this->printed());
    }

    public function test_sync_and_login_need_a_running_panel(): void
    {
        $this->assertSame(1, $this->panel(new FakeDocker(), ['sync']));
        $this->assertStringContainsString('`bolt-plugin panel up` starts it', $this->printed());
    }

    public function test_status_and_unknown_commands(): void
    {
        $this->assertSame(0, $this->panel(new FakeDocker(), ['status']));
        $this->assertStringContainsString('No panel yet', $this->printed());

        $this->assertSame(1, $this->panel(new FakeDocker(), ['launch']));
        $this->assertStringContainsString('bolt-plugin panel destroy', $this->printed());
    }
}

/**
 * Answers like a Docker engine with no image and no container yet, which
 * then come to exist as the command creates them.
 */
final class FakeDocker extends Docker
{
    /** @var list<list<string>> */
    public array $captures = [];

    /** @var list<list<string>> */
    public array $streams = [];

    /** @var array{0: string, 1: list<string>, 2: string, 3: list<string>}|null */
    public ?array $piped = null;

    public function __construct(
        private readonly bool $engine = true,
        private bool $installed = false,
        private ?string $state = null,
        private bool $image = false,
    ) {
    }

    public function capture(array $args): array
    {
        $this->captures[] = $args;

        return match (true) {
            $args[0] === 'version' => ['code' => $this->engine ? 0 : 1, 'out' => ''],
            $args[0] === 'image' => ['code' => $this->image ? 0 : 1, 'out' => ''],
            $args[0] === 'inspect' && str_contains($args[2], 'Labels') => ['code' => $this->state === null ? 1 : 0, 'out' => "9443\n"],
            $args[0] === 'inspect' => $this->state === null ? ['code' => 1, 'out' => 'No such object'] : ['code' => 0, 'out' => $this->state . "\n"],
            $args[0] === 'run' => $this->started(),
            in_array('is-system-running', $args, true) => ['code' => 0, 'out' => "running\n"],
            in_array('test', $args, true) => ['code' => $this->installed ? 0 : 1, 'out' => ''],
            in_array('admin-sso-generate', $args, true) => ['code' => 0, 'out' => "SSO URL:\nhttps://panel.bolt.test:8443/sso/abc\n"],
            default => ['code' => 0, 'out' => ''],
        };
    }

    public function stream(array $args): int
    {
        $this->streams[] = $args;

        if ($args[0] === 'build') {
            $this->image = true;
        }

        if ($args[0] === 'exec' && str_contains(implode(' ', $args), 'install.sh')) {
            $this->installed = true;
        }

        return 0;
    }

    public function pipeDirectory(string $directory, array $entries, string $container, array $execArgs): int
    {
        $this->piped = [$directory, $entries, $container, $execArgs];

        return 0;
    }

    /** @return list<string>|null */
    public function captured(string $first): ?array
    {
        foreach ($this->captures as $args) {
            if ($args[0] === $first) {
                return $args;
            }
        }

        return null;
    }

    /** @return list<string>|null */
    public function streamed(string $needle): ?array
    {
        foreach ($this->streams as $args) {
            if ($args[0] === $needle || str_contains(implode(' ', $args), $needle)) {
                return $args;
            }
        }

        return null;
    }

    /** @return array{code: int, out: string} */
    private function started(): array
    {
        $this->state = 'running';

        return ['code' => 0, 'out' => "abc123\n"];
    }
}
