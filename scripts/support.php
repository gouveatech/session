<?php

declare(strict_types=1);

/*
 * Shared helpers of consumer-check.php and minimal-check.php (session package): archive the committed HEAD with `git archive` (what
 * GitHub serves as the dist ZIP of a tag, honouring export-ignore) and install it in a temporary Composer project
 * with no path or VCS repository, so only the distributed files and stable Packagist releases are used.
 */

/**
 * @param list<string> $command
 * @param array<string, string>|null $environment
 * @return array{int, string}
 */
function runCommand(array $command, string $cwd, ?array $environment = null): array
{
    // Files instead of pipes: reading one pipe to the end while the child fills the other one deadlocks (Composer
    // writes a lot to stderr).
    $stdout = (string) tempnam(sys_get_temp_dir(), 'gt-out-');
    $stderr = (string) tempnam(sys_get_temp_dir(), 'gt-err-');
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $cwd, $environment);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . $command[0] . "\n");
        exit(2);
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    $out = (string) file_get_contents($stdout) . (string) file_get_contents($stderr);
    @unlink($stdout);
    @unlink($stderr);

    return [$code, $out];
}

function failCheck(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

function composerBinary(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    failCheck('Composer was not found on PATH.');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

/**
 * Archive HEAD and install it in a fresh project requiring `$extra` besides the package itself.
 *
 * @param array<string, string> $extra
 * @return array{string, string} the work directory and the consumer project directory
 */
function installConsumer(string $root, string $label, array $extra): array
{
    $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-' . $label . '-' . bin2hex(random_bytes(4));
    if (!mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true)) {
        failCheck('Could not create the consumer directory.');
    }
    // failCheck() exits, which skips finally blocks; shutdown functions still run.
    register_shutdown_function(static function () use ($work): void {
        if (is_dir($work)) {
            removeTree($work);
        }
    });
    $zip = $work . DIRECTORY_SEPARATOR . 'session.zip';
    [$code, $out] = runCommand(['git', 'archive', '--format=zip', '--prefix=session/', '--output=' . $zip, 'HEAD'], $root);
    if ($code !== 0 || !is_file($zip)) {
        failCheck('git archive failed (commit first: uncommitted changes are not archived)', $out);
    }

    $metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($metadata) || !is_string($metadata['name'] ?? null)) {
        failCheck('composer.json is not a package definition');
    }
    $consumer = [
        'name' => 'consumer/session-' . $label,
        'repositories' => [
            ['type' => 'package', 'package' => [
                'name' => $metadata['name'],
                'version' => '0.1.1',
                'dist' => ['type' => 'zip', 'url' => $zip],
                'require' => $metadata['require'],
                'autoload' => $metadata['autoload'],
            ]],
        ],
        'require' => [$metadata['name'] => '0.1.1'] + $extra,
        'minimum-stability' => 'stable',
        'prefer-stable' => true,
        'config' => ['allow-plugins' => false],
    ];
    file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    [$code, $out] = runCommand([composerBinary(), 'install', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
    if ($code !== 0) {
        failCheck('consumer install failed', $out);
    }

    return [$work, $work . '/app'];
}

function assertDistributedFiles(string $installed): void
{
    foreach (['src/SessionManager.php', 'src/Storage/Distributed/DistributedSessionStore.php', 'src/Storage/Backend/PdoSessionBackend.php', 'src/Storage/Backend/RedisSessionBackend.php', 'README.md', 'CHANGELOG.md', 'LICENSE', 'SECURITY.md', 'docs/ARCHITECTURE.md', 'docs/THREAT-MODEL.md', 'docs/ai/README.md', 'examples/http/demo.php', 'examples/distributed/sqlite-store.php'] as $expected) {
        if (!is_file($installed . '/' . $expected)) {
            failCheck('missing distributed file: ' . $expected);
        }
    }
    foreach (['tests', '.github', 'docs/mission', 'scripts', 'phpunit.xml.dist', 'phpstan.neon', 'composer.lock'] as $excluded) {
        if (file_exists($installed . '/' . $excluded)) {
            failCheck('file excluded from the distribution was installed: ' . $excluded);
        }
    }
}

/**
 * Run an example with the default and the authoritative class map autoloader.
 *
 * @param list<array{list<string>, int, list<string>}> $runs
 */
function runExamples(string $app, string $installed, array $runs): void
{
    foreach (['default' => [], 'authoritative' => ['--classmap-authoritative']] as $mode => $flags) {
        [$code, $out] = runCommand([composerBinary(), 'dump-autoload', '--no-interaction', ...$flags], $app);
        if ($code !== 0) {
            failCheck("dump-autoload ({$mode}) failed", $out);
        }
        foreach ($runs as [$arguments, $expected, $texts]) {
            $command = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', $installed . '/' . $arguments[0], ...array_slice($arguments, 1)];
            [$code, $out] = runCommand($command, $app);
            $label = implode(' ', $arguments) . " ({$mode} autoloader)";
            if ($code !== $expected) {
                failCheck("{$label}: exit {$code}, expected {$expected}", $out);
            }
            foreach ($texts as $text) {
                if (!str_contains($out, $text)) {
                    failCheck("{$label}: expected output not found: {$text}", $out);
                }
            }
            foreach (['Warning:', 'Deprecated:', 'Notice:', 'Fatal error'] as $forbidden) {
                if (str_contains($out, $forbidden)) {
                    failCheck("{$label}: forbidden text in the output: {$forbidden}", $out);
                }
            }
            echo "ok  {$label}\n";
        }
    }
}
