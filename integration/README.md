# Application build integration

Run the source graph and tests locally or in GitHub Actions:

```sh
php integration/run.php
php integration/run.php --sources=/absolute/path/to/componenta-checkouts
```

PHP compatible with `^8.5.13`, Composer 2 and Git must be on `PATH`. SQLite, DOM, mbstring and the other declared package extensions must be installed. The runner does not ignore platform requirements.

`sources.json` declares every Componenta library used by this gate, its source revision and its projected package version. Source entries use commit SHAs or release tags; the resolved commits are recorded for reproducibility. A projected version lets Composer check the candidate graph before publication. Every run records the actual resolved commits in `source-lock.json` and the resolved dependency graph in `composer.lock`.

For a revision newer than a published tag, the projected version identifies its next release according to the changes since that tag. It must not reuse the version of the earlier published code.

A source entry can declare a published preset release as a version and exact commit under "presetRelease". The shared source suites exercise the candidate version. Generated presets and the candidate ZIP gate use the named published release when the installer still selects its stable line. The runner checks the locked ZIP against that version and commit. The installer manifest is preserved in the generated snapshot.

The installer, source graph and candidate ZIP checks use Auth 5, Auth Session and Auth Session Database 2.1, Auth Session HTTP 4, CQRS Policy 5 and native Queue delivery. The current inventory has no published-version overrides. The deployment versions and source paths are checked in both modes.

The source runner also installs, builds, and smoke-tests each preset with pinned sources. `sourceOnlyPresets` lists the direct requirements that need a candidate major in each disposable Installer output. An empty list keeps the generated requirement ranges. The runner checks installed Componenta packages against the dependency and source locks and records the results under `sourceOnlyPresets` in the report. Manual Skeleton workflow runs also exercise the same pinned packages with Composer's `--prefer-lowest --prefer-stable` and record their own locks under `sourceOnlyLowestPresets`. Use `--source-presets-lowest` with the source runner to enable this additional pass locally.

The remote mode fetches public GitHub sources. A package workflow can override exactly one inventory entry with `COMPONENTA_REPOSITORY=componenta/package` and `COMPONENTA_REVISION=<commit>`. Both values are required together. The reusable workflow takes these values as `repository` and `revision` inputs. Use `repository` in an inventory entry when its GitHub repository differs from the Composer package name, as with `componenta/http-cookie`.

The source graph installs the same Redis transport for Queue, Lock Redis and Rate Limiter Redis. Use an isolated Redis 7.4 instance. Set `COMPONENTA_TEST_REDIS_PORT` for Queue and CQRS Policy and `REDIS_ENDPOINT` for Rate Limiter. The Linux workflow also runs the shared transport and lock integration tests against this instance. Their process fixtures require PCNTL.

The File Writer co-installation check covers reading a prefix across atomic replacement. Windows skips the open-file replacement case because the platform can refuse the rename.

The inventory pairs the Validation App tests with Validation 4. Use local mode to verify new changes to either package against the same dependency graph.

Local mode copies tracked and nonignored untracked files from each named checkout. Locally deleted files stay deleted in the copy. Each snapshot records its commit, dirty file list, content digest and copied file count. Pass `--inventory=/path/to/sources.json` with `--sources` to test a different local combination. A source entry can specify its checkout directory with `directory` when it differs from the package name. The runner records the inventory digest. A dirty snapshot cannot be reproduced from its Git commit alone. Input checkouts and their installed dependencies are never changed. Source symlinks that leave a checkout are rejected.

Checkout directories may themselves be symlink aliases or linked Git worktrees. The runner resolves each input checkout before checking the workspace location and copying its files, so an alias cannot hide an input directory from these checks.

Child processes discard inherited Composer manifest/vendor overrides, platform-ignore switches and Git work-tree overrides so they cannot redirect the gate to another project. Authentication, proxy, mirror and cache settings remain available. The generated Composer project explicitly keeps its vendor and binary directories inside the workspace.

Each execution creates a new `integration/.work/<run>/` directory. An explicit `--work=/new/absolute/directory` is also supported. The directory must not already exist. The workspace contains copied sources, the generated Composer project, dependency lock, source lock, JSON report and individual command/JUnit logs. Keep the workspace if a local dirty snapshot needs to be inspected or rerun manually.

