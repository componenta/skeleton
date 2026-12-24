<?php

declare(strict_types=1);

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

/** Exercise the public installer in its own disposable project directory. */
if (!isset($argv[1], $argv[2])) {
    throw new InvalidArgumentException('Expected a workspace and preset name.');
}
[, $workspace, $preset] = $argv;
if (!array_key_exists($preset, INTEGRATION_PRESETS)) {
    throw new InvalidArgumentException('Unsupported preset gate.');
}
require $workspace . '/vendor/autoload.php';

$inventory = readJson($argv[3] ?? (__DIR__ . '/sources.json'));
$sources = inventorySources($inventory);
$sourceOnly = ($argv[4] ?? null) === '--source-only';
$preferLowest = ($argv[5] ?? null) === '--prefer-lowest';
$source = $workspace . '/sources/skeleton';
$target = $workspace . '/presets/' . ($sourceOnly ? sourcePresetName($preset, $preferLowest) : $preset);
if (file_exists($target)) {
    throw new RuntimeException('Preset target must be a new directory.');
}
mkdir($target, 0755, true);
$entries = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $entry) use ($source): bool {
            $path = substr(filesystemPath($entry->getPathname()), strlen($source) + 1);

            return !in_array($path, ['vendor', '.git', '.phpunit.cache', 'integration/.work'], true);
        },
    ),
    RecursiveIteratorIterator::SELF_FIRST,
);
foreach ($entries as $entry) {
    if (!$entry instanceof SplFileInfo) {
        throw new RuntimeException('Invalid preset directory entry.');
    }
    $path = $target . substr(filesystemPath($entry->getPathname()), strlen($source));
    if ($entry->isLink()) {
        $link = readlink($entry->getPathname());
        if ($link === false || !symlink($link, $path)) {
            throw new RuntimeException('Cannot copy preset link ' . $path);
        }
    } elseif ($entry->isDir()) {
        mkdir($path, 0755, true);
    } else {
        copy($entry->getPathname(), $path);
    }
}

installPreset($target, $preset);
$generated = verifyPreset($target, $preset);
$nyholm = 'componenta/http-psr-nyholm';
if (isset($generated['require'][$nyholm])
    && $generated['require'][$nyholm] !== stringMap(readJson($source . '/composer.json')['require'] ?? null, 'require')[$nyholm]) {
    throw new RuntimeException('The generated preset uses a different Nyholm adapter version than Skeleton.');
}
copy($target . '/composer.json', $target . '/composer.generated.json');

$published = presetReleases($sources);
if ($sourceOnly) {
    $requirements = sourcePresetRequirements($inventory)[$preset]
        ?? throw new RuntimeException('No source-only configuration for the ' . $preset . ' preset.');
    $generated['require'] = sourceRequirements($generated['require'], $sources, $requirements);
    $published = [];
}
foreach ($published as $name => $release) {
    if (isset($generated['require'][$name])) {
        $generated['require'][$name] = intersection([$generated['require'][$name], $release['version']]);
    }
}
$workspaceManifest = readJson($workspace . '/composer.json');
$repositories = jsonArray($workspaceManifest['repositories'] ?? null, 'repositories');
$repository = jsonArray($repositories[0] ?? null, 'source repository');
$generated['repositories'] = [[
    'type' => 'path', 'url' => $workspace . '/sources/*',
    'options' => jsonArray($repository['options'] ?? null, 'source repository options'),
    'exclude' => array_keys($published),
]];
file_put_contents($target . '/composer.json', json_encode($generated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Generated ' . $preset . ' using the public Installer::install entry point.' . "\n";
