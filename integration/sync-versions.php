<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

try {
    $options = cliOptions(['sources:', 'inventory:', 'write']);
    $base = realpath($options['sources'] ?? '');
    if (!isset($options['sources']) || $base === false || !is_dir($base)) {
        throw new RuntimeException('Usage: php integration/sync-versions.php --sources=/path/to/checkouts [--inventory=path] [--write]');
    }
    $inventory = readJson($options['inventory'] ?? __DIR__ . '/sources.json');
    $packages = [];
    foreach (jsonArray($inventory['sources'] ?? null, 'sources') as $name => $value) {
        $name = jsonString($name, 'source name');
        $spec = jsonArray($value, $name);
        $directory = jsonString($spec['directory'] ?? substr($name, strlen('componenta/')), "$name.directory");
        if (!preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $directory)) {
            throw new RuntimeException('Invalid integration source directory for ' . $name);
        }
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