The shared source graph applies the `sourceOnlyPresets.web` entries to a copy of the root Web requirements. All five preset override lists are empty. The root manifest and the installer both require CQRS Policy ^5.0. The generated Composer project intersects these runtime requirements, every tested package's development requirements, the CQRS integration manifest and the declared test tools. All inventoried libraries are installed from their copied paths at their explicit projected versions. Their own runtime requirements and conflicts remain active. There are no `replace` declarations or ignored platform requirements. Composer scripts are disabled; the Componenta Composer plugin is not activated for this test workspace. Its provider-generation behavior is separate from application build testing.

Suites using `test.nativeComposer: true` install their own development toolchain in the isolated package copy, using the same projected Componenta source snapshots as the shared graph. This supports subprocess tooling such as DI's Pest mutation worker, which expects a package-root Composer installation. The runner passes the projected version of the package being tested as `COMPOSER_ROOT_VERSION` only to its Composer subprocesses. It verifies the installed root metadata and checks the native lock against the shared source version map.

On PHP 8.6 the shared project selects Pest 5 and PHPUnit 13 from 'testTools86'. These two tools belong to the shared test process. All other development requirements and all runtime constraints are still resolved by Composer. On PHP 8.5 Composer intersects the package test requirements as usual. Native Composer suites use the versions allowed by their own manifests on both platforms.

Tests run in separate PHP processes. Warnings and risky tests fail the run. Individual checks have separate temporary directories so concurrent analyses cannot overwrite one another's cache. The official Pest executable is copied unchanged into each test project so Pest resolves that project's tests and hooks. A small project autoloader uses the shared Composer installation and adds that project's test namespaces. PHPUnit suites use their existing configuration, or an explicit bootstrap and test directory where the package has no configuration. The runner executes all declared suites, requires a successful process exit, at least one non-skipped test and no JUnit failures or errors in each suite. Partial skips are permitted and recorded in the report; a green run does not mean every declared test executed.

The gate covers Skeleton's installer, application build adapters, all four PSR-7 adapters, CQRS in source and prepared modes, native Queue delivery and actor-aware Policy, locking, retry and transactions. It also covers Auth and session integration, optional Cycle schema preparation, the native Composer suites and PHPStan checks for Skeleton, CQRS App and App RoadRunner. GitHub Actions provisions Redis for Queue and MySQL and PostgreSQL for Queue Cycle and Auth Session. Queue Cycle also runs SQLite and Queue Console exercises actual POSIX signals on Linux. Use the workflow's test environment locally and inspect the report for skips. The [source inventory](sources.json) defines the exact suite and dependency selection. Each lock is checked for retired CQRS Transport packages.

The Interceptor package registers its own configuration provider. The archived Interceptor App package is outside the integration graph. The Rate Limiter suite uses `windowsArgs` to report a skipped file-link test when Windows denies symlink creation. Its strict defaults still apply on Linux.

The runner generates Web, Full, API, CLI and WebSocket projects through `Installer::install` in disposable copies. Web uses noninteractive defaults. The other four select their preset and keep the remaining defaults. Each unmodified manifest is saved as `presets/<name>/composer.generated.json`. Composer then adds the path repositories and resolves the generated runtime and development requirements with `--no-install --no-scripts --no-plugins`. The release gate installs and exercises each generated project.

Each installed HTTP preset starts its public entry point on a temporary loopback port in production mode. The check verifies the welcome page media type and HTML or JSON content, a missing route, unsupported POST and HEAD methods, the `Allow: GET` header and an empty HEAD response. The runner needs `proc_open` and loopback HTTP streams. The Skeleton PHPStan check uses `integration/phpstan.neon` at maximum level and covers the installer, integration scripts, tests and PHP actions.

Other packages can call the central workflow on the maintained main branch:

```yaml
jobs:
  application-build:
    uses: componenta/skeleton/.github/workflows/build-integration.yml@main
    with:
      repository: ${{ github.repository }}
      revision: ${{ github.sha }}
    permissions:
      contents: read
```

For reproducible callers, pin the workflow to a reviewed commit SHA instead of the moving main ref. The workflow uploads source/dependency locks, logs and reports even after a failed run. A local passing run does not establish that a remote GitHub Actions run has passed.

## Standalone integration projects

The CQRS App and Validation App projects can still run Composer on their own. Their path repositories use versions generated from `sources.json`. The source runner checks these manifests before resolving the shared graph. It reports the project, package and both versions on drift. It never writes to the input checkouts.

