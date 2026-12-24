<?php

declare(strict_types=1);

const INTEGRATION_PRESETS = [
    'web' => 0,
    'full' => 1,
    'api' => 2,
    'cli' => 3,
    'websocket' => 4,
];

/** Invoke the public installer once in a disposable project with fixed answers. */
function installPreset(string $project, string $preset): void
{
    if (!array_key_exists($preset, INTEGRATION_PRESETS)) {
        throw new InvalidArgumentException('Unknown installer preset: ' . $preset);
    }
    if (!chdir($project)) {
        throw new RuntimeException('Cannot enter preset project: ' . $project);
    }
    require $project . '/installer/Installer.php';
    $io = $preset === 'web'
        ? new Composer\IO\NullIO()
        : new class (INTEGRATION_PRESETS[$preset]) extends Composer\IO\NullIO {
            public function __construct(private readonly int $preset)
            {
            }

            public function isInteractive(): bool
            {
                return true;
            }

            /** @param string $question */
            public function ask(mixed $question, mixed $default = null): mixed
            {
                return str_starts_with($question, 'Choose application preset') ? (string) $this->preset : $default;
            }
        };
    $composer = Composer\Factory::create($io, disablePlugins: true, disableScripts: true);
    Installer::install(new Composer\Script\Event('post-root-package-install', $composer, $io));
}

/**
 * Check that the installer actually selected the requested preset and finished cleanup.
 * @return array{require:array<string,string>, ...}
 */
function verifyPreset(string $project, string $preset): array
{
    $manifest = readJson($project . '/composer.json');
    $requirements = stringMap($manifest['require'] ?? null, 'require');
    $manifest['require'] = $requirements;
    $hasHttp = in_array($preset, ['web', 'full', 'api'], true);
    $hasCqrs = $hasHttp;

    $expectedPackages = [
        'componenta/validation' => true,
        'componenta/validation-app' => true,
        'componenta/app-http' => $hasHttp,
        'componenta/http-psr-nyholm' => $hasHttp,
        'componenta/templater-app' => in_array($preset, ['web', 'full'], true),
        'componenta/cqrs-app' => $hasCqrs,
        'componenta/cqrs-policy' => $hasCqrs,
        'componenta/auth-app' => $preset === 'full',
        'componenta/auth-session-http' => $preset === 'full',
        'componenta/cycle-app' => $preset === 'full',
        'componenta/websocket-app' => $preset === 'websocket',
    ];
    foreach ($expectedPackages as $package => $expected) {
        if (isset($requirements[$package]) !== $expected) {
            throw new RuntimeException('Unexpected ' . $package . ' requirement in the ' . $preset . ' preset.');
        }
    }
    if (isset(jsonArray($manifest['scripts'] ?? [], 'scripts')['post-root-package-install'])
        || isset($manifest['repositories'])
        || is_dir($project . '/installer')
        || !is_file($project . '/tests/SmokeTest.php')) {
        throw new RuntimeException('Installer did not finish generating the ' . $preset . ' preset.');
    }

    return $manifest;
}


/**
 * Build and smoke-test an installed preset with its generated provider list.
 * @param array<array-key, mixed> $manifest
 * @param callable(list<string>, string, string): mixed $composer
 * @return array{providers:int, generation:string, tests:array{tests:int, assertions:int, failures:int, errors:int, skipped:int}}
 */
