# Componenta Skeleton

[Русский](README.ru.md)

Create a Componenta application with a configured dependency container, console, validation and optional HTTP, CQRS, authentication, database and WebSocket integrations.

## Quick start

Skeleton 6 requires PHP `^8.5.13` and Composer 2 with `composer-plugin-api ^2.6`. Enable the ctype, json, mbstring and tokenizer extensions and those required by Composer for the selected dependency graph. Keep Composer scripts and the explicitly authorized package plugins enabled.

The command below installs the published Skeleton 6.0.0. Use the [integration instructions](integration/README.md) to test the local 6.1 candidate with Auth 5 and CQRS Policy 5.

```sh
composer create-project componenta/skeleton my-app 6.0.0
cd my-app
php bin/console.php list
```

Choose a preset during installation. The default Web preset also starts locally with:

```sh
composer serve
```

Open <http://localhost:8000/> to see the welcome page. For the API preset without templates, the same endpoint returns a JSON welcome response. The development server is not a production server.

The default HTTP route accepts GET. Unknown paths return 404. Unsupported methods on `/` return 405 with `Allow: GET`. The API preset uses JSON routing errors.

Use `composer test` to run the generated smoke test and `composer analyse` to run PHPStan at its maximum level.

## Presets

| Preset | Default integrations |
| --- | --- |
| Web | HTTP, routing, Plates templates, CQRS, authorization |
| API | HTTP, routing, CQRS, authorization |
| Full | Web, authentication, sessions, Cycle ORM and CQRS transactions |
| CLI | Console |
| WebSocket | Console and WebSocket application |

All presets include the application runtime, console, configuration, DI and validation. Noninteractive installation selects Web with Nyholm PSR-7 and Pest. Interactive installation offers Nyholm, Diactoros, Guzzle or Slim for HTTP, Plates or no template renderer, Pest or PHPUnit, and additional integrations where applicable. Full uses Nyholm, Plates and Pest. Authentication enables CQRS and policy integration; WebSocket can be added to another preset.

## Configure and run

- Put application classes under `src/` (namespace `App`), configuration under `config/autoload/`, and project providers marked with `#[AsConfig]` under `src/`.
- HTTP: use `public/index.php` as the entry point, `config/routes.php` for routes and `config/pipeline.php` for middleware.
- Console: use `php bin/console.php list` and register commands in `config/console.php` or with Symfony's `#[AsCommand]` attribute.
- WebSocket: configure `config/websocket.php` and run `composer serve:websocket` if installed.

The installer creates a local `.env` with development defaults. Configure credentials and storage before using authentication or ORM integrations. Keep local secrets out of version control; the template does not ignore every supported local configuration filename.

## Deployment

Set `APP_ENV=production` and `APP_DEBUG=false` in the deployed environment. Disable PHP error display in production. HTTP deployments must expose only `public/` as the document root and dispatch application routes to `public/index.php`. Preserve the application's resolved `composer.lock` for reproducible installations.

Install production dependencies:

```sh
composer install --no-dev --optimize-autoloader
```

For optional preparation, set a nonempty, immutable `APP_BUILD_ID` (for example `release-1`) in the deployed environment before running `php bin/console.php app:build`. Use the same ID and structural configuration at runtime. Rebuild after structural code or configuration changes and restart workers. Production does not require preparation by default. Integrations such as Cycle ORM still require their own schema configuration. `php bin/console.php app:clean` unpublishes the current build without deleting generations still needed by running workers.

See the [application guide](https://github.com/componenta/skeleton/blob/main/docs/application.md) for configuration, extension points, build behavior, deployment requirements and migration from earlier versions. See [preset compatibility](https://github.com/componenta/skeleton/blob/main/docs/preset-compatibility.md) for verified installation scope. These online guides include documentation corrections made after the 6.0.0 archive was published.

[MIT](LICENSE)