Run these commands from Skeleton with the Componenta checkouts side by side. The first command only checks the maps. Use the second to update them, then review and commit the affected `integration/composer.json` files in their own repositories.

```sh
php integration/sync-versions.php --sources=/path/to/checkouts
php integration/sync-versions.php --sources=/path/to/checkouts --write
```

Each integration project defaults to the integration directory. Queue App selects integration/ecosystem and declares a separate list of packages for each path repository. The check compares the combined version map with the transitive requirements. Update the reviewed dependency lists and the corresponding repositories together. Automatic writes apply only to a single wildcard repository. Its version map covers Componenta requirements of the integration project, including its development requirements, and their transitive runtime dependencies. The source version is used even when the installer has a separate `presetRelease`. To test a different compatible version, set a project-specific `versionOverrides` object keyed by package name, for example `{"componenta/clock": "2.0.0"}`. Unused overrides fail the check. Composer still enforces the declared version constraints.

## Composer checks for individual packages

Jobs on `dev` can test a projected dependency before its release. Use the source-packages action after PHP setup and before Composer resolves the project. Pin the action to the reviewed Skeleton commit containing both the action and its inventory.

```yaml
- uses: componenta/skeleton/.github/actions/source-packages@<full-skeleton-commit>
  with:
    packages: config http
```

The action reads the version and exact commit of each listed package from `integration/sources.json`. It loads that revision's Composer metadata, checks the package name and prepends a package repository with the matching GitHub ZIP. Composer keeps resolving the declared constraints and all unlisted dependencies. The action only changes the disposable runner copy. Existing path repositories remain available. Use `manifest` to select a different Composer file relative to the workspace root.

When updating the action while keeping an existing package revision, specify a single name in `packages` and its full SHA in `package-commit`. The version and repository still come from the inventory.

The action runs for pushes to `dev`, its manual checks and pull requests involving that branch. Other branches keep their usual resolution. A source must have a numeric version and a full commit SHA. A tag alone does not qualify.

## Released package integration

Check all five generated projects against an exact published Skeleton version (for example 6.0.0). [Verified preset scope](../docs/preset-compatibility.md):

```sh
php integration/release.php --version=X.Y.Z
```

The GitHub Actions workflow accepts the same version as its manual `release_version` input. The release gate checks installation, platform requirements, provider generation, `app:build`, console bootstrap and the generated test suite for each preset. The workflow exercises normal dependency resolution and Composer's `--prefer-lowest --prefer-stable` preference from Packagist and uploads the resulting Composer locks. These are two compatible graphs, not exhaustive verification of every supported version combination. An inventory entry can set `releaseRef` when the same runtime is already published and the audited source additionally contains test changes. Pass `--inventory=integration/sources.json` on the command line when the run must enforce the planned versions and ZIP references. The report records the selected versions and references from each Composer lock.

To run the same checks against a local Composer ZIP repository before publishing:

```sh
php integration/release.php --version=X.Y.Z --catalog=/absolute/path/to/packages.json
```

Use a Composer repository `packages.json` that contains Skeleton and every required Componenta version with ZIP distribution metadata. The catalog must include a checksum for the Skeleton archive. The runner uses an isolated Composer home and restricts Componenta resolution to that catalog. Packagist supplies third-party packages. The generated project's manifest stays free of local repositories. The `candidate_zips` workflow input creates the catalog from the verified remote source run and tests them with both Composer dependency preferences. Use `--prefer-lowest` with the local command to exercise Composer's lowest-version preference for third-party dependencies within the catalog's compatible graph.

The candidate ZIP workflow writes `candidate-catalog/inventory.json` from the verified source lock. This includes the calling repository’s exact revision. Pass that inventory with the catalog to check the Skeleton ZIP and all locked Componenta commits, including any revision supplied by the caller.

The candidate ZIP workflow uses the published archive when its version and commit match the inventory. It builds archives for the remaining candidates from the verified source lock. Entries with an explicit `releaseRef` require the matching published archive.

Both runners accept `--work` for a new absolute path, including Windows drive paths. Set `COMPONENTA_COMPOSER_PHAR` to use a Composer PHAR with the same PHP executable as the gate. On Windows the source runner uses NTFS junctions for shared Composer metadata. The test for an actual relative file symlink reports a skip when PHP cannot create one.
