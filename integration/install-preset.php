<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

if (!isset($argv[1], $argv[2], $argv[3])) {
    throw new InvalidArgumentException('Expected a project, preset and Composer autoloader.');
}
[, $project, $preset, $composerAutoload] = $argv;
require $composerAutoload;
installPreset($project, $preset);
verifyPreset($project, $preset);
