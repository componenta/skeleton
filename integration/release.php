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

/**
 * @param array<array-key, mixed> $lock
 * @param array<array-key, mixed> $installed
 * @param array<array-key, mixed>|null $catalog
 * @return array<string, array{version:string, reference:?string}>
 */
function verifyReleaseLock(array $lock, array $installed, ?array $catalog): array
{
    $packages = verifyNativeCqrsLock($lock);
    if ($catalog === null && (($lock['minimum-stability'] ?? 'stable') !== 'stable'
        || ($lock['stability-flags'] ?? []) !== [] || ($lock['aliases'] ?? []) !== [])) {
        throw new RuntimeException('Expected Composer to resolve the published graph at stable stability without aliases.');
    }

    $installations = array_column(composerPackages($installed), null, 'name');
    $selected = [];
    foreach ($packages as $package) {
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
            $expected = catalogDist($catalog, $name, $version);
            if (($dist['reference'] ?? null) !== ($expected['reference'] ?? null)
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

/**
 * @param array<array-key, mixed> $catalog
 * @return array<array-key, mixed>
 */
function catalogDist(array $catalog, string $name, string $version): array
{
    $versions = jsonArray($catalog[$name] ?? null, $name);
    $package = jsonArray($versions[$version] ?? null, "$name $version");

    return jsonArray($package['dist'] ?? null, "$name $version dist");
}

$work = null;
$workspaceCreated = false;
$report = ['startedAt' => gmdate(DATE_ATOM), 'php' => PHP_VERSION, 'status' => 'preparing', 'presets' => []];
try {
    requireIntegrationPhp(PHP_VERSION_ID);
    $options = cliOptions(['version:', 'catalog:', 'inventory:', 'work:', 'prefer-lowest', 'help']);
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
        $planned = inventorySources($inventory);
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
        $catalog = jsonArray(readJson($catalogPath)['packages'] ?? null, 'catalog.packages');
        $rootDist = catalogDist($catalog, 'componenta/skeleton', $version);
        if (($rootDist['type'] ?? null) !== 'zip' || ($rootDist['shasum'] ?? '') === '') {
            throw new RuntimeException('Catalog must contain the requested Skeleton ZIP and its checksum.');
        }
        if ($planned !== null) {
            verifyPlannedReleaseReferences([
                'componenta/skeleton' => ['reference' => jsonString($rootDist['reference'] ?? null, 'Skeleton ZIP reference')],
            ], $planned);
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
        command(composerCommand(...stringList($args, 'Composer arguments')), $cwd, $log, environmentOverrides: $environment);
    $report['composer'] = trim($composer(['--version', '--no-ansi'], $work, $work . '/logs/composer.log')['output']);

    $phar = getenv('COMPONENTA_COMPOSER_PHAR');
    if ($phar !== false && $phar !== '') {
        $pharPath = realpath($phar);
        if ($pharPath === false) {
            throw new RuntimeException('Cannot locate Composer PHAR.');
        }
        $composerAutoload = 'phar://' . filesystemPath($pharPath) . '/vendor/autoload.php';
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
                verifyPlannedReleaseReferences($selected, $planned);
            }
            foreach (array_keys($manifest['require']) as $name) {
                if (str_starts_with($name, 'componenta/') && !isset($selected[$name])) {
                    throw new RuntimeException('Expected a locked Componenta dependency: ' . $name);
                }
            }
            $application = testInstalledPreset($project, $manifest, $composer, $log, $work . '/logs/' . $preset . '.xml');
            $report['presets'][$preset] = [
                'passed' => true,
                'packages' => count(composerPackages($lock)),
                'developmentPackages' => count(composerPackages($lock, 'packages-dev')),
                'componentaPackages' => $selected,
                ...$application,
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
