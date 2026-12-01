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

            public function ask($question, $default = null)
            {
                return str_starts_with($question, 'Choose application preset') ? (string) $this->preset : $default;
            }
        };
    $composer = Composer\Factory::create($io, disablePlugins: true, disableScripts: true);
    Installer::install(new Composer\Script\Event('post-root-package-install', $composer, $io));
}

/** Check that the installer actually selected the requested preset and finished cleanup. */
function verifyPreset(string $project, string $preset): array
{
    $manifest = readJson($project . '/composer.json');
    $requirements = $manifest['require'];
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
    if (isset($manifest['scripts']['post-root-package-install'])
        || isset($manifest['repositories'])
        || is_dir($project . '/installer')
        || !is_file($project . '/tests/SmokeTest.php')) {
        throw new RuntimeException('Installer did not finish generating the ' . $preset . ' preset.');
    }

    return $manifest;
}
