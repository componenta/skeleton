<?php

declare(strict_types=1);

$integration = dirname(__DIR__, 3) . '/integration';
require_once $integration . '/SourcePackages.php';

$path = realpath($argv[1] ?? '');
$names = preg_split('/\s+/', $argv[2] ?? '', flags: PREG_SPLIT_NO_EMPTY);
if (!$path || !is_file($path) || !str_starts_with($path, getcwd() . DIRECTORY_SEPARATOR) || !$names) {
    throw new InvalidArgumentException('Expected a manifest inside the checkout and at least one package name.');
}
$inventory = json_decode(file_get_contents($integration . '/sources.json'), true, flags: JSON_THROW_ON_ERROR);
SourcePackages::configure($path, $inventory['sources'], $names, static function (string $url): string {
    $context = stream_context_create(['http' => ['timeout' => 20]]);
    $contents = file_get_contents($url, false, $context);
    if ($contents === false) {
        throw new RuntimeException('Cannot load ' . $url);
    }

    return $contents;
});
