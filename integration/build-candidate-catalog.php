<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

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
    if (preg_match('~\Acomponenta/[a-z0-9][a-z0-9-]*\z~D', $name) !== 1
        || $entry === null || $entry['dirty'] || $entry['projectedVersion'] !== $version
        || preg_match('/\A[a-f0-9]{40}\z/D', $entry['sha']) !== 1) {
        throw new RuntimeException('Expected a clean, pinned source for ' . $name . '.');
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
