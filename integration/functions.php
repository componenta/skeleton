<?php

declare(strict_types=1);

function readJson(string $path): array
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }

    $value = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($value)) {
        throw new RuntimeException('Expected a JSON object in ' . $path);
    }

    return $value;
}

function writeJson(string $path, array $value): void
{
    if (file_put_contents($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException('Cannot write ' . $path);
    }
}

/**
 * Composer installs dev requirements only for the root project.
 * @return array<string, string>
 */
function integrationVersions(array $manifest, array $sources, array $packages, array $overrides = []): array
{
    $pending = array_keys((array) ($manifest['require'] ?? []) + (array) ($manifest['require-dev'] ?? []));
    $versions = [];
    while ($pending !== []) {
        $name = array_pop($pending);
        if (!str_starts_with($name, 'componenta/') || isset($versions[$name])) {
            continue;
        }
        if (!isset($sources[$name]['version'], $packages[$name])) {
            throw new RuntimeException('Missing source or manifest for ' . $name . '.');
        }
        $versions[$name] = $overrides[$name] ?? $sources[$name]['version'];
        foreach ($packages[$name]['require'] ?? [] as $dependency => $_) {
            $pending[] = $dependency;
        }
    }
    foreach ($overrides as $name => $version) {
        if (!isset($versions[$name]) || !is_string($version) || !preg_match('/\A\d+\.\d+\.\d+\z/D', $version)) {
            throw new RuntimeException('Invalid or unused integration version override for ' . $name . '.');
        }
    }
    ksort($versions);

    return $versions;
}

/** Check standalone path repositories before the shared Composer graph can mask stale versions. */
function syncIntegrationVersions(string $base, array $inventory, array $packages, bool $write = false): void
{
    $errors = [];
    $updates = [];
    foreach ($inventory['integrationProjects'] ?? [] as $project) {
        $name = $project['project'];
        if (!preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $name)) {
            throw new RuntimeException('Invalid integration project name.');
        }
        $relative = $name . '/integration/composer.json';
        $path = $base . '/' . $relative;
        // Preserve empty objects and named repositories when rewriting the manifest.
        $manifest = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        $repo = array_find((array) ($manifest->repositories ?? []), static fn ($repo): bool =>
            ($repo->type ?? null) === 'path' && ($repo->url ?? null) === '../../*');
        if ($repo === null) {
            throw new RuntimeException('Missing ../../* path repository in ' . $relative . '.');
        }
        $expected = integrationVersions((array) $manifest, $inventory['sources'], $packages, $project['versionOverrides'] ?? []);
        $actual = (array) ($repo->options->versions ?? []);
        if ($write) {
            if ($actual !== $expected) {
                $repo->options ??= new stdClass();
                $repo->options->versions = (object) $expected;
                $updates[$path] = (array) $manifest;
            }
            continue;
        }
        foreach ($expected + $actual as $package => $_) {
            if (($actual[$package] ?? null) !== ($expected[$package] ?? null)) {
                $errors[] = $relative . ' ' . $package . ' expected ' . ($expected[$package] ?? 'absent')
                    . ', found ' . ($actual[$package] ?? 'absent');
            }
        }
    }
    if ($errors !== []) {
        throw new RuntimeException(implode("\n", $errors) . "\nRun php integration/sync-versions.php --sources=/path/to/checkouts --write");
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

/** @return array<string, array{version:string, ref:string}> */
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
        $releases[$name] = $release;
    }

    return $releases;
}

function verifyNativeCqrsLock(array $lock): void
{
    foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? [])] as $package) {
        if (preg_match('~\Acomponenta/cqrs-transport(?:-|\z)~D', $package['name']) === 1) {
            throw new RuntimeException('The resolved graph contains retired package ' . $package['name'] . '.');
        }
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
        'COMPOSER', 'COMPOSER_VENDOR_DIR', 'COMPOSER_BIN_DIR', 'COMPOSER_NO_DEV',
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
    $process = proc_open(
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
    $text = $result . stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);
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

/** Copy the working tree, including nonignored new files and excluding dependencies. */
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

/** Intersect Composer OR expressions without discarding any declared requirement. */
function intersection(array $constraints): string
{
    $result = [''];
    foreach (array_unique($constraints) as $constraint) {
        $next = [];
        foreach ($result as $left) {
            foreach (preg_split('/\s*\|\|?\s*/', $constraint) as $right) {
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

/** @param list<array> $manifests */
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
            $autoload = $entry['manifest'][$key] ?? [];
            foreach (['psr-4' => 'addPsr4', 'psr-0' => 'add'] as $type => $method) {
                foreach ($autoload[$type] ?? [] as $namespace => $paths) {
                    $paths = array_map(static fn (string $path): string => $root . '/' . $path, (array) $paths);
                    $code .= '$loader->' . $method . '(' . var_export($namespace, true) . ', ' . var_export($paths, true) . ", true);\n";
                }
            }
            foreach ($autoload['classmap'] ?? [] as $path) {
                $code .= '$loader->addClassMap(\\Composer\\Autoload\\ClassMapGenerator::createMap(' . var_export($root . '/' . $path, true) . "));\n";
            }
            // Package production files are already registered by Composer. Only the
            // project (Skeleton) and development files need their own registration.
            if ($key === 'autoload-dev' || ($entry['manifest']['type'] ?? '') === 'project') {
                foreach ($autoload['files'] ?? [] as $path) {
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
