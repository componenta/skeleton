<?php

declare(strict_types=1);

/** @return array<array-key, mixed> */
function jsonArray(mixed $value, string $field): array
{
    if (!is_array($value)) {
        throw new RuntimeException("Expected an array or object for $field.");
    }

    return $value;
}

function jsonString(mixed $value, string $field): string
{
    if (!is_string($value)) {
        throw new RuntimeException("Expected a string for $field.");
    }

    return $value;
}

/** @return array<string, string> */
function stringMap(mixed $value, string $field): array
{
    $result = [];
    foreach (jsonArray($value, $field) as $key => $item) {
        $result[jsonString($key, "$field key")] = jsonString($item, "$field.$key");
    }

    return $result;
}

/** @return list<string> */
function stringList(mixed $value, string $field): array
{
    $items = jsonArray($value, $field);
    if (!array_is_list($items)) {
        throw new RuntimeException("Expected a list for $field.");
    }

    return array_map(static fn (mixed $item): string => jsonString($item, $field), $items);
}

/**
 * @param list<string> $specification
 * @return array<string, string>
 */
function cliOptions(array $specification): array
{
    $options = getopt('', $specification);
    if ($options === false) {
        throw new InvalidArgumentException('Cannot parse command line options.');
    }
    $result = [];
    foreach ($options as $name => $value) {
        if (is_array($value)) {
            throw new InvalidArgumentException("Duplicate option --$name.");
        }
        $result[$name] = $value === false ? '' : jsonString($value, $name);
    }

    return $result;
}

/**
 * @param array<array-key, mixed> $inventory
 * @return array<string, array{version:string, ref:string, directory?:string, repository?:string,
 *     releaseRef?:string, presetRelease?:array{version:string, ref:string}, test?:array<array-key, mixed>}>
 */
function inventorySources(array $inventory): array
{
    $sources = [];
    foreach (jsonArray($inventory['sources'] ?? null, 'sources') as $name => $value) {
        $name = jsonString($name, 'package name');
        $spec = jsonArray($value, $name);
        $source = [
            'version' => jsonString($spec['version'] ?? null, "$name.version"),
            'ref' => jsonString($spec['ref'] ?? null, "$name.ref"),
        ];
        foreach (['directory', 'repository', 'releaseRef'] as $key) {
            if (isset($spec[$key])) {
                $source[$key] = jsonString($spec[$key], "$name.$key");
            }
        }
        if (array_key_exists('presetRelease', $spec)) {
            $release = jsonArray($spec['presetRelease'], "$name.presetRelease");
            $source['presetRelease'] = [
                'version' => jsonString($release['version'] ?? null, "$name.presetRelease.version"),
                'ref' => jsonString($release['ref'] ?? null, "$name.presetRelease.ref"),
            ];
        }
        if (isset($spec['test'])) {
            $source['test'] = jsonArray($spec['test'], "$name.test");
        }
        $sources[$name] = $source;
    }

    return $sources;
}

/**
 * @param array<array-key, mixed> $inventory
 * @return array<string, list<string>>
 */
function sourcePresetRequirements(array $inventory): array
{
    $presets = [];
    foreach (jsonArray($inventory['sourceOnlyPresets'] ?? [], 'sourceOnlyPresets') as $preset => $requirements) {
        $presets[jsonString($preset, 'preset')] = stringList($requirements, "sourceOnlyPresets.$preset");
    }

    return $presets;
}

/**
 * @param array<array-key, mixed> $suite
 * @return array{name:string, project:string, directory:string, runner:string, args:list<string>, nativeComposer:bool}
 */
function testSuite(array $suite): array
{
    $name = jsonString($suite['name'] ?? null, 'suite name');
    $project = jsonString($suite['project'] ?? null, "$name.project");
    $directory = jsonString($suite['directory'] ?? null, "$name.directory");
    $runner = $suite['runner'] ?? null;
    $native = $suite['nativeComposer'] ?? false;
    if (!in_array($runner, ['pest', 'phpunit'], true) || !is_bool($native)
        || !preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $name)
        || !preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $project)
        || ($directory !== '' && !preg_match('~\A[a-z0-9-]+(?:/[a-z0-9-]+)*\z~D', $directory))) {
        throw new RuntimeException('Invalid test suite ' . $name . '.');
    }

    $args = stringList($suite['args'] ?? [], "$name.args");
    $windowsArgs = stringList($suite['windowsArgs'] ?? [], "$name.windowsArgs");

    return [
        'name' => $name, 'project' => $project, 'directory' => $directory,
        'runner' => $runner, 'args' => PHP_OS_FAMILY === 'Windows' ? [...$args, ...$windowsArgs] : $args,
        'nativeComposer' => $native,
    ];
}

/**
 * Composer lock and installed.json use the same package records.
 * Keep additional fields intact for the candidate ZIP repository.
 *
 * @param array<array-key, mixed> $data
 * @return list<array{name:string, version:string, dist?:array{type?:string, url?:string, reference?:string|null, shasum?:string|null, ...}, ...}>
 */
function composerPackages(array $data, string $key = 'packages'): array
{
    $packages = [];
    foreach (jsonArray($data[$key] ?? null, $key) as $record) {
        $package = jsonArray($record, $key);
        if (!is_string($package['name'] ?? null) || !is_string($package['version'] ?? null)) {
            throw new RuntimeException("Missing package name or version in $key.");
        }
        if (array_key_exists('dist', $package)) {
            $dist = jsonArray($package['dist'], 'dist');
            foreach (['type', 'url', 'reference', 'shasum'] as $field) {
                if (isset($dist[$field])) {
                    jsonString($dist[$field], 'dist.' . $field);
                }
            }
        }
        /** @var array{name:string, version:string, dist?:array{type?:string, url?:string, reference?:string|null, shasum?:string|null, ...}, ...} $package */
        $packages[] = $package;
    }

    return $packages;
}


/** @return array{sha:string, projectedVersion:string, snapshotSha256:string, dirty:bool} */
function sourceSnapshot(mixed $value, string $name): array
{
    $entry = jsonArray($value, $name);
    if (!is_bool($entry['dirty'] ?? null)) {
        throw new RuntimeException("Expected a working tree status for $name.");
    }

    return [
        'sha' => jsonString($entry['sha'] ?? null, "$name.sha"),
        'projectedVersion' => jsonString($entry['projectedVersion'] ?? null, "$name.projectedVersion"),
        'snapshotSha256' => jsonString($entry['snapshotSha256'] ?? null, "$name.snapshotSha256"),
        'dirty' => $entry['dirty'],
    ];
}
