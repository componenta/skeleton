<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

try {
    $options = getopt('', ['sources:', 'inventory:', 'write']);
    $base = realpath($options['sources'] ?? '');
    if (!isset($options['sources']) || $base === false || !is_dir($base)) {
        throw new RuntimeException('Usage: php integration/sync-versions.php --sources=/path/to/checkouts [--inventory=path] [--write]');
    }
    $inventory = readJson($options['inventory'] ?? __DIR__ . '/sources.json');
    $packages = [];
    foreach ($inventory['sources'] as $name => $spec) {
        $directory = $spec['directory'] ?? substr($name, strlen('componenta/'));
        $path = $base . '/' . $directory . '/composer.json';
        if (is_file($path)) {
            $manifest = readJson($path);
            if (($manifest['name'] ?? null) !== $name) {
                throw new RuntimeException('Unexpected package name in ' . $path);
            }
            $packages[$name] = $manifest;
        }
    }
    syncIntegrationVersions($base, $inventory, $packages, isset($options['write']));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
