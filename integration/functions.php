<?php

declare(strict_types=1);

require_once __DIR__ . '/metadata.php';

// Both CLI entry points run before Composer has checked the target platform.
function requireIntegrationPhp(int $versionId): void
{
    if ($versionId < 80513) {
        throw new RuntimeException('PHP 8.5.13 or newer is required.');
    }
}

function readContents(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }

    return $contents;
}

/** @return array<array-key, mixed> */
function readJson(string $path): array
{
    $value = json_decode(readContents($path), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($value)) {
        throw new RuntimeException('Expected a JSON object in ' . $path);
    }

    return $value;
}

/** @param array<array-key, mixed> $value */
function writeJson(string $path, array $value): void
{
    if (file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException('Cannot write ' . $path);
    }
}

/**
 * Composer installs dev requirements only for the root project.
 * @param array<array-key, mixed> $manifest
 * @param array<array-key, mixed> $sources
 * @param array<string, array<array-key, mixed>> $packages
 * @param array<string, string> $overrides
 * @return array<string, string>
 */
function integrationVersions(array $manifest, array $sources, array $packages, array $overrides = []): array
{
    $pending = array_keys(stringMap((array) ($manifest['require'] ?? []), 'require')
        + stringMap((array) ($manifest['require-dev'] ?? []), 'require-dev'));
    $versions = [];
    while ($pending !== []) {
        $name = array_pop($pending);
        if (!str_starts_with($name, 'componenta/') || isset($versions[$name])) {
            continue;
        }
        $source = $sources[$name] ?? null;
        if (!is_array($source) || !is_string($source['version'] ?? null) || !isset($packages[$name])) {
            throw new RuntimeException('Missing source or manifest for ' . $name . '.');
        }
        $versions[$name] = $overrides[$name] ?? $source['version'];
        foreach (stringMap($packages[$name]['require'] ?? [], "$name.require") as $dependency => $_) {
            $pending[] = $dependency;
        }
    }
    foreach ($overrides as $name => $version) {
        if (!isset($versions[$name]) || !preg_match('/\A\d+\.\d+\.\d+\z/D', $version)) {
            throw new RuntimeException('Invalid or unused integration version override for ' . $name . '.');
        }
    }
    ksort($versions);

    return $versions;
}

/**
 * Check standalone path repositories before the shared Composer graph can mask stale versions.
 * @param array<array-key, mixed> $inventory
 * @param array<string, array<array-key, mixed>> $packages
 */
