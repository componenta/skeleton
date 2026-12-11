<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

function stableVersion(string $version): bool
{
    return preg_match('/\Av?(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/D', $version) === 1;
}

/** @return array<string, array> */
function verifyReleaseLock(array $lock, array $installed, ?array $catalog): array
{
    verifyNativeCqrsLock($lock);
    if ($catalog === null && (($lock['minimum-stability'] ?? 'stable') !== 'stable'
        || ($lock['stability-flags'] ?? []) !== [] || ($lock['aliases'] ?? []) !== [])) {
        throw new RuntimeException('Expected Composer to resolve the published graph at stable stability without aliases.');
    }

    $installations = array_column($installed['packages'], null, 'name');
    $selected = [];
    foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? [])] as $package) {
        $name = $package['name'];
        if (!str_starts_with($name, 'componenta/')) {
            continue;
        }
        $version = $package['version'];
        $dist = $package['dist'] ?? [];
        if (!stableVersion($version) || ($dist['type'] ?? null) !== 'zip' || ($dist['url'] ?? '') === '') {
            throw new RuntimeException('Expected a stable Componenta ZIP in Composer lock: ' . $name . ' ' . $version);
        }
        $installation = $installations[$name] ?? [];
        if (($installation['version'] ?? null) !== $version
            || ($installation['installation-source'] ?? null) !== 'dist'
            || ($installation['dist'] ?? null) !== $dist) {
            throw new RuntimeException('Composer did not install the locked ZIP for ' . $name . ' ' . $version);
        }
        if ($catalog !== null) {
            $expected = $catalog[$name][$version]['dist'] ?? null;
            if ($expected === null || ($dist['reference'] ?? null) !== ($expected['reference'] ?? null)
                || $dist['url'] !== ($expected['url'] ?? null)
                || ($dist['shasum'] ?? null) !== ($expected['shasum'] ?? null)) {
                throw new RuntimeException('Composer lock differs from catalog for ' . $name . ' ' . $version);
            }
        } elseif (!str_starts_with($dist['url'], 'https://')) {
            throw new RuntimeException('Expected a published Composer ZIP URL for ' . $name . ' ' . $version);
        }
        $selected[$name] = ['version' => $version, 'reference' => $dist['reference'] ?? null];
    }

    return $selected;
}

