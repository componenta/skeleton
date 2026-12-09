# Skeleton 6 preset compatibility

Skeleton 6.0.0 is a published Composer project. All presets require PHP `^8.5.13`, Composer 2 with plugin API `^2.6` and the extensions declared by the selected dependencies.

The installer selects stable version constraints for the following integration families:

| Integration family | Preset availability |
| --- | --- |
| App 6, App Console 6, Config 4, DI 6, Validation 4, Validation App 4, Error Handler App 2, Composer Plugin 2 | All presets |
| App HTTP 4, HTTP 2, Router 4, Router App 6, Interceptor 4 | Web, API, Full |
| CQRS App 6, CQRS 5, CQRS Policy 4.1, Policy 4 | Web, API, Full by default |
| Templater App 1.3 | Web, Full by default |
| Auth 4, Auth App 3, Auth HTTP 2, split Auth method/session packages, Cycle App 3, CQRS Transaction Cycle 3.1 | Full by default |
| WebSocket App 3, WebSocket Server 2, Clock 2 | WebSocket by default; optional on other presets |

The generated project's manifest and Composer lock are authoritative for exact package versions, adapters and extensions. An explicit required-artifact policy for `validation.rules` needs Validation App 4.0.1 or later compatible release; 4.0.0 is allowed by Skeleton's installer but does not enforce every required-map validation case. See the [Validation App 4.0.1 contract](https://github.com/componenta/validation-app/blob/v4.0.1/README.md).

## Published-release verification

The [6.0.0 release workflow](https://github.com/componenta/skeleton/actions/runs/48119874104) also passed the dependency-resolution checks for nine runtime graphs: CLI, API with Nyholm, Full, Full with WebSocket, WebSocket, and Web with each of the four PSR-7 adapters. Those checks resolve dependencies without installing the nine generated applications. They are separate from the five-preset smoke-test gate below.

The [December 9, 2026 release integration run](https://github.com/componenta/skeleton/actions/runs/48362043347) on the main-branch harness tested Skeleton **6.0.0** from published Composer ZIP distributions twice: with normal dependency selection and with `--prefer-lowest --prefer-stable` (the release runner's `--prefer-lowest` option). All five default presets passed in both runs.

| Preset | Componenta packages (normal / prefer-lowest) |
| --- | ---: |
| Web | 54 / 53 |
| Full | 75 / 74 |
| API | 52 / 51 |
| CLI | 37 / 36 |
| WebSocket | 39 / 38 |

The release gate installs the generated projects, checks platform requirements, generates the Composer provider list, publishes a build generation, boots the console and executes the generated application smoke test. The normal Web run uses Composer's noninteractive `create-project`; the other profiles select their preset with remaining defaults.

The prefer-lowest run checks a compatible graph selected with Composer's lowest-version preference, not every possible version combination. This is evidence of package resolution, project generation and the tested bootstrap/build path. It does not cover every interactive option combination, HTTP request, WebSocket connection, authentication workflow, database migration or production configuration. The Full preset supplies the Auth method/session integrations and Cycle ORM, but requires application-specific configuration for credentials and storage.

To reproduce the published-release gate from a Skeleton repository checkout:

```sh
php integration/release.php --version=6.0.0
php integration/release.php --version=6.0.0 --prefer-lowest
```

The separate source and candidate ZIP checks are documented in the [integration runner](../integration/README.md). See the [application guide](application.md) for consumer configuration and deployment.