function syncIntegrationVersions(string $base, array $inventory, array $packages, bool $write = false): void
{
    $errors = [];
    $updates = [];
    $sources = jsonArray($inventory['sources'] ?? null, 'sources');
    foreach (jsonArray($inventory['integrationProjects'] ?? [], 'integrationProjects') as $entry) {
        $project = jsonArray($entry, 'integration project');
        $name = jsonString($project['project'] ?? null, 'project');
        if (!preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $name)) {
            throw new RuntimeException('Invalid integration project name.');
        }
        $folder = jsonString($project['directory'] ?? 'integration', "$name.directory");
        if (!preg_match('~\Aintegration(?:/[a-z0-9][a-z0-9-]*)?\z~D', $folder)) {
            throw new RuntimeException('Invalid integration directory for ' . $name);
        }
        $relative = $name . '/' . $folder . '/composer.json';
        $path = $base . '/' . $relative;
        // Preserve empty objects and named repositories when rewriting the manifest.
        $manifest = json_decode(readContents($path), flags: JSON_THROW_ON_ERROR);
        if (!$manifest instanceof stdClass) {
            throw new RuntimeException('Invalid manifest in ' . $relative . '.');
        }
        $overrides = stringMap($project['versionOverrides'] ?? [], "$name.versionOverrides");
        $expected = integrationVersions((array) $manifest, $sources, $packages, $overrides);
        $paths = array_filter((array) ($manifest->repositories ?? []), static fn (mixed $repo): bool =>
            $repo instanceof stdClass && ($repo->type ?? null) === 'path');
        if ($paths === []) {
            throw new RuntimeException('Missing path repositories in ' . $relative);
        }

        $single = count($paths) === 1 ? reset($paths) : null;
        if ($single !== null && ($single->url ?? null) === '../../*') {
            $options = $single->options ?? new stdClass();
            if (!$options instanceof stdClass) {
                throw new RuntimeException('Invalid path repository options in ' . $relative . '.');
            }
            $actual = stringMap((array) ($options->versions ?? []), "$name.versions");
            if ($write) {
                if ($actual !== $expected) {
                    $options->versions = (object) $expected;
                    $single->options = $options;
                    $updates[$path] = (array) $manifest;
                }
                continue;
            }
        } else {
            // Reviewed checkout locations cannot be inferred from package versions.
            $actual = [];
            foreach ($paths as $repo) {
                $options = $repo->options ?? null;
                if (!$options instanceof stdClass || !isset($options->versions, $repo->only)) {
                    throw new RuntimeException('Missing package list or versions in ' . $relative);
                }
                $versions = stringMap((array) $options->versions, "$name.versions");
                $only = stringList($repo->only, "$name.only");
                if (array_diff(array_keys($versions), $only) !== []) {
                    throw new RuntimeException('Version outside the allowed package list in ' . $relative);
                }
                foreach ($only as $package) {
                    if (isset($actual[$package]) || !isset($versions[$package])) {
                        throw new RuntimeException('Missing or duplicate version for ' . $package . ' in ' . $relative);
                    }
                    $actual[$package] = $versions[$package];
                }
            }
        }
        foreach ($expected + $actual as $package => $_) {
            if (($actual[$package] ?? null) !== ($expected[$package] ?? null)) {
                $errors[] = $relative . ' ' . $package . ' expected ' . ($expected[$package] ?? 'absent')
                    . ', found ' . ($actual[$package] ?? 'absent');
            }
        }
    }
    if ($errors !== []) {
        throw new RuntimeException(implode("\n", $errors) . "\nUpdate reviewed path lists manually. For wildcard maps run php integration/sync-versions.php --sources=/path/to/checkouts --write");
    }
    foreach ($updates as $path => $manifest) {
        writeJson($path, $manifest);
    }
}

/**
 * @param array<string, array{version:string}> $installed
 * @param array<string, array{version:string, presetRelease?:array{version:string, ref:string}}> $sources
 */
function verifyPlannedReleaseVersions(array $installed, array $sources): void
{
    foreach ($installed as $name => $package) {
        $planned = $sources[$name]['presetRelease']['version'] ?? $sources[$name]['version'] ?? null;
        if (!is_string($planned)) {
            throw new RuntimeException('No planned release version for ' . $name . '.');
        }

        $expected = ltrim($planned, 'v');
        $version = ltrim($package['version'], 'v');
        if ($version !== $expected) {
            throw new RuntimeException('Expected ' . $name . ' ' . $expected . ', installed ' . $version . '.');
        }
    }
}

/**
 * @param array<string, array{reference:?string}> $installed
 * @param array<string, array{ref:string, releaseRef?:string, presetRelease?:array{version:string, ref:string}}> $sources
 */
function verifyPlannedReleaseReferences(array $installed, array $sources): void
{
    foreach ($installed as $name => $package) {
        $expected = $sources[$name]['presetRelease']['ref'] ?? $sources[$name]['releaseRef'] ?? $sources[$name]['ref'] ?? null;
        if (!is_string($expected) || preg_match('/\A[a-f0-9]{40}\z/D', $expected) !== 1) {
            throw new RuntimeException('No exact release commit for ' . $name . '.');
        }

        if ($package['reference'] !== $expected) {
            throw new RuntimeException('Published ZIP commit differs for ' . $name . '. Expected ' . $expected
                . ', installed ' . ($package['reference'] ?? 'no reference') . '.');
        }
    }
}

/**
 * @param array<string, array<array-key, mixed>> $sources
 * @return array<string, array{version:string, ref:string}>
 */
