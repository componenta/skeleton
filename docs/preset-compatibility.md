# Skeleton preset compatibility

The integration gate installs an exact Skeleton version through Composer and checks all five generated projects.

| Preset | Components exercised by project generation |
| --- | --- |
| Web | HTTP, Nyholm PSR-7, templates, CQRS and policy |
| Full | Web packages, the split Auth packages, sessions, Cycle ORM and CQRS transactions |
| API | HTTP, Nyholm PSR-7, CQRS and policy |
| CLI | Console and the application build runtime |
| WebSocket | Console, Clock and WebSocket App |

Web runs the normal noninteractive Composer create-project command. Composer downloads the same Skeleton ZIP for the other profiles, then the gate invokes `Installer::install` with the selected preset and the remaining defaults. Every generated project installs its own dependencies, checks platform requirements, generates the package provider list, publishes a build generation, boots the console and runs its application smoke test.

The Full preset installs the Auth 4 family and its HTTP, session, JWT, password, magic-link, OTP and remember-me packages. The generated skeleton still requires application-specific configuration for credentials and storage. The WebSocket preset installs App 3 and Clock 2. The gate checks WebSocket project generation and the console build. Tests for connections and application handlers belong to the WebSocket packages.

To check a published Skeleton version against Packagist, run `php integration/release.php --version=X.Y.Z`. To use a local Composer repository containing candidate ZIPs, pass `--catalog=/path/to/packages.json` with the same exact Skeleton version. The candidate mode verifies each selected Componenta package against catalog versions, archive references and checksums. Both modes retain generated manifests, dependency locks, command output and a JSON report.

See [the integration runner](../integration/README.md) for prerequisites and workspace options.
