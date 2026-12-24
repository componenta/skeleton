<?php

declare(strict_types=1);

use Componenta\App\Config\ConfigDefinitionInterface;
use Componenta\App\Config\ConfigFactory;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\PathResolverInterface;

if (!isset($paths) || !$paths instanceof PathResolverInterface) {
    throw new RuntimeException('config/container.php requires $paths to be a PathResolverInterface instance.');
}

$result = ConfigFactory::create(
    paths: $paths,
    definition: static function () use ($paths): ConfigDefinitionInterface {
        $definition = require $paths->resolve('config/config.php');
        if (!$definition instanceof ConfigDefinitionInterface) {
            throw new RuntimeException('config/config.php must return a configuration definition.');
        }

        return $definition;
    },
);

return (new ContainerFactory())->create(
    $result->composition->config,
    $result->composition->dependencies,
)->container;