function presetReleases(array $sources): array
{
    $releases = [];
    foreach ($sources as $name => $source) {
        if (!array_key_exists('presetRelease', $source)) {
            continue;
        }
        $release = $source['presetRelease'];
        if (!is_array($release) || !is_string($release['version'] ?? null)
            || preg_match('/\A\d+\.\d+\.\d+\z/D', $release['version']) !== 1
            || !is_string($release['ref'] ?? null) || preg_match('/\A[a-f0-9]{40}\z/D', $release['ref']) !== 1) {
            throw new RuntimeException('Invalid published preset release for ' . $name . '.');
        }
        $releases[$name] = ['version' => $release['version'], 'ref' => $release['ref']];
    }

    return $releases;
}

/**
 * Apply only the declared source candidates to a copy of the public requirements.
 *
 * @param array<string, string> $requirements
 * @param array<string, array{version: string, presetRelease?: array<array-key, mixed>}> $sources
 * @param list<string> $overrides
 * @return array<string, string>
 */
function sourceRequirements(array $requirements, array $sources, array $overrides): array
{
    foreach ($overrides as $name) {
        if (!isset($requirements[$name], $sources[$name]['presetRelease'], $sources[$name]['version'])) {
            throw new RuntimeException('Source-only preset requirement is not a published Installer dependency: ' . $name . '.');
        }
        $requirements[$name] = $sources[$name]['version'];
    }

    return $requirements;
}

/**
 * @param array<array-key, mixed> $lock
 * @return list<array{name:string, version:string, dist?:array{type?:string, url?:string, reference?:string|null, shasum?:string|null, ...}, ...}>
 */
function verifyNativeCqrsLock(array $lock): array
{
    $packages = [...composerPackages($lock), ...composerPackages($lock + ['packages-dev' => []], 'packages-dev')];
    foreach ($packages as $package) {
        if (preg_match('~\Acomponenta/cqrs-transport(?:-|\z)~D', $package['name']) === 1) {
            throw new RuntimeException('The resolved graph contains retired package ' . $package['name'] . '.');
        }
    }

    return $packages;
}

/** Verify the root actually installed by Composer, including its projected version. */
function verifyNativeRoot(string $project, string $name, string $version): void
{
    $installed = require $project . '/vendor/composer/installed.php';
    $root = is_array($installed) ? $installed['root'] ?? null : null;
    if (!is_array($root) || ($root['name'] ?? null) !== $name || ($root['pretty_version'] ?? null) !== $version) {
        throw new RuntimeException("Expected Composer root $name $version in $project.");
    }
}

function directory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
        throw new RuntimeException('Cannot create ' . $path);
    }
}

/** Normalize separators without reinterpreting backslashes in POSIX filenames. */
function filesystemPath(string $path): string
{
    return PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $path) : $path;
}

function pathIsInside(string $path, string $directory): bool
{
    $prefix = rtrim(filesystemPath($directory), '/') . '/';
    $path = filesystemPath($path);

    return PHP_OS_FAMILY === 'Windows'
        ? strncasecmp($path, $prefix, strlen($prefix)) === 0
        : str_starts_with($path, $prefix);
}

function newWorkspacePath(string $path): string
{
    $path = filesystemPath($path);
    $absolute = PHP_OS_FAMILY === 'Windows'
        ? preg_match('~\A(?:[A-Z]:/|//[^/]+/[^/]+(?:/|$))~iD', $path) === 1
        : str_starts_with($path, '/');
    if (!$absolute || file_exists($path) || is_link($path)) {
        throw new RuntimeException('--work must be a new absolute directory.');
    }
    if (in_array('..', explode('/', $path), true)) {
        throw new RuntimeException('Workspace paths must not contain parent-directory traversal.');
    }

    return canonicalNewPath($path);
}

/** Resolve existing ancestor symlinks even when the final workspace is new. */
function canonicalNewPath(string $path): string
{
    $suffix = [];
    while (!file_exists($path) && !is_link($path)) {
        array_unshift($suffix, basename($path));
        $path = dirname($path);
    }
    $base = realpath($path);
    if ($base === false) {
        throw new RuntimeException('Cannot resolve path ancestor: ' . $path);
    }

    return rtrim(filesystemPath($base), '/') . ($suffix === [] ? '' : '/' . implode('/', $suffix));
}

