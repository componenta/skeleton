<?php

declare(strict_types=1);

/** Prepare a disposable Composer manifest for a package's own CI matrix. */
final class SourcePackages
{
    /**
     * @param array<string, array{version:string, ref:string, repository?:string, ...}> $sources
     * @param list<string> $names Short Componenta package names.
     * @param Closure(string): string $download
     */
    public static function configure(string $path, array $sources, array $names, Closure $download): void
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }
        $manifest = json_decode($contents, flags: JSON_THROW_ON_ERROR);
        if (!$manifest instanceof stdClass) {
            throw new RuntimeException('Expected a Composer manifest in ' . $path);
        }
        $packages = [];
        foreach (array_unique($names) as $short) {
            $name = 'componenta/' . $short;
            $source = $sources[$name] ?? [];
            $repository = $source['repository'] ?? $name;
            $ref = $source['ref'] ?? '';
            if (!preg_match('~^componenta/[a-z0-9-]+$~D', $repository)
                || !preg_match('/^[a-f0-9]{40}$/D', $ref)
                || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $source['version'] ?? '')
            ) {
                throw new RuntimeException('Missing or invalid source pin for ' . $name . '.');
            }
            $url = "https://raw.githubusercontent.com/$repository/$ref/composer.json";
            $package = json_decode($download($url), flags: JSON_THROW_ON_ERROR);
            if (!$package instanceof stdClass || ($package->name ?? null) !== $name) {
                throw new RuntimeException('Unexpected package metadata for ' . $name . '.');
            }
            $package->version = $source['version'];
            $package->dist = (object) [
                'type' => 'zip',
                'url' => "https://api.github.com/repos/$repository/zipball/$ref",
                'reference' => $ref,
            ];
            $packages[] = $package;
        }

        $repositories = $manifest->repositories ?? [];
        $repository = ['type' => 'package', 'package' => $packages];
        if (is_array($repositories)) {
            array_unshift($repositories, $repository);
            $manifest->repositories = $repositories;
        } else {
            $manifest->repositories = (object) (['componenta-sources' => $repository] + (array) $repositories);
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    }
}
