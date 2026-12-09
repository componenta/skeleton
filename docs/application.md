# Using Componenta Skeleton 6

This guide documents the published Skeleton 6.0.0 application template; the generated project's Composer lock selects compatible dependency releases. The online guide includes corrections made after the release; the original 6.0.0 archive retains its original documentation. [Quick start](../README.md) · [Preset compatibility](preset-compatibility.md)

## Installation and application scopes

Use Composer's `create-project` in a new project directory. Keep Composer scripts and the explicitly authorized plugins enabled: the installation script chooses dependencies, generates preset-specific files and test configuration, creates missing local configuration and `.env`, and removes its installer files and hooks. Do not copy the repository as a ready-to-run generated project.

The Web and API presets offer four PSR-7 adapters (Nyholm by default, Diactoros, Guzzle and Slim), a choice of Plates or no renderer, CQRS and policy integration, HTTP authentication, Cycle ORM and additional WebSocket integration. CLI and WebSocket are non-HTTP presets; their optional CQRS, policy and Cycle integrations are independent of HTTP. Policy integration requires CQRS. HTTP authentication forces CQRS and policy integration and defaults Cycle integration to enabled. CQRS with Cycle also installs transaction middleware. Full enables HTTP, Plates, CQRS, policy, authentication, Cycle and Pest; it can also include WebSocket. The installer uses Pest 4 by default and offers PHPUnit 12 for presets other than Full. Noninteractive installation uses all Web defaults.

The generated `composer.json` contains the selected packages and stable version constraints. Componenta Composer Plugin 2 requires `composer-plugin-api: ^2.6`. Use an up-to-date Composer 2 release compatible with the selected dependency graph. See [preset compatibility](preset-compatibility.md) for the published graph and limitations. Install any additional PHP extensions required by those packages; `composer check-platform-reqs` checks the actual environment.

### Running the generated project

Run commands from the generated project root.

| Command | Availability and behavior |
| --- | --- |
| `php bin/console.php list` | All presets: list available console commands. |
| `php bin/console.php router:list` | HTTP presets: list registered routes. |
| `php bin/console.php app:build` | All presets: prepare and publish a build generation. |
| `php bin/console.php app:clean` | All presets: unpublish the current generation. |
| `composer serve` | HTTP presets: local PHP development server at localhost:8000. |
| `composer serve:websocket` | With WebSocket installed: run the configured WebSocket application. |
| `composer test` | With dev dependencies: execute the generated project's chosen test runner. |
| `composer analyse` | With dev dependencies: run PHPStan on the generated project. |