/** @return list<string> */
function composerCommand(string ...$arguments): array
{
    $arguments = array_values($arguments);
    $phar = getenv('COMPONENTA_COMPOSER_PHAR');
    if ($phar === false || $phar === '') {
        return ['composer', ...$arguments];
    }
    $path = realpath($phar);
    if ($path === false || !is_file($path)) {
        throw new RuntimeException('COMPONENTA_COMPOSER_PHAR must point to a Composer PHAR.');
    }

    return [PHP_BINARY, $path, ...$arguments];
}

/**
 * @param list<string> $command
 * @param array<string, string> $environmentOverrides
 * @return array{exitCode:int, output:string, stdout:string}
 */
function command(array $command, string $cwd, string $log, bool $mustSucceed = true, array $environmentOverrides = []): array
{
    $header = json_encode($command, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($log, $header, FILE_APPEND);
    $stdout = tmpfile();
    $stderr = tmpfile();
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException('Cannot create process output files.');
    }
    // Keep authentication, proxy, mirror and cache settings. Remove only inherited
    // switches that can select another work tree, write outside this project, or
    // make its declared development/platform requirements disappear from the gate.
    $environment = getenv();
    foreach ([
        'COMPOSER', 'COMPOSER_ROOT_VERSION', 'COMPOSER_VENDOR_DIR', 'COMPOSER_BIN_DIR', 'COMPOSER_NO_DEV',
        'COMPOSER_IGNORE_PLATFORM_REQ', 'COMPOSER_IGNORE_PLATFORM_REQS',
        'GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR',
        'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_NAMESPACE',
    ] as $name) {
        unset($environment[$name]);
    }
    // Literal entries preserve empty values such as Git config resets on Windows.
    $processEnvironment = [];
    foreach (array_replace($environment, $environmentOverrides) as $name => $value) {
        $processEnvironment[] = $name . '=' . $value;
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    // proc_open accepts indexed NAME=value entries as well as a map. Its PHPStan
    // core stub describes only the map form, which drops empty values on Windows.
    /** @var Closure(string|list<string>, array<int, list<string>|resource>, array<resource>, ?string=, ?array<array-key, mixed>=, ?array<string, bool>=): (resource|false) $open */
    $open = proc_open(...);
    $pipes = [];
    $process = $open(
        $command,
        [0 => ['file', $null, 'r'], 1 => $stdout, 2 => $stderr],
        $pipes,
        $cwd,
        $processEnvironment,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start ' . $command[0]);
    }
    $exitCode = proc_close($process);
    rewind($stdout);
    rewind($stderr);
    $result = stream_get_contents($stdout);
    $diagnostics = stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);
    if ($result === false || $diagnostics === false) {
        throw new RuntimeException('Cannot read command output.');
    }
    $text = $result . $diagnostics;
    file_put_contents($log, $text . "\nExit: " . $exitCode . "\n", FILE_APPEND);
    if ($mustSucceed && $exitCode !== 0) {
        throw new RuntimeException('Command failed (' . $exitCode . '): ' . $header . $text . "\nLog: " . $log);
    }

    return ['exitCode' => $exitCode, 'output' => $text, 'stdout' => $result];
}

function validRef(string $ref): bool
{
    return preg_match('~\A[A-Za-z0-9][A-Za-z0-9._/+\-]*\z~D', $ref) === 1
        && !str_contains($ref, '..');
}

/**
 * Copy the working tree, including nonignored new files and excluding dependencies.
 * @return array{sha:string, dirty:bool, status:list<string>, snapshotSha256:string, files:int}
 */
