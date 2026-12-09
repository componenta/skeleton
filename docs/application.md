# Using Componenta Skeleton 6

This guide applies to the Skeleton 6 application template. [Quick start](../README.md) · [Preset compatibility](preset-compatibility.md)

## Installation and application scopes

Use Composer's `create-project` in a new project directory. Keep Composer scripts enabled: the installation script chooses dependencies, generates preset-specific files and test configuration, creates missing local configuration and `.env`, and removes its installer files and hooks. Do not copy the repository as a ready-to-run generated project.

The Web and API presets offer four PSR-7 adapters (Nyholm by default, Diactoros, Guzzle and Slim), a choice of Plates or no renderer, CQRS and policy integration, HTTP authentication, Cycle ORM and additional WebSocket integration. CLI and WebSocket are non-HTTP presets; their optional CQRS, policy and Cycle integrations are independent of HTTP. Policy integration requires CQRS. HTTP authentication forces CQRS and policy integration and defaults Cycle integration to enabled. CQRS with Cycle also installs transaction middleware. Full enables HTTP, Plates, CQRS, policy, authentication, Cycle and Pest; it can also include WebSocket. The installer uses Pest by default and offers PHPUnit for presets other than Full. Noninteractive installation uses all Web defaults.

The generated `composer.json` contains the selected packages and stable version constraints. See [preset compatibility](preset-compatibility.md) for the published graph and limitations. Install any additional PHP extensions required by those packages; `composer check-platform-reqs` checks the actual environment.

### Running the generated project

Run commands from the generated project root.

| Command | Availability and behavior |
| --- | --- |
| `php bin/console.php list` | All presets: list available console commands. |
| `php bin/console.php app:build` | All presets: prepare and publish a build generation. |
| `php bin/console.php app:clean` | All presets: unpublish the current generation. |
| `composer serve` | HTTP presets: local PHP development server at localhost:8000. |
| `composer serve:websocket` | With WebSocket installed: run the configured WebSocket application. |
| `composer test` | With dev dependencies: execute the generated project's chosen test runner. |
| `composer analyse` | With dev dependencies: run PHPStan on the generated project. |

The HTTP welcome route is `GET /`. With templates it renders `templates/welcome.phtml`; without templates it returns a welcome response containing `status: ok` and a message. The WebSocket stub registers `App\WebSocket\WelcomeApplication`, sends a greeting on connection and echoes text messages. Configure the WebSocket server through its integration before exposing it publicly.

### Configuration and extension points

The template uses `App\\` as the application PSR-4 namespace. The installed Componenta Composer plugin generates `config/componenta-providers.php` from installed packages' metadata; keep its explicit Composer plugin authorization. Do not edit the generated provider list by hand.

| File or directory | Purpose |
| --- | --- |
| `.env` | Local environment. Defaults: `APP_ENV=development`, `APP_DEBUG=true`. |
| `config/config.php` | Returns `Componenta\App\Config\ConfigDefinition`; chooses configuration providers and discovery directories (default: `src`). |
| `config/container.php` | Creates the PSR-11 container from runtime configuration and dependency definitions. |
| `config/autoload/` | Global and local PHP/JSON configuration files matching the configured file pattern. |
| `src/ConfigProvider.php` | Initial application provider; uses `Componenta\App\Config\AsConfig` and preset-specific middleware configuration. |
| `config/console.php` | Console command service IDs under `Componenta\App\Console\ConfigKey::COMMANDS`. |
| `config/routes.php` | HTTP route declarations via the supplied `Componenta\Http\Router\Routes` object. |
| `config/pipeline.php` | HTTP middleware registration via the supplied `HttpBootTargetInterface` object. |
| `config/websocket.php` | WebSocket application selection via the supplied `WebSocketBootTargetInterface` object. |
| `templates/` | HTTP error template and optional welcome template. |

Only the files relevant to selected integrations are generated. Keep local secrets out of source control. Configure authentication credentials, session storage and database connections explicitly for your application.

Configuration is composed in every environment. The default definition loads package providers, discovered attribute providers, console configuration and the configured global/local PHP or JSON files. The container shares the resulting runtime Config with DI factories, including through `ContainerValue::$config`.

For example, the generated HTTP application exposes a route using the public Router attribute. Add a class such as `src/Health.php` in an HTTP project:

```php
<?php

declare(strict_types=1);

namespace App;

use Componenta\Http\Router\Attribute\Route;

final class Health
{
    #[Route('health', '/health', 'GET')]
    public function __invoke(): array
    {
        return ['status' => 'ok'];
    }
}
```

In source mode, `GET /health` then returns the status response. Rebuild after adding the route if using prepared artifacts. The template's own welcome controller uses the same attribute and array response convention.

Console commands may be listed in `config/console.php` under `Componenta\App\Console\ConfigKey::COMMANDS` or discovered under `src/` using Symfony's `#[AsCommand]` attribute. Register only command services compatible with the console integration.

The generated entry points load Composer and call `Componenta\App\run()` for their execution scope. The CLI entry point handles `app:build` and `app:clean` before ordinary application bootstrap. Keep that ordering if customizing the entry point.

The packages supply the reusable runtime APIs:

- [App](https://github.com/componenta/app) — scopes, configuration composition, bootloaders, discovery and preparation.
- [App Console](https://github.com/componenta/app-console) — command registration, console boot target and maintenance commands.
- [Config](https://github.com/componenta/config) and [DI](https://github.com/componenta/di) — configuration, dependency definitions and container contracts.
- [Router App](https://github.com/componenta/router-app) and [Interceptor](https://github.com/componenta/interceptor) — routes and runtime interception.
- [CQRS App](https://github.com/componenta/cqrs-app), [Policy](https://github.com/componenta/policy) and [Validation App](https://github.com/componenta/validation-app) — handlers, authorization and validation.
- [Auth App](https://github.com/componenta/auth-app), [Cycle App](https://github.com/componenta/cycle-app) and [WebSocket App](https://github.com/componenta/websocket-app) — optional application integrations.

## Deployment and application preparation

Use a production HTTP server with `public/` as the document root; keep configuration, credentials, logs, storage and build artifacts outside it. Set `APP_ENV=production` and `APP_DEBUG=false` in the deployed configuration. Ensure the application can write its required runtime and log directories. PHP build artifacts are trusted executable files: restrict write access to the build directory to trusted deployment identities.

Preparation is optional. Production does not automatically require, create or refresh artifacts. In the final immutable release directory, install production dependencies and optionally prepare:

```sh
composer install --no-dev --optimize-autoloader
APP_BUILD_ID=release-1 php bin/console.php app:build
```

The example ID is a placeholder for an immutable code release and structural configuration profile. Set the same `APP_BUILD_ID` in runtime processes, with the same build-affecting configuration. Use different IDs for incompatible code, dependencies or structural configuration. Without an explicit ID, deploy code and artifacts together and rebuild after structural changes; runtime does not hash the source tree to detect changes. Discovery records retain source filenames, so do not copy artifacts to incompatible filesystem roots.

`app:build` composes current source configuration in a fresh container and runs registered builders without starting the application or invoking runtime bootloaders. A newly added configuration provider is recognized on the first rebuild; no preliminary cleanup is required. Providers still execute during composition; the complete configuration and live service objects are not serialized.

Depending on installed integrations, the build prepares the following data:

| Artifact | Prepared data |
| --- | --- |
| `app.discovery` | Ordered class declarations |
| `app.config-providers` | Discovered configuration-provider class names |
| `app.boot` | Boot method membership |
| `console.commands` | Command attribute membership |
| `router.routes` | Portable compiled route schema |
| `cqrs.maps` | Handler/listener descriptors and priorities |
| `validation.rules` | Supported literal validation descriptions |

Providers, attributes, services and unsupported optional cases continue to use their runtime behavior. Cycle schema preparation is an explicit opt-in via Cycle App; it can read database metadata but is not a migration or schema synchronization. Interceptor 4 uses its own runtime attribute cache.

### Publication, recovery and worker lifecycle

The build publishes one generation under `var/cache/build/generations/` and changes `current.json` only after all builders succeed. A compilation failure returns a nonzero exit status and leaves the previous publication selected. Unsupported optional optimizations can explicitly report a skip and use source behavior. The protocol does not undo arbitrary external side effects.

Each bootstrap pins one generation. Restart workers after deploying code and preparing artifacts. Rebuild and cleanup do not change the pinned generation of an existing worker.

```sh
php bin/console.php app:clean
```

This command removes the publication pointer, not retained generation directories; it does not load configuration providers. New processes use source mode unless they explicitly require artifacts. Remove old and failed generation directories only offline, after all processes referencing them stop. Do not delete the active publication or its generation while serving traffic.

Set `APP_DISCOVERY_SOURCE=1` before bootstrap to bypass prepared metadata when diagnosing optional preparation. Missing or incompatible optional data falls back to source. To enforce a deployment policy, pass an explicit `requiredArtifacts` list to both `Componenta\App\Build\ApplicationBuildRunner::build()` and `Componenta\App\Config\ConfigFactory::create()` in the application's customized build and runtime paths. For example, an HTTP application may require `app.discovery`, `app.config-providers`, `app.boot`, `console.commands` and `router.routes`. Required artifacts reject missing or incompatible publications instead of silently falling back; the runtime source override is incompatible with a nonempty required list. The generated default CLI does not impose this policy. See [App's build API](https://github.com/componenta/app) for exact usage.

### Extending the build

Register builder service IDs in `Componenta\App\ConfigKey::BUILDERS`. Each custom participant implements:

```php
public function build(\Componenta\App\Build\BuildContext $build): void;
```

This is the method signature of `Componenta\App\Build\ApplicationBuilderInterface`, not a standalone executable declaration. Use `$build->write('vendor.artifact', $payload, schemaVersion: 1)` to publish a portable payload, or `$build->skip('vendor.artifact', $reason)` for a deliberately unsupported optimization. Unexpected exceptions must propagate. Inject source dependencies through the constructor; do not write active artifact files, read outputs of other participants in the same run, or perform database migrations through the build protocol.

At runtime, check `Componenta\App\ConfigKey::PREPARED_BUILD` before resolving the selected `PreparedBuild`; autowiring availability is not a valid test. Readers validate payload schemas and respect the explicit required-artifact policy. Refer to [App](https://github.com/componenta/app) for the complete extension contract.

## Migrating from Skeleton 5

Skeleton is a project template, not an ordinary runtime dependency. For an existing application, compare its entry points, configuration and dependencies with a freshly generated Skeleton 6 project rather than overwriting application files.

- Upgrade to PHP `^8.5.13` and the compatible Componenta 6 graph described in [preset compatibility](preset-compatibility.md).
- Update the configuration/container composition and scope registration to App 6 and DI 6 contracts. App 6 replaces `APP_ADAPTERS` application registration with `APPLICATIONS`; boot-target adapters remain separate.
- Keep the early `BuildConsole` dispatch in the CLI entry point. Use full command names for deployment.
- Migrate custom builders to `build(BuildContext $build): void`. Remove per-builder cleaners and independent artifact paths. Old flat maps and earlier incompatible publication formats must be rebuilt; optional readers fall back to source.
- Interceptor 4 needs no separate Interceptor App builder integration. Update consumers to the selected runtime packages.

Review the migration instructions of each installed package and exercise the application's own behavior before deploying. Passing the template smoke tests does not establish application-specific correctness.
