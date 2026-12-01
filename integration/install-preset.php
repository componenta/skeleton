<?php

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/presets.php';

[, $project, $preset, $composerAutoload] = $argv;
require $composerAutoload;
installPreset($project, $preset);
verifyPreset($project, $preset);