function copySource(string $source, string $destination, string $log): array
{
    $resolvedSource = realpath($source);
    if ($resolvedSource === false) {
        throw new RuntimeException('Local source directory does not exist: ' . $source);
    }
    $source = $resolvedSource;
    if (!is_dir($source . '/.git') && !is_file($source . '/.git')) {
        throw new RuntimeException('Local source is not a Git checkout: ' . $source);
    }
    $sha = trim(command(['git', 'rev-parse', 'HEAD'], $source, $log)['stdout']);
    $status = command(['git', 'status', '--porcelain=v1', '--untracked-files=all'], $source, $log)['stdout'];
    $files = explode("\0", command(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $source, $log)['stdout']);
    $files = array_values(array_unique(array_filter($files, static fn (string $file): bool => $file !== '')));
    sort($files, SORT_STRING);
    $hash = hash_init('sha256');
    $count = 0;
    directory($destination);
    foreach ($files as $file) {
        // Keep tracked test fixtures named vendor; omit actual installation directories.
        if (preg_match('~(^|/)\.git(/|$)~', $file) === 1
            || str_starts_with($file, 'vendor/') || $file === 'vendor'
            || str_starts_with($file, 'integration/vendor/') || $file === 'integration/vendor'
            || str_starts_with($file, 'integration/.work/')) {
            continue;
        }
        if (str_starts_with($file, '/') || in_array('..', explode('/', $file), true)) {
            throw new RuntimeException('Unsafe source path: ' . $file);
        }
        $from = $source . '/' . $file;
        $to = $destination . '/' . $file;
        if (!file_exists($from) && !is_link($from)) {
            continue; // A locally deleted tracked file belongs to the dirty snapshot.
        }
        directory(dirname($to));
        if (is_link($from)) {
            $target = readlink($from);
            $resolved = realpath($from);
            if ($target === false || str_starts_with(filesystemPath($target), '/')
                || (PHP_OS_FAMILY === 'Windows' && preg_match('/\A[A-Z]:/iD', $target) === 1)
                || ($resolved !== false && !pathIsInside($resolved, $source))) {
                throw new RuntimeException('Source symlink leaves its checkout: ' . $from);
            }
            $parts = [];
            foreach (explode('/', dirname($file) . '/' . filesystemPath($target)) as $part) {
                if ($part === '..') {
                    if ($parts === []) {
                        throw new RuntimeException('Source symlink leaves its checkout: ' . $from);
                    }
                    array_pop($parts);
                } elseif ($part !== '' && $part !== '.') {
                    $parts[] = $part;
                }
            }
            if (!symlink($target, $to)) {
                throw new RuntimeException('Cannot copy symlink ' . $from);
            }
            hash_update($hash, $file . "\0link\0" . $target . "\0");
        } elseif (is_file($from)) {
            if (!copy($from, $to)) {
                throw new RuntimeException('Cannot copy ' . $from);
            }
            $mode = fileperms($from) & 0777;
            chmod($to, $mode);
            hash_update($hash, $file . "\0" . $mode . "\0" . hash_file('sha256', $to) . "\0");
        } else {
            throw new RuntimeException('Unsupported source entry (for example, a submodule): ' . $from);
        }
        ++$count;
    }

    return ['sha' => $sha, 'dirty' => trim($status) !== '', 'status' => array_values(array_filter(explode("\n", $status))), 'snapshotSha256' => hash_final($hash), 'files' => $count];
}

/**
 * Intersect Composer OR expressions without discarding any declared requirement.
 * @param list<string> $constraints
 */
function intersection(array $constraints): string
{
    $result = [''];
    foreach (array_unique($constraints) as $constraint) {
        $next = [];
        $alternatives = preg_split('/\s*\|\|?\s*/', $constraint);
        if ($alternatives === false) {
            throw new RuntimeException('Cannot split requirement ' . $constraint);
        }
        foreach ($result as $left) {
            foreach ($alternatives as $right) {
                $next[] = trim($left . ' ' . trim($right));
            }
        }
        $result = array_values(array_unique($next));
        if (count($result) > 128) {
            throw new RuntimeException('Too many dependency constraint alternatives.');
        }
    }

    return implode(' || ', $result);
}

/** Link a directory on both POSIX and Windows without requiring administrative privileges. */
function linkDirectory(string $target, string $link, string $log): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        // NTFS junctions for directories do not require Windows symlink privileges.
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
New-Item -ItemType Junction -Path $env:COMPONENTA_JUNCTION -Target $env:COMPONENTA_JUNCTION_TARGET | Out-Null
POWERSHELL;
        command([
            'powershell.exe', '-NoProfile', '-NonInteractive',
            '-EncodedCommand', base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8')),
        ], dirname($link), $log, environmentOverrides: [
            'COMPONENTA_JUNCTION' => $link,
            'COMPONENTA_JUNCTION_TARGET' => $target,
        ]);
    } elseif (!symlink($target, $link)) {
        throw new RuntimeException('Cannot link directory ' . $link);
    }
}