function testInstalledPreset(
    string $project, array $manifest, callable $composer, string $log, string $junit,
): array {
    $extra = jsonArray($manifest['extra'] ?? null, 'extra');
    $componenta = jsonArray($extra['componenta'] ?? null, 'extra.componenta');
    $providerFile = $project . '/' . jsonString($componenta['config-providers-file'] ?? null, 'config-providers-file');
    $providers = require $providerFile;
    if (!is_array($providers) || $providers === []) {
        throw new RuntimeException('Composer did not generate the provider list.');
    }
    command([PHP_BINARY, 'bin/console.php', 'app:build', '--no-ansi'], $project, $log);
    $generation = jsonString(readJson($project . '/var/cache/build/current.json')['generation'] ?? null, 'generation');
    if (preg_match('/\A[a-f0-9]+\z/D', $generation) !== 1
        || !is_file($project . '/var/cache/build/generations/' . $generation . '/_manifest.php')) {
        throw new RuntimeException('App build did not publish a build generation.');
    }
    command([PHP_BINARY, 'bin/console.php', 'list', '--no-ansi'], $project, $log);
    $requirements = stringMap($manifest['require'] ?? null, 'require');
    if (isset($requirements['componenta/app-http'])) {
        $format = isset($requirements['componenta/templater-app']) ? 'html' : 'json';
        command([PHP_BINARY, __DIR__ . '/http-smoke.php', $format], $project, $log, environmentOverrides: [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_DISCOVERY_SOURCE' => 'false',
        ]);
    }
    $composer(['test', '--no-interaction', '--no-ansi', '--', '--colors=never', '--log-junit=' . $junit], $project, $log);
    $tests = junitSummary($junit);
    if ($tests['tests'] <= $tests['skipped'] || $tests['failures'] !== 0 || $tests['errors'] !== 0) {
        throw new RuntimeException('The generated application did not pass any smoke tests.');
    }

    return ['providers' => count($providers), 'generation' => $generation, 'tests' => $tests];
}

function sourcePresetName(string $preset, bool $preferLowest): string
{
    return $preset . ($preferLowest ? '-source-only-lowest' : '-source-only');
}

/**
 * Install and build with the same sources already captured by the source gate.
 * @param list<string> $requirements
 * @return array{passed:true, sources:array<string, array{version:string,sha:string,snapshotSha256:string}>, ...}
 */
function testSourcePreset(
    string $work, string $preset, string $inventoryFile, array $requirements, string $log, bool $preferLowest = false,
): array {
    $generator = [PHP_BINARY, __DIR__ . '/generate-preset.php', $work, $preset, $inventoryFile, '--source-only'];
    $update = ['update', '--no-interaction', '--no-progress', '--prefer-dist', '--no-ansi'];
    if ($preferLowest) {
        $generator[] = '--prefer-lowest';
        $update[] = '--prefer-lowest';
        $update[] = '--prefer-stable';
    }
    command($generator, $work, $log);
    $presetName = sourcePresetName($preset, $preferLowest);
    $project = $work . '/presets/' . $presetName;
    $composer = static fn (array $args, string $cwd, string $log): array =>
        command(composerCommand(...stringList($args, 'Composer arguments')), $cwd, $log);
    $composer($update, $project, $log);
    $composer(['check-platform-reqs', '--no-interaction', '--no-ansi'], $project, $log);
    $manifest = readJson($project . '/composer.json');
    $lock = readJson($project . '/composer.lock');
    $locked = array_column(verifyNativeCqrsLock($lock), null, 'name');
    $installed = composerPackages(readJson($project . '/vendor/composer/installed.json'));
    $snapshots = jsonArray(readJson($work . '/source-lock.json')['sources'] ?? null, 'sources');
    $packages = [];
    foreach ($installed as $package) {
        $name = $package['name'];
        if (!str_starts_with($name, 'componenta/')) {
            continue;
        }
        $snapshot = sourceSnapshot($snapshots[$name] ?? null, $name);
        $short = substr($name, strlen('componenta/'));
        $source = realpath($work . '/sources/' . $short);
        $installation = realpath($project . '/vendor/composer/' . jsonString($package['install-path'] ?? null, 'install-path'));
        if (($package['dist']['type'] ?? null) !== 'path' || $source === false || $source !== $installation
            || $package['version'] !== $snapshot['projectedVersion']
            || ($locked[$name]['version'] ?? null) !== $package['version']
            || !isset($package['dist']['reference'])
            || ($locked[$name]['dist']['reference'] ?? null) !== $package['dist']['reference']) {
            throw new RuntimeException('Expected an installed pinned source for ' . $name . '.');
        }
        $packages[$name] = [
            'version' => $package['version'],
            'sha' => $snapshot['sha'],
            'snapshotSha256' => $snapshot['snapshotSha256'],
        ];
    }
    foreach ($requirements as $name) {
        if (!isset($packages[$name])) {
            throw new RuntimeException('Source-only preset did not install the candidate ' . $name . '.');
        }
    }

    return [
        'passed' => true,
        'sources' => $packages,
        'composerLockSha256' => hash_file('sha256', $project . '/composer.lock'),
        ...testInstalledPreset($project, $manifest, $composer, $log, $work . '/logs/' . $presetName . '.xml'),
    ];
}
