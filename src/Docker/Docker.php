<?php

declare(strict_types=1);

namespace AdminBolt\PluginCli\Docker;

/**
 * The docker command line, and nothing cleverer: every call is one docker
 * invocation with its arguments escaped, so what `bolt-plugin panel` does is
 * what a developer would type.
 *
 * Separate so the command can be tested without a Docker engine.
 */
class Docker
{
    /**
     * Run and capture.
     *
     * @param list<string> $args
     * @return array{code: int, out: string}
     */
    public function capture(array $args): array
    {
        $process = proc_open(['docker', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return ['code' => 127, 'out' => ''];
        }

        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'out' => $out];
    }

    /**
     * Run with the terminal attached, for output a developer wants to watch
     * (an image build, the installer).
     *
     * @param list<string> $args
     */
    public function stream(array $args): int
    {
        $process = proc_open(['docker', ...$args], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

        return is_resource($process) ? proc_close($process) : 127;
    }

    /**
     * Pack entries of a directory with tar and feed them to a command in the
     * container.
     *
     * The entries are named one by one rather than excluded by pattern,
     * because the two tars disagree on what a pattern matches: macOS's
     * would drop vendor/x/var along with a top-level var/.
     *
     * @param list<string> $entries top-level names in $directory to send
     * @param list<string> $execArgs what `docker exec -i <container>` runs
     */
    public function pipeDirectory(string $directory, array $entries, string $container, array $execArgs): int
    {
        // No extended attributes, and no AppleDouble ._ files on macOS: they
        // mean nothing on the server and GNU tar warns about every one.
        $tar = ['tar', '-C', $directory, '--no-xattrs', '--exclude=.DS_Store', '--exclude=._*', '-cf', '-', '--', ...$entries];
        $exec = ['docker', 'exec', '-i', $container, ...$execArgs];

        $command = implode(' ', array_map('escapeshellarg', $tar)) . ' | ' . implode(' ', array_map('escapeshellarg', $exec));
        $process = proc_open(['sh', '-c', 'set -o pipefail 2>/dev/null; COPYFILE_DISABLE=1 ' . $command], [1 => STDOUT, 2 => STDERR], $pipes);

        return is_resource($process) ? proc_close($process) : 127;
    }
}