/** @param list<array{root:string, manifest:array<array-key, mixed>}> $manifests */
function installTestBootstrap(string $project, string $vendor, array $manifests): void
{
    directory($project . '/vendor/pestphp/pest/bin');
    // Subprocess tests read Composer metadata directly. PHPStan also resolves
    // Componenta dependency paths relative to the analyzed package's vendor.
    foreach (['composer', 'componenta'] as $name) {
        $local = $project . '/vendor/' . $name;
        $shared = $vendor . '/' . $name;
        if (!is_dir($shared)) {
            if ($name === 'componenta') {
                continue;
            }
            throw new RuntimeException('Shared Composer metadata directory is missing.');
        }
        if (!file_exists($local) && !is_link($local)) {
            linkDirectory($shared, $local, $project . '/vendor/' . $name . '-junction.log');
        }
        if (realpath($local) !== realpath($shared)) {
            throw new RuntimeException('Package vendor points to a different dependency graph: ' . $name);
        }
    }

    $code = "<?php\ndeclare(strict_types=1);\n\$loader = require " . var_export($vendor . '/autoload.php', true) . ";\n";
    foreach ($manifests as $entry) {
        $root = $entry['root'];
        foreach (['autoload', 'autoload-dev'] as $key) {
            $autoload = jsonArray($entry['manifest'][$key] ?? [], $key);
            foreach (['psr-4' => 'addPsr4', 'psr-0' => 'add'] as $type => $method) {
                foreach (jsonArray($autoload[$type] ?? [], $type) as $namespace => $paths) {
                    $paths = is_string($paths) ? [$paths] : stringList($paths, $type);
                    $paths = array_map(static fn (string $path): string => $root . '/' . $path, $paths);
                    $code .= '$loader->' . $method . '(' . var_export($namespace, true) . ', ' . var_export($paths, true) . ", true);\n";
                }
            }
            foreach (stringList($autoload['classmap'] ?? [], 'classmap') as $path) {
                $code .= '$loader->addClassMap(\\Composer\\Autoload\\ClassMapGenerator::createMap(' . var_export($root . '/' . $path, true) . "));\n";
            }
            // Package production files are already registered by Composer. Only the
            // project (Skeleton) and development files need their own registration.
            if ($key === 'autoload-dev' || ($entry['manifest']['type'] ?? '') === 'project') {
                foreach (stringList($autoload['files'] ?? [], 'files') as $path) {
                    $code .= 'require_once ' . var_export($root . '/' . $path, true) . ";\n";
                }
            }
        }
    }
    $code .= "return \$loader;\n";
    file_put_contents($project . '/vendor/autoload.php', $code);
    if (!copy($vendor . '/pestphp/pest/bin/pest', $project . '/vendor/pestphp/pest/bin/pest')) {
        throw new RuntimeException('Cannot copy the official Pest entry point.');
    }
}

/** @return array{tests:int, assertions:int, failures:int, errors:int, skipped:int} */
function junitSummary(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Test runner did not produce JUnit output: ' . $path);
    }
    $report = file_get_contents($path);
    if ($report === false) {
        throw new RuntimeException('Cannot read JUnit output: ' . $path);
    }

    // Pest may put raw binary dataset names in PHPUnit's XML attributes.
    // Repair their encoding without relaxing XML parsing or rewriting the report.
    // Binary-value tests can include non-XML control characters in dataset names.
    $xml = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', "\u{FFFD}", mb_scrub($report, 'UTF-8'));
    $document = new DOMDocument();
    if ($xml === null || !$document->loadXML($xml, LIBXML_NONET)) {
        throw new RuntimeException('Invalid JUnit output: ' . $path);
    }
    $cases = $document->getElementsByTagName('testcase');
    $assertions = 0;
    foreach ($cases as $case) {
        $assertions += (int) $case->getAttribute('assertions');
    }

    return [
        'tests' => $cases->length,
        'assertions' => $assertions,
        'failures' => $document->getElementsByTagName('failure')->length,
        'errors' => $document->getElementsByTagName('error')->length,
        'skipped' => $document->getElementsByTagName('skipped')->length,
    ];
}