The HTTP welcome route is `GET /`. With templates it renders `templates/welcome.phtml`; without templates it returns a welcome response containing `status: ok` and a message. The WebSocket stub registers `App\WebSocket\WelcomeApplication`, sends a greeting on connection and echoes text messages. By default the server listens at `ws://127.0.0.1:8080/ws`. Configure the bind address, port, path, allowed origins and application authorization before exposing it publicly. The default origin list is `['*']`; requests without an Origin header are also accepted by the origin check. Origin filtering is not authentication. See the [WebSocket Server configuration reference](https://github.com/componenta/websocket-server/blob/v2.0.0/README.md).

### Configuration and extension points

The template maps the `App` namespace to `src/` via PSR-4. The installed Componenta Composer plugin generates `config/componenta-providers.php` from installed packages' metadata; keep its explicit Composer plugin authorization. Do not edit the generated provider list by hand.

| File or directory | Purpose |
| --- | --- |
| `.env`, `.env.local` | Environment configuration. The installer creates `.env` with `APP_ENV=development` and `APP_DEBUG=true` if absent. Existing process values override both files; `.env.local` overrides `.env`. |
| `config/config.php` | Returns `Componenta\App\Config\ConfigDefinition`; chooses configuration providers and discovery directories (default: `src`). |
| `config/container.php` | Creates the PSR-11 container from runtime configuration and dependency definitions. |
| `config/autoload/` | `global.php`, `local.php`, `*.global.php`, `*.local.php` and their `.json` equivalents. Matching files are read in lexical order, not in two separate global/local passes. |
| `src/ConfigProvider.php` | Initial application provider; uses `Componenta\App\Config\AsConfig` and preset-specific middleware configuration. |
| `config/console.php` | Console command service IDs under `Componenta\App\Console\ConfigKey::COMMANDS`. |
| `config/routes.php` | HTTP route declarations via the supplied `Componenta\Http\Router\Routes` object. |
| `config/pipeline.php` | HTTP middleware registration via the supplied `HttpBootTargetInterface` object. |
| `config/websocket.php` | WebSocket application selection via the supplied `WebSocketBootTargetInterface` object. |
| `templates/` | HTTP error template and optional welcome template. |

Only the files relevant to selected integrations are generated. The default PHP timezone is UTC; set `APP_TIMEZONE` to a valid PHP timezone identifier when the application needs another timezone. Invalid values fail ordinary bootstrap. The template ignores `.env` and `config/autoload/*.local.php`, but not every supported local filename. If you use `.env.local`, `local.php`, or local JSON files for secrets, exclude them explicitly from version control and public artifacts. Do not rely on the filename alone to protect secrets. Configure authentication credentials, session storage and database connections explicitly for your application.

Configuration is composed in every environment. The default definition loads package providers, discovered attribute providers, console configuration and the configured global/local PHP or JSON files. The container shares the resulting runtime Config with DI factories, including through `Componenta\Config\ContainerValue::$config`. Environment values are loaded into the Config snapshot; loading dotenv files does not mutate PHP process globals. For application settings read the configuration/environment through the documented Config API rather than assuming dotenv values are available through `getenv()`.

Configuration providers run in order. Later scalar values replace earlier values; maps merge recursively, lists append, and a change between nonempty list and map shapes replaces the earlier value. An empty array does not clear an existing array. In a PHP configuration map, use `Componenta\Config\ConfigOverride::replace($value)` as the value of a key to replace its subtree or `ConfigOverride::remove()` to remove the key. These markers cannot be used as elements of an appended list. Dependency definitions have separate merge rules; consult the [Config reference](https://github.com/componenta/config/blob/v4.0.0/README.md#provider-composition). For example, to replace the WebSocket origin list rather than extend it, add the following to a configuration file loaded after any conflicting settings:

```php
<?php

use Componenta\Config\ConfigOverride;
use Componenta\WebSocket\Config\ConfigKey;

return [
    ConfigKey::ALLOWED_ORIGINS => ConfigOverride::replace(['https://example.com']),
];
```

This applies only to a project with WebSocket installed. Replace the example origin with the intended browser client's origin; enforce authorization independently.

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

If a prepared build already exists, set `APP_DISCOVERY_SOURCE=1` in your local environment for this example (or rebuild after adding the class). In source mode, start `composer serve` in the project root and open <http://localhost:8000/health>. The expected response is HTTP 200 with JSON `{"status":"ok"}`. Rebuild after adding the route if using prepared artifacts; a published discovery map may otherwise omit the new class. The template's own welcome controller uses the same attribute and array response convention.

Console commands may be listed in `config/console.php` under `Componenta\App\Console\ConfigKey::COMMANDS` or discovered under `src/` using Symfony's `#[AsCommand]` attribute. Register only command services compatible with the console integration.

The generated entry points load Composer and call `Componenta\App\run()` for their execution scope. On an uncaught startup error they log the exception to `log/error.log`. The HTTP entry point renders the fallback error template and sets status 500 if headers have not been sent; CLI and WebSocket entry points write a generic message to stderr and exit with code 1. The CLI entry point handles `app:build` and `app:clean` before ordinary application bootstrap. Keep that ordering if customizing the entry point.

The packages supply the reusable runtime APIs:

- [App](https://github.com/componenta/app/blob/v6.0.0/README.md) — scopes, configuration composition, bootloaders, discovery and preparation.
- [App Console](https://github.com/componenta/app-console/blob/v6.0.0/README.md) — command registration, console boot target and maintenance commands.
- [Config](https://github.com/componenta/config/blob/v4.0.0/README.md) and [DI](https://github.com/componenta/di/blob/v6.0.0/README.md) — configuration, dependency definitions and container contracts.
- [Router App](https://github.com/componenta/router-app/blob/v6.0.0/README.md) and [Interceptor](https://github.com/componenta/interceptor/blob/v4.0.0/README.md) — routes and runtime interception.
- [CQRS App](https://github.com/componenta/cqrs-app/blob/v6.0.0/README.md), [Policy](https://github.com/componenta/policy/blob/v4.0.0/README.md) and [Validation App](https://github.com/componenta/validation-app/blob/v4.0.1/README.md) — handlers, authorization and validation.
- [Auth App](https://github.com/componenta/auth-app/blob/v3.0.0/README.md), [Cycle App](https://github.com/componenta/cycle-app/blob/v3.0.0/README.md) and [WebSocket App](https://github.com/componenta/websocket-app/blob/v3.0.0/README.md) — optional application integrations.

## Deployment and application preparation

Use a production HTTP server with `public/` as the document root, serving public static files directly and dispatching application routes to `public/index.php`. Keep configuration, credentials, logs, storage and build artifacts outside the document root. Set `APP_ENV=production` and `APP_DEBUG=false` in the deployed configuration. `APP_DEBUG` selects the error-handler integration's debug rendering and logging; it does not replace PHP's own `display_errors` setting, which should be off in production. Ensure the application can write its required runtime and log directories. PHP build artifacts are trusted executable files: restrict write access to the build directory to trusted deployment identities. Prepared artifact readers reject symlink files and group/other-writable files on POSIX. The template ignores `composer.lock`; for an application, adjust that rule and commit or otherwise preserve the resolved lock for reproducible deployments.

Preparation is optional. Production does not automatically require, create or refresh artifacts. In the final immutable release directory, install production dependencies from the preserved lock:

```sh
composer install --no-dev --optimize-autoloader
composer check-platform-reqs --no-dev
```

For preparation, configure the same production environment for the build and runtime. For example, put the following settings in the deployment's `.env` file, or supply equivalent process environment values:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_BUILD_ID=release-1
```

Existing `.env.local` or process environment values can override these file settings. Run:

```sh
php bin/console.php app:build
```

The example ID is a placeholder for an immutable code release and structural configuration profile. Keep the same effective `APP_BUILD_ID` in runtime processes, with the same build-affecting configuration. A supplied ID must not be empty or whitespace-only. The build identity must match exactly, including whether it is present: an omitted runtime ID does not match a build with an ID, and vice versa. A mismatch prevents use of the publication. Use different IDs for incompatible code, dependencies or structural configuration. To operate without an explicit ID, omit it from both build and runtime and deploy code and artifacts together; rebuild after structural changes. Runtime does not hash the source tree to detect changes. Discovery records retain source filenames, so do not copy artifacts to incompatible filesystem roots.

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
| `cycle.schema` | Optional ORM schema, when explicitly enabled and not supplied by application configuration |

Providers, attributes, services and unsupported optional cases continue to use their runtime behavior. App can select prepared discovery independently of `APP_ENV`. Individual integration readers have their own selection rules: Router App normally uses prepared routes only when `APP_ENV=production` and `Componenta\Http\Router\ConfigKey::COMPILED_PIPELINE` is enabled (default true). Requiring `router.routes` selects prepared routing regardless of `APP_ENV` and rejects disabled compilation. Calling `RouteLocatorInterface::getRoutes()` with a nonempty context array selects source routing for that call; an omitted or empty context uses the ordinary configured path. Validation App uses native declarations in development, even when a valid required validation map has been checked; outside development it can use prepared rules and native fallback for DTOs missing from the map. Interceptor 4 uses its own runtime attribute cache.

Cycle schema preparation is disabled by default. To enable it, set `Componenta\Cycle\App\ConfigKey::PREPARE_SCHEMA` to `true` in application configuration. Explicit ORM schema configuration takes precedence over prepared data. If neither an explicit schema nor a usable enabled optional artifact is available, Cycle uses an empty schema, not automatic runtime compilation. Provide a usable schema via the Cycle commands or the enabled build participant before using ORM. Preparation can read database metadata but does not execute migrations or synchronize tables. See the [Cycle App schema instructions](https://github.com/componenta/cycle-app/blob/v3.0.0/README.md#optional-application-build).

### Publication, recovery and worker lifecycle

The build publishes one generation under `var/cache/build/generations/` and changes `current.json` only after all builders succeed. A compilation failure returns a nonzero exit status and leaves the previous publication selected. Unsupported optional optimizations can explicitly report a skip; runtime behavior on a missing optional artifact is defined by the owning integration. The protocol does not undo arbitrary external side effects.

When a publication is selected, each bootstrap pins one generation. Restart workers after deploying code and preparing artifacts. Rebuild and cleanup do not change the pinned generation of an existing worker.

```sh
php bin/console.php app:clean
```

This command removes the publication pointer, not retained generation directories; it does not load configuration providers. After successful cleanup and until the next publication, a new bootstrap without a required-artifact policy uses the integrations' absent-artifact behavior. A bootstrap with a nonempty required-artifact policy fails because the publication is missing. Remove old and failed generation directories only offline, after all processes referencing them stop. Do not delete the active publication or its generation while serving traffic.

Set `APP_DISCOVERY_SOURCE=1` before bootstrap to bypass prepared metadata when diagnosing optional preparation. Missing or incompatible optional data uses the integration's documented fallback (for example source routes, native validation rules, or explicit/empty Cycle schema). To enforce a deployment policy, pass an explicit `requiredArtifacts` list to both `Componenta\App\Build\ApplicationBuildRunner::build()` and `Componenta\App\Config\ConfigFactory::create()` in the application's customized build and runtime paths. For example, an HTTP application may require `app.discovery`, `app.config-providers`, `app.boot`, `console.commands` and `router.routes`. The build store requires every listed artifact to have been written and be readable before publication; on runtime load it checks identity, manifest and readability. It does not know each consumer's expected schema version or domain structure. Domain readers must check those when resolving their services. A successful build or console bootstrap alone does not establish that all required domain payloads are usable. The runtime source override is incompatible with a nonempty required list. Set the same policy in both entry paths: adding `requiredArtifacts` only in `config/container.php` does not enforce it in the generated CLI's early `BuildConsole` dispatcher. For a strict build, customize that dispatch or use a separate deployment entry point calling `ApplicationBuildRunner::build()` directly with the policy, then exercise the actual runtime integrations before activation.

If requiring `validation.rules`, use Validation App 4.0.1 or later compatible release: 4.0.0 can bypass the required-map check in development or fall back on a malformed map. Version 4.0.1 validates required payloads even in development. If requiring `cycle.schema`, enable schema preparation and do not supply a separate explicit schema; otherwise that artifact is not the selected schema source. See [App's build API](https://github.com/componenta/app/blob/v6.0.0/README.md) for exact usage.

### Extending the build

Register builder service IDs in `Componenta\App\ConfigKey::BUILDERS`. Each custom participant implements:

```php
public function build(\Componenta\App\Build\BuildContext $build): void;
```

This is the method signature of `Componenta\App\Build\ApplicationBuilderInterface`, not a standalone executable declaration. Use `$build->write('vendor.artifact', $payload, schemaVersion: 1)` to stage a portable array payload, or `$build->skip('vendor.artifact', $reason)` for a deliberately unsupported optimization. Use unique lowercase artifact IDs that start with a letter, contain letters/digits, and may use single dot, underscore or hyphen separators followed by a letter or digit. Each successfully written or skipped ID can be used only once; the schema version must be positive and the skip reason nonempty. The payload must be an array of supported portable values (nested arrays, scalars, null and enum cases), not live services or closures. The context is valid only for the current build. Unexpected exceptions must propagate. Inject source dependencies through the constructor; do not write active artifact files, read outputs of other participants in the same run, or perform database migrations through the build protocol.

At runtime, call `$container->has(\Componenta\App\ConfigKey::PREPARED_BUILD)` on the application container before resolving that same service ID as `Componenta\App\Build\PreparedBuild`; autowiring availability is not a valid test. Readers validate payload schemas and respect the explicit required-artifact policy. Refer to [App](https://github.com/componenta/app/blob/v6.0.0/README.md) for the complete extension contract.

## Migrating from Skeleton 5

Skeleton is a project template, not an ordinary runtime dependency. For an existing application, compare its entry points, configuration and dependencies with a freshly generated Skeleton 6 project rather than overwriting application files.

- Upgrade to PHP `^8.5.13` and the compatible Componenta 6 graph described in [preset compatibility](preset-compatibility.md).
- Update the configuration/container composition and scope registration to App 6 and DI 6 contracts. App 6 replaces `APP_ADAPTERS` application registration with `APPLICATIONS`; boot-target adapters remain separate.
- Keep the early `BuildConsole` dispatch in the CLI entry point. Use full command names for deployment.
- Migrate custom builders to `build(BuildContext $build): void`. Remove per-builder cleaners and independent artifact paths. Old flat maps and earlier incompatible publication formats must be rebuilt; optional readers use their documented absent-artifact behavior.
- Interceptor 4 needs no separate Interceptor App builder integration. Update consumers to the selected runtime packages.

Review the migration instructions of each installed package and exercise the application's own behavior before deploying. The generated `composer test` smoke test checks the container, runtime Config service and `app:build` help. It does not send an HTTP request, connect to a WebSocket, or verify your application's authorization and persistence behavior. Passing the template smoke tests does not establish application-specific correctness.
