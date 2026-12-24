<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/functions.php';
require_once dirname(__DIR__) . '/SourcePackages.php';

final class ProcessIsolationTest extends TestCase
{
    private string $root;
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/componenta-integration-process-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        mkdir($this->root . '/empty-hooks', 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($path);
                continue;
            }
            if (PHP_OS_FAMILY === 'Windows' && !$entry->isLink()) {
                // Git writes immutable objects as read-only files.
                chmod($path, 0600);
            }
            unlink($path);
        }
        rmdir($this->root);
    }

    public function testComposerCannotReplaceTheSelectedManifestOrWriteIntoAnotherVendor(): void
    {
        $project = $this->composerProject('selected');
        $unrelated = $this->composerProject('unrelated');
        $this->setEnvironment('COMPOSER', $unrelated . '/composer.json');
        $this->setEnvironment('COMPOSER_VENDOR_DIR', $unrelated . '/vendor');
        $this->setEnvironment('COMPOSER_BIN_DIR', $unrelated . '/bin');

        $result = command(composerCommand(
            'update', '--no-interaction', '--no-plugins', '--no-scripts', '--no-audit', '--no-progress',
        ), $project, $this->root . '/composer.log', false);

        self::assertSame(0, $result['exitCode'], $result['output']);
        self::assertFileExists($project . '/composer.lock');
        self::assertFileExists($project . '/vendor/autoload.php');
        self::assertFileDoesNotExist($unrelated . '/composer.lock');
        self::assertDirectoryDoesNotExist($unrelated . '/vendor');
        self::assertDirectoryDoesNotExist($unrelated . '/bin');
    }

    public function testComposerCannotInheritAnIgnoredPlatformRequirement(): void
    {
        $project = $this->composerProject('platform', ['ext-componenta-integration-missing' => '*']);
        $this->setEnvironment('COMPOSER_IGNORE_PLATFORM_REQS', '1');
        $this->setEnvironment('COMPOSER_IGNORE_PLATFORM_REQ', 'ext-componenta-integration-missing');

        $result = command(composerCommand(
            'update', '--no-install', '--no-interaction', '--no-plugins', '--no-scripts', '--no-audit', '--no-progress',
        ), $project, $this->root . '/platform.log', false);

        self::assertNotSame(0, $result['exitCode'], $result['output']);
        self::assertStringContainsString('ext-componenta-integration-missing', $result['output']);
        self::assertFileDoesNotExist($project . '/composer.lock');
    }

    public function testComposerResolvesTheExactSourceZipAndKeepsExistingRepositories(): void
    {
        $path = $this->composerProject('unification', ['componenta/config' => '^4.1']);
        $manifest = $path . '/composer.json';
        $ref = str_repeat('a', 40);
        $sources = ['componenta/config' => ['version' => '4.1.0', 'ref' => $ref]];
        $metadata = static fn (string $url): string => json_encode([
            'name' => 'componenta/config', 'require' => ['php' => '^8.4'], 'license' => 'MIT',
        ], JSON_THROW_ON_ERROR);
        SourcePackages::configure($manifest, $sources, ['config'], $metadata);
        $result = command(composerCommand(
            'update', '--no-install', '--no-plugins', '--no-scripts', '--no-audit', '--no-progress',
        ), $path, $this->root . '/composer.log', false);

        self::assertSame(0, $result['exitCode'], $result['output']);
        $config = composerPackages(readJson($path . '/composer.lock'))[0];
        self::assertSame('componenta/config', $config['name']);
        self::assertSame('4.1.0', $config['version']);
        self::assertSame(['php' => '^8.4'], $config['require'] ?? null);
        self::assertSame($ref, $config['dist']['reference'] ?? null);
        self::assertSame('https://api.github.com/repos/componenta/config/zipball/' . $ref, $config['dist']['url'] ?? null);
        self::assertContains(['packagist.org' => false], jsonArray(readJson($manifest)['repositories'], 'repositories'));
    }

    public function testSourcePackagesKeepNamedPathRepositoriesAndTheCheckoutVersion(): void
    {
        $path = $this->root . '/composer.release.json';
        $checkout = ['type' => 'path', 'url' => '../', 'options' => ['versions' => ['componenta/app' => '6.0.1']]];
        writeJson($path, ['repositories' => ['checkout' => $checkout]]);
        SourcePackages::configure(
            $path,
            ['componenta/config' => ['version' => '4.1.0', 'ref' => str_repeat('a', 40)]],
            ['config'],
            static fn (string $url): string => '{"name":"componenta/config"}',
        );

        self::assertSame($checkout, jsonArray(readJson($path)['repositories'], 'repositories')['checkout']);
    }

    public function testSourcePackageMismatchDoesNotPartiallyRewriteTheProject(): void
    {
        $path = $this->composerProject('unexpected') . '/composer.json';
        $original = file_get_contents($path);
        $sources = [
            'componenta/config' => ['version' => '4.1.0', 'ref' => str_repeat('a', 40)],
            'componenta/http' => ['version' => '2.2.0', 'ref' => str_repeat('b', 40)],
        ];
        try {
            SourcePackages::configure(
                $path, $sources, ['config', 'http'],
                static fn (string $url): string => '{"name":"componenta/config"}',
            );
            self::fail('A wrong package must not replace the required HTTP dependency.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('componenta/http', $error->getMessage());
        }
        self::assertSame($original, file_get_contents($path));
    }

    public function testSourcePackageRejectsAnUnpinnedRevisionBeforeResolution(): void
    {
        $path = $this->composerProject('unpinned') . '/composer.json';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('componenta/config');
        SourcePackages::configure(
            $path, ['componenta/config' => ['version' => '4.1.0', 'ref' => 'main']], ['config'],
            static fn (string $url): string => '{"name":"componenta/config"}',
        );
    }

    public function testSplitRepositoriesMustCoverTransitiveDependenciesOfTheLocalApplication(): void
    {
        $base = $this->root . '/queue-app/integration/ecosystem';
        mkdir($base, 0700, true);
        $inventory = [
            'sources' => [
                'componenta/queue-app' => ['version' => '1.1.0'],
                'componenta/caster' => ['version' => '1.1.0'],
                'componenta/array' => ['version' => '1.1.0'],
            ],
            'integrationProjects' => [['project' => 'queue-app', 'directory' => 'integration/ecosystem']],
        ];
        $packages = [
            'componenta/queue-app' => ['require' => ['componenta/caster' => '^1.0']],
            'componenta/caster' => ['require' => ['componenta/array' => '^1.1']],
            'componenta/array' => [],
        ];
        $manifest = [
            'require' => ['componenta/queue-app' => '^1.0'],
            'repositories' => [
                ['type' => 'path', 'url' => '../..', 'only' => ['componenta/queue-app'],
                    'options' => ['versions' => ['componenta/queue-app' => '1.1.0']]],
                ['type' => 'path', 'url' => '../../../queue-dependencies/*', 'only' => ['componenta/caster'],
                    'options' => ['versions' => ['componenta/caster' => '1.1.0']]],
            ],
        ];
        writeJson($base . '/composer.json', $manifest);
        try {
            syncIntegrationVersions($this->root, $inventory, $packages);
            self::fail('A missing local dependency must fail before Composer can use a published release.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('componenta/array', $error->getMessage());
        }

        $manifest['repositories'][1]['only'][] = 'componenta/array';
        $manifest['repositories'][1]['options']['versions']['componenta/array'] = '1.1.0';
        writeJson($base . '/composer.json', $manifest);
        syncIntegrationVersions($this->root, $inventory, $packages);
    }

    public function testCheckingStaleIntegrationVersionsDoesNotRewriteTheManifest(): void
    {
        $base = $this->root . '/app/integration';
        mkdir($base, 0700, true);
        $config = $this->root . '/config';
        mkdir($config);
        writeJson($config . '/composer.json', ['name' => 'componenta/config']);
        writeJson($this->root . '/sources.json', [
            'sources' => ['componenta/config' => ['version' => '4.1.0']],
            'integrationProjects' => [['project' => 'app']],
        ]);
        $path = $base . '/composer.json';
        $manifest = [
            'name' => 'componenta/app-integration',
            'extra' => ['empty-config' => new stdClass()],
            'require' => ['componenta/config' => '^4.1'],
            'repositories' => [
                ['packagist.org' => false],
                ['type' => 'path', 'url' => '../../*', 'options' => [
                    'symlink' => true, 'versions' => ['componenta/config' => '4.0.0'],
                ]],
            ],
        ];
        writeJson($path, $manifest);

        $cli = [
            PHP_BINARY, dirname(__DIR__) . '/sync-versions.php',
            '--sources=' . $this->root, '--inventory=' . $this->root . '/sources.json',
        ];
        $log = $this->root . '/versions.log';
        $check = command($cli, $this->root, $log, false);
        self::assertNotSame(0, $check['exitCode']);
        self::assertStringContainsString('app/integration/composer.json', $check['output']);
        self::assertStringContainsString('componenta/config', $check['output']);
        self::assertJsonStringEqualsJsonFile($path, json_encode($manifest, JSON_THROW_ON_ERROR));

        $write = command([...$cli, '--write'], $this->root, $log, false);
        self::assertSame(0, $write['exitCode'], $write['output']);
        $manifest['repositories'][1]['options']['versions'] = ['componenta/config' => '4.1.0'];
        self::assertJsonStringEqualsJsonFile($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $written = json_decode(readContents($path), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $written);
        self::assertInstanceOf(stdClass::class, $written->extra);
        self::assertInstanceOf(stdClass::class, $written->extra->{'empty-config'});
        $check = command($cli, $this->root, $log, false);
        self::assertSame(0, $check['exitCode'], $check['output']);
    }

    public function testProcessKeepsMachineReadableOutputSeparateFromDiagnostics(): void
    {
        $result = command([
            PHP_BINARY,
            '-r',
            'fwrite(STDERR, "git warning\n"); fwrite(STDOUT, "Original.php\0");',
        ], $this->root, $this->root . '/machine-readable.log');

        self::assertSame("Original.php\0", $result['stdout']);
        self::assertStringContainsString("git warning\n", $result['output']);
    }

    public function testGitKeepsEmptyRuntimeConfigValuesInChildProcesses(): void
    {
        $index = (int) getenv('GIT_CONFIG_COUNT');
        $next = $index + 1;
        $result = command([
            'git', '-c', 'componenta.testvalue=command line',
            'config', '--null', '--get-all', 'componenta.testvalue',
        ], $this->root, $this->root . '/git-config.log', false, [
            'GIT_CONFIG_COUNT' => (string) ($next + 1),
            'GIT_CONFIG_KEY_' . $index => 'componenta.testvalue',
            'GIT_CONFIG_VALUE_' . $index => '',
            'GIT_CONFIG_KEY_' . $next => 'componenta.testvalue',
            'GIT_CONFIG_VALUE_' . $next => "quoted 'value'!",
        ]);

        self::assertSame(0, $result['exitCode'], $result['output']);
        self::assertSame("\0quoted 'value'!\0command line\0", $result['stdout']);
    }

    public function testSourceCopyUsesTheRequestedCheckoutDespiteInheritedGitWorkTree(): void
    {
        $source = $this->gitProject('selected', 'SelectedOnly.php');
        $unrelated = $this->gitProject('unrelated', 'UnrelatedOnly.php');
        $expectedSha = trim(command(['git', 'rev-parse', 'HEAD'], $source, $this->root . '/git.log')['stdout']);
        $this->setEnvironment('GIT_DIR', $unrelated . '/.git');
        $this->setEnvironment('GIT_WORK_TREE', $unrelated);
        $this->setEnvironment('GIT_INDEX_FILE', $unrelated . '/.git/index');

        $metadata = copySource($source, $this->root . '/snapshot', $this->root . '/copy.log');

        self::assertSame($expectedSha, $metadata['sha']);
        self::assertFileExists($this->root . '/snapshot/SelectedOnly.php');
        self::assertFileDoesNotExist($this->root . '/snapshot/UnrelatedOnly.php');
        self::assertSame(2, $metadata['files']);
    }

    public function testWorkspaceCannotBeCreatedInsideACheckoutReachedThroughASourceAlias(): void
    {
        $source = $this->gitProject('actual-checkout', 'Original.php');
        $aliases = $this->root . '/aliases';
        mkdir($aliases);
        $alias = $aliases . '/app-link';
        linkDirectory($source, $alias, $this->root . '/alias.log');
        $inventory = $this->root . '/inventory.json';
        writeJson($inventory, ['sources' => ['componenta/app' => ['directory' => 'app-link']]]);
        $original = file_get_contents($source . '/Original.php');
        $work = $source . '/unexpected-workspace';

        try {
            $result = command([
                PHP_BINARY, dirname(__DIR__) . '/run.php',
                '--sources=' . $aliases, '--inventory=' . $inventory, '--work=' . $work,
            ], $this->root, $this->root . '/workspace.log', false);

            self::assertNotSame(0, $result['exitCode']);
            self::assertStringContainsString('outside the input checkouts', $result['output']);
            self::assertDirectoryDoesNotExist($work, $result['output']);
            self::assertSame($original, file_get_contents($source . '/Original.php'));
        } finally {
            $this->removeDirectoryLink($alias);
        }
    }

    public function testSourceAliasPreservesInternalRelativeLinksAndSnapshotIdentity(): void
    {
        $repository = $this->gitProject('repository', 'Original.php');
        $source = $this->root . '/linked-worktree';
        command([
            'git', '-c', 'core.hooksPath=' . $this->root . '/empty-hooks',
            'worktree', 'add', '--quiet', '--detach', $source, 'HEAD',
        ], $repository, $this->root . '/worktree.log');
        self::assertFileExists($source . '/.git');
        $cwd = getcwd();
        self::assertIsString($cwd);
        chdir($source);
        try {
            $linked = @symlink('Original.php', $source . '/InternalLink.php');
        } finally {
            chdir($cwd);
        }
        if (!$linked && PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Creating the relative file symlink requires Windows symlink privileges.');
        }
        self::assertTrue($linked);
        $alias = $this->root . '/source-alias';
        linkDirectory($source, $alias, $this->root . '/alias.log');

        try {
            $direct = copySource($source, $this->root . '/direct-copy', $this->root . '/direct.log');
            $aliased = copySource($alias, $this->root . '/aliased-copy', $this->root . '/aliased.log');

            self::assertSame($direct['sha'], $aliased['sha']);
            self::assertSame($direct['snapshotSha256'], $aliased['snapshotSha256']);
            self::assertTrue(is_link($this->root . '/aliased-copy/InternalLink.php'));
            self::assertSame(file_get_contents($source . '/Original.php'), file_get_contents($this->root . '/aliased-copy/InternalLink.php'));
        } finally {
            $this->removeDirectoryLink($alias);
        }
    }

    public function testPackageBootstrapExposesSharedVendorFilesWhenInstalled(): void
    {
        $project = $this->root . '/package-suite';
        $vendor = $this->root . '/shared-vendor';
        mkdir($project);
        mkdir($vendor . '/composer', 0700, true);
        mkdir($vendor . '/pestphp/pest/bin', 0700, true);
        file_put_contents($vendor . '/autoload.php', '<?php return new stdClass();');
        file_put_contents($vendor . '/composer/autoload_files.php', '<?php return ["origin" => __DIR__];');
        file_put_contents($vendor . '/pestphp/pest/bin/pest', '<?php // entrypoint');

        $inputs = [['root' => $project, 'manifest' => []]];
        $link = $project . '/vendor/composer';
        $componenta = $project . '/vendor/componenta';
        try {
            installTestBootstrap($project, $vendor, $inputs);
            self::assertSame(realpath($vendor . '/composer'), realpath($link));
            self::assertFileExists($link . '/autoload_files.php');
            $metadata = require $link . '/autoload_files.php';
            self::assertIsArray($metadata);
            self::assertSame(realpath($vendor . '/composer'), $metadata['origin']);
            self::assertDirectoryDoesNotExist($componenta);

            mkdir($vendor . '/componenta/dependency/src', 0700, true);
            file_put_contents($vendor . '/componenta/dependency/src/Service.php', '<?php // installed dependency');
            installTestBootstrap($project, $vendor, $inputs);
            self::assertSame(realpath($vendor . '/componenta'), realpath($componenta));
            self::assertFileExists($componenta . '/dependency/src/Service.php');

            // A repeated bootstrap must retain exactly the same selected graph.
            installTestBootstrap($project, $vendor, $inputs);
            self::assertSame(realpath($vendor . '/composer'), realpath($link));
            self::assertSame(realpath($vendor . '/componenta'), realpath($componenta));
        } finally {
            foreach ([$link, $componenta] as $path) {
                if (is_dir($path)) {
                    $this->removeDirectoryLink($path);
                }
            }
        }
    }

    private function removeDirectoryLink(string $link): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            rmdir($link);
        } else {
            unlink($link);
        }
    }

    /** @param array<string, string> $require */
    private function composerProject(string $name, array $require = []): string
    {
        $path = $this->root . '/' . $name;
        mkdir($path);
        file_put_contents($path . '/composer.json', json_encode([
            'name' => 'componenta/integration-' . $name,
            'require' => $require === [] ? new stdClass() : $require,
            'repositories' => [['packagist.org' => false]],
            'config' => ['vendor-dir' => 'vendor', 'bin-dir' => 'vendor/bin'],
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    private function gitProject(string $name, string $fixture): string
    {
        $path = $this->composerProject($name);
        file_put_contents($path . '/' . $fixture, '<?php // ' . $name);
        $log = $this->root . '/git.log';
        command(['git', 'init', '--quiet'], $path, $log);
        command(['git', 'add', '.'], $path, $log);
        command([
            'git', '-c', 'user.name=Integration Test', '-c', 'user.email=integration@example.test',
            '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=' . $this->root . '/empty-hooks',
            'commit', '--quiet', '-m', 'Test fixture',
        ], $path, $log);

        return $path;
    }

    private function setEnvironment(string $name, string $value): void
    {
        $this->environment[$name] = getenv($name);
        putenv($name . '=' . $value);
    }
}