$work = null;
$workspaceCreated = false;
$report = ['startedAt' => gmdate(DATE_ATOM), 'php' => PHP_VERSION, 'status' => 'preparing', 'presets' => []];
try {
    if (PHP_VERSION_ID < 80513) {
        throw new RuntimeException('PHP 8.5.13 or newer is required.');
    }
    $options = getopt('', ['version:', 'catalog:', 'inventory:', 'work:', 'prefer-lowest', 'help']);
    if (isset($options['help'])) {
        echo "Usage: php integration/release.php --version=X.Y.Z [--catalog=/path/to/packages.json] [--inventory=/path/to/sources.json] [--work=/new/absolute/directory] [--prefer-lowest]\n";
        exit(0);
    }
    $version = $options['version'] ?? '';
    if (!stableVersion($version)) {
        throw new RuntimeException('--version must identify one stable Skeleton release.');
    }
    $version = ltrim($version, 'v');
    $planned = null;
    if (isset($options['inventory'])) {
        $inventory = readJson($options['inventory']);
        if (($inventory['format'] ?? null) !== 1 || !is_array($inventory['sources'] ?? null)) {
            throw new RuntimeException('--inventory must point to a format 1 integration sources.json.');
        }
        $planned = $inventory['sources'];
        verifyPlannedReleaseVersions(['componenta/skeleton' => ['version' => $version]], $planned);
        $report['releaseInventorySha256'] = hash_file('sha256', $options['inventory']);
    }
    $catalog = null;
    $config = [];
    if (isset($options['catalog'])) {
        $catalogPath = realpath($options['catalog']);
        if ($catalogPath === false || basename($catalogPath) !== 'packages.json') {
            throw new RuntimeException('--catalog must point to a Composer repository packages.json.');
        }
        $catalog = readJson($catalogPath)['packages'];
        $rootDist = $catalog['componenta/skeleton'][$version]['dist'] ?? null;
        if (($rootDist['type'] ?? null) !== 'zip' || ($rootDist['shasum'] ?? '') === '') {
            throw new RuntimeException('Catalog must contain the requested Skeleton ZIP and its checksum.');
        }
        $catalogDirectory = filesystemPath(dirname($catalogPath));
        $repositoryUrl = (preg_match('/\A[A-Z]:\//iD', $catalogDirectory) === 1 ? 'file:///' : 'file://') . $catalogDirectory;
        $config['repositories'] = [
            'componenta-releases' => ['type' => 'composer', 'url' => $repositoryUrl, 'canonical' => true],
            'packagist.org' => ['type' => 'composer', 'url' => 'https://repo.packagist.org', 'exclude' => ['componenta/*']],
        ];
        $report['catalogSha256'] = hash_file('sha256', $catalogPath);
        $report['skeletonDist'] = $rootDist;
    }
    $work = newWorkspacePath($options['work'] ?? (__DIR__ . '/.work/' . gmdate('Ymd-His') . '-releases-' . bin2hex(random_bytes(4))));
    directory($work . '/logs');
    $workspaceCreated = true;
    $report['workspace'] = $work;
    $report['skeletonVersion'] = $version;
    $report['mode'] = $catalog === null ? 'packagist' : 'candidate-zips';
    $preferLowest = isset($options['prefer-lowest']);
    $report['dependencyPreference'] = $preferLowest ? 'lowest' : 'latest';

    // A dedicated Composer home excludes inherited repositories and plugin settings.
    $home = $work . '/composer-home';
    directory($home);
    if ($config !== []) {
        writeJson($home . '/config.json', $config);
    }
    $environment = ['COMPOSER_HOME' => $home];
    $composer = static fn (array $args, string $cwd, string $log): array =>
        command(composerCommand(...$args), $cwd, $log, environmentOverrides: $environment);
    $report['composer'] = trim($composer(['--version', '--no-ansi'], $work, $work . '/logs/composer.log')['output']);

    $phar = getenv('COMPONENTA_COMPOSER_PHAR');
    if ($phar !== false && $phar !== '') {
        $composerAutoload = 'phar://' . filesystemPath(realpath($phar)) . '/vendor/autoload.php';
    } else {
        $tools = $work . '/tools';
        directory($tools);
        writeJson($tools . '/composer.json', [
            'require' => ['composer/composer' => '^2.8'],
            'config' => ['allow-plugins' => false],
        ]);
        $composer(['update', '--no-interaction', '--no-progress', '--prefer-dist', '--no-scripts', '--no-ansi'], $tools, $work . '/logs/tools.log');
        $composerAutoload = $tools . '/vendor/autoload.php';
    }

    $composerOptions = ['--no-interaction', '--no-progress', '--prefer-dist', '--no-ansi'];
    $updateOptions = $preferLowest ? [...$composerOptions, '--prefer-lowest', '--prefer-stable'] : $composerOptions;
    foreach (array_keys(INTEGRATION_PRESETS) as $preset) {
        echo 'Installing ' . $preset . " from Composer ZIP distributions...\n";
        $project = $work . '/presets/' . $preset;
        $log = $work . '/logs/' . $preset . '.log';
        try {
            $create = ['create-project', 'componenta/skeleton', $project, $version, '--remove-vcs', ...$composerOptions];
            if ($preset === 'web' && !$preferLowest) {
                $composer($create, $work, $log);
            } else {
                // Composer cannot ask menu questions in a headless process.
                $composer([...$create, '--no-install', '--no-scripts'], $work, $log);
                command([PHP_BINARY, __DIR__ . '/install-preset.php', $project, $preset, $composerAutoload], $project, $log, environmentOverrides: $environment);
                $composer(['update', ...$updateOptions], $project, $log);
            }
            $manifest = verifyPreset($project, $preset);
            $composer(['check-platform-reqs', '--no-interaction', '--no-ansi'], $project, $log);
            $lock = readJson($project . '/composer.lock');
            $installed = readJson($project . '/vendor/composer/installed.json');
            $selected = verifyReleaseLock($lock, $installed, $catalog);
            if ($planned !== null) {
                verifyPlannedReleaseVersions($selected, $planned);
                if ($catalog === null) {
                    verifyPlannedReleaseReferences($selected, $planned);
                }
            }
            foreach (array_keys($manifest['require']) as $name) {
                if (str_starts_with($name, 'componenta/') && !isset($selected[$name])) {
                    throw new RuntimeException('Expected a locked Componenta dependency: ' . $name);
                }
            }
            $providerFile = $project . '/' . $manifest['extra']['componenta']['config-providers-file'];
            $providers = require $providerFile;
            if (!is_array($providers) || $providers === []) {
                throw new RuntimeException('Composer did not generate the provider list.');
            }
            command([PHP_BINARY, 'bin/console.php', 'app:build', '--no-ansi'], $project, $log);
            $generation = readJson($project . '/var/cache/build/current.json')['generation'];
            if (preg_match('/\A[a-f0-9]+\z/D', $generation) !== 1
                || !is_file($project . '/var/cache/build/generations/' . $generation . '/_manifest.php')) {
                throw new RuntimeException('App build did not publish a build generation.');
            }
            command([PHP_BINARY, 'bin/console.php', 'list', '--no-ansi'], $project, $log);
            $junit = $work . '/logs/' . $preset . '.xml';
            $composer(['test', '--no-interaction', '--no-ansi', '--', '--colors=never', '--log-junit=' . $junit], $project, $log);
            $tests = junitSummary($junit);
            if ($tests['tests'] <= $tests['skipped'] || $tests['failures'] !== 0 || $tests['errors'] !== 0) {
                throw new RuntimeException('The generated application did not pass any smoke tests.');
            }
            $report['presets'][$preset] = [
                'passed' => true,
                'packages' => count($lock['packages']),
                'developmentPackages' => count($lock['packages-dev'] ?? []),
                'componentaPackages' => $selected,
                'providers' => count($providers),
                'generation' => $generation,
                'tests' => $tests,
                'composerLockSha256' => hash_file('sha256', $project . '/composer.lock'),
            ];
            echo 'Passed ' . $preset . ' with ' . count($selected) . " Componenta ZIPs.\n";
        } catch (Throwable $error) {
            $applicationLog = $project . '/log/error.log';
            if (is_file($applicationLog)) {
                copy($applicationLog, $work . '/logs/' . $preset . '-application-error.log');
            }
            $report['presets'][$preset] = ['passed' => false, 'error' => $error->getMessage()];
            fwrite(STDERR, $preset . ': ' . $error->getMessage() . "\n");
        }
        writeJson($work . '/report.json', $report);
    }
    $report['status'] = array_all($report['presets'], static fn (array $preset): bool => $preset['passed']) ? 'passed' : 'failed';
} catch (Throwable $error) {
    $report['status'] = 'failed';
    $report['error'] = $error->getMessage();
    fwrite(STDERR, $error->getMessage() . "\n");
}
$report['finishedAt'] = gmdate(DATE_ATOM);
if ($workspaceCreated) {
    writeJson($work . '/report.json', $report);
    echo 'Report: ' . $work . "/report.json\n";
}
exit($report['status'] === 'passed' ? 0 : 1);
