<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

function findPublishedPackage(string $name, string $version, string $reference): ?array
{
    $request = curl_init('https://repo.packagist.org/p2/' . $name . '.json');
    curl_setopt_array($request, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
    ]);
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($request, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    $body = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    if ($status === 404) {
        return null;
    }
    if ($body === false || $status !== 200) {
        throw new RuntimeException('Cannot read Packagist metadata for ' . $name . ' (HTTP ' . $status . '): ' . curl_error($request));
    }

    $metadata = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $minified = ($metadata['minified'] ?? null) === 'composer/2.0';
    $package = [];
    foreach ($metadata['packages'][$name] as $entry) {
        $package = $minified
            ? array_filter(array_replace($package, $entry), static fn (mixed $value): bool => $value !== '__unset')
            : $entry;
        if (ltrim($package['version'], 'v') !== $version) {
            continue;
        }
        if ($package['name'] !== $name || ($package['source']['reference'] ?? null) !== $reference
            || ($package['dist']['reference'] ?? null) !== $reference || ($package['dist']['type'] ?? null) !== 'zip'
            || !str_starts_with($package['dist']['url'] ?? '', 'https://')) {
            return null;
        }

        $package['version'] = $version;
        unset($package['source']);
        return $package;
    }

    return null;
}

$source = realpath($argv[1] ?? '');
if ($source === false || !is_dir($source . '/checkouts')) {
    throw new InvalidArgumentException('Use the workspace from a successful remote source run.');
}
$source = filesystemPath($source);
$sourceLock = readJson($source . '/source-lock.json');
$report = readJson($source . '/report.json');
if ($sourceLock['mode'] !== 'remote' || $report['status'] !== 'passed'
    || hash_file('sha256', $source . '/source-lock.json') !== $report['sourceLockSha256']) {
    throw new RuntimeException('Candidate archives require a verified source lock.');
}

$preferPublished = ($argv[2] ?? null) === '--prefer-published';
$inventoryFile = __DIR__ . '/sources.json';
if (hash_file('sha256', $inventoryFile) !== ($report['inventorySha256'] ?? null)) {
    throw new RuntimeException('Candidate package selection requires the verified source inventory.');
}
$inventory = readJson($inventoryFile)['sources'];
$publishedPresets = presetReleases($inventory);

$catalog = $source . '/candidate-catalog';
directory($catalog . '/zips');
$log = $source . '/logs/candidate-catalog.log';
$rootPackage = 'componenta/skeleton';
$rootCheckout = $source . '/checkouts/skeleton';
$root = json_decode(command(['git', 'show', 'HEAD:composer.json'], $rootCheckout, $log)['stdout'], true, flags: JSON_THROW_ON_ERROR);
$root['version'] = $sourceLock['sources'][$rootPackage]['projectedVersion'];
$packages = [$rootPackage => $root];
foreach (array_keys(INTEGRATION_PRESETS) as $preset) {
    $lockPath = $source . '/presets/' . $preset . '/composer.lock';
    if (hash_file('sha256', $lockPath) !== $report['presets'][$preset]['composerLockSha256']) {
        throw new RuntimeException('Unexpected dependency lock for preset ' . $preset . '.');
    }
    $lock = readJson($lockPath);
    verifyNativeCqrsLock($lock);
    foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? [])] as $package) {
        $name = $package['name'];
        if (str_starts_with($name, 'componenta/')) {
            $packages[$name] ??= $package;
        }
    }
}

$fileScheme = PHP_OS_FAMILY === 'Windows' ? 'file:///' : 'file://';
$repository = [];
foreach ($packages as $name => $package) {
    $entry = $sourceLock['sources'][$name] ?? null;
    $version = $package['version'];
    if (isset($publishedPresets[$name])) {
        $presetRelease = $publishedPresets[$name];
        verifyPlannedReleaseVersions([$name => $package], $inventory);
        verifyPlannedReleaseReferences([$name => ['reference' => $package['dist']['reference'] ?? null]], $inventory);
        $published = findPublishedPackage($name, $presetRelease['version'], $presetRelease['ref']);
        if ($published === null) {
            throw new RuntimeException('Expected the published preset ZIP for ' . $name . ' ' . $presetRelease['version'] . ' at ' . $presetRelease['ref'] . '.');
        }
        $repository[$name][$presetRelease['version']] = $published;
        continue;
    }
    if (preg_match('~\Acomponenta/[a-z0-9][a-z0-9-]*\z~D', $name) !== 1
        || $entry === null || $entry['dirty'] || $entry['projectedVersion'] !== $version
        || preg_match('/\A[a-f0-9]{40}\z/D', $entry['sha']) !== 1) {
        throw new RuntimeException('Expected a clean, pinned source for ' . $name . '.');
    }
    if ($preferPublished && $name !== $rootPackage) {
        $releaseRef = $inventory[$name]['releaseRef'] ?? null;
        $published = findPublishedPackage($name, $version, $releaseRef ?? $entry['sha']);
        if ($published !== null) {
            $repository[$name][$version] = $published;
            continue;
        }
        if ($releaseRef !== null) {
            throw new RuntimeException('Expected the published ZIP for ' . $name . ' ' . $version . ' at ' . $releaseRef . '.');
        }
    }
    $short = substr($name, strlen('componenta/'));
    $checkout = $source . '/checkouts/' . $short;
    $zip = $catalog . '/zips/' . $short . '.zip';
    command(['git', 'archive', '--format=zip', '--prefix=' . $short . '/', '--output=' . $zip, $entry['sha']], $checkout, $log);
    unset($package['source']);
    $package['dist'] = ['type' => 'zip', 'url' => $fileScheme . $zip, 'reference' => $entry['sha'], 'shasum' => sha1_file($zip)];
    $repository[$name][$version] = $package;
}
writeJson($catalog . '/packages.json', ['packages' => $repository]);
echo $root['version'] . "\n";
