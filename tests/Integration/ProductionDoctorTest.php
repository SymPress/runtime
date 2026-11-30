<?php

declare(strict_types=1);

namespace SymPress\Runtime\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SymPress\Runtime\Env\EnvCacheFormat;
use SymPress\Runtime\Generation\SectionMerger;
use SymPress\Runtime\Tests\Support\TemporaryProject;
use Symfony\Component\Process\Process;

final class ProductionDoctorTest extends TemporaryProject
{
    private function fixture(string $environment = 'production'): void
    {
        $this->write('vendor/autoload.php', '<?php return require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
        $this->configuration();
        $this->write('public/wp/wp-load.php', '<?php // never executed');
        $this->write('public/.keep', '');
        $this->write('public/content/.keep', '');
        $this->write('.env', "WP_ENVIRONMENT_TYPE={$environment}\nWP_HOME=https://example.test\nDB_NAME=fixture\nDB_USER=fixture\nDB_HOST=localhost\nDB_PASSWORD=private-credential\nAPP_SECRET=" . str_repeat('test-secret-', 4) . "\nWPDB_ENV_VALID=true\nWPDB_EXISTS=true\nWP_INSTALLED=true\n");
        chmod($this->root . '/.env', 0600);
        $template = file_get_contents(dirname(__DIR__, 2) . '/templates/wp-config.php');
        self::assertIsString($template);
        $sections = (new SectionMerger())->sections($template);
        $config = "<?php\n";
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $name) {
            $config .= "defined('" . $name . "') || define('" . $name . "', '" . str_repeat($name, 10) . "');\n";
        }
        foreach (['DEFAULT_ENV', 'COMPOSER_MANAGED'] as $name) {
            $config .= $name . ' : {' . strtr($sections[$name], ['{{{COMPOSER_MANAGED}}}' => "'auto'", '{{{PROFILE}}}' => "'native'"]) . '} #@@/' . $name . "\n";
        }
        $this->write('public/wp-config.php', $config);
        chmod($this->root . '/public/wp-config.php', 0600);
        $this->dump();
    }

    /** @param array<string, mixed> $options */
    private function configuration(array $options = []): void
    {
        $this->write('composer.json', json_encode(['extra' => ['wordpress-install-dir' => 'public/wp', 'wordpress-content-dir' => 'public/content', 'sympress-runtime' => $options]], JSON_THROW_ON_ERROR));
    }

    private function dump(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        (new Process([PHP_BINARY, '-r', 'require ' . var_export($autoload, true) . '; $r = new SymPress\\Runtime\\Env\\EnvReader(); $r->loadChain(); $r->setupConstants(); $r->dumpCached(".env.dump.php", immutable: true);'], $this->root))->mustRun();
    }

    public function testShortApplicationSecretFailsProductionDoctorWithoutDisclosure(): void
    {
        $this->fixture();
        $this->write('.env.production', "APP_SECRET=short-private-secret\n");
        chmod($this->root . '/.env.production', 0600);
        $this->dump();
        [$exit, $checks, $output] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.app-secret']);
        self::assertStringNotContainsString('short-private-secret', $output);
    }

    /** @return array{int|null, array<string, string>, string} */
    private function diagnose(string ...$arguments): array
    {
        // Production deployments keep the environment directory read-only for PHP:
        // drop only the write bits so identity-specific mode fixtures stay intact.
        $mode = fileperms($this->root) & 0777;
        chmod($this->root, $mode & ~0222);
        try {
            return $this->diagnoseWritableEnvironmentDirectory(...$arguments);
        } finally {
            chmod($this->root, $mode);
        }
    }

    /** @return array{int|null, array<string, string>, string} */
    private function diagnoseWritableEnvironmentDirectory(string ...$arguments): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/runtime', '-n', 'doctor', '--production', '--json', '--webroot=public', ...$arguments], $this->root, ['COMPOSER' => false, 'COMPOSER_VENDOR_DIR' => false]);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['checks']);
        /** @var list<array{id: string, status: string}> $checks */
        $checks = $report['checks'];

        return [$process->getExitCode(), array_column($checks, 'status', 'id'), $process->getOutput() . $process->getErrorOutput()];
    }

    /** @return iterable<string, array{string, string, int, int, string, string}> */
    public static function readOnlyWordPressArtifacts(): iterable
    {
        yield 'staging build' => ['staging', 'valid', 0400, 0500, 'pass', 'pass'];
        yield 'missing dump' => ['staging', 'missing', 0400, 0500, 'fail', 'fail'];
        yield 'unused dump' => ['staging', 'empty', 0400, 0500, 'fail', 'fail'];
        yield 'unreadable configuration' => ['staging', 'valid', 0000, 0500, 'fail', 'pass'];
        yield 'untraversable content' => ['staging', 'valid', 0400, 0400, 'pass', 'fail'];
        yield 'development build' => ['development', 'valid', 0400, 0500, 'fail', 'fail'];
    }

    #[DataProvider('readOnlyWordPressArtifacts')]
    public function testReadOnlyWordPressPermissions(string $environment, string $dump, int $configMode, int $contentMode, string $configStatus, string $contentStatus): void
    {
        $this->fixture($environment);
        if ($dump === 'missing') {
            unlink($this->root . '/.env.dump.php');
        } elseif ($dump === 'empty') {
            $file = $this->root . '/.env.dump.php';
            $data = EnvCacheFormat::read($file);
            $data['values'] = [];
            $this->write('.env.dump.php', EnvCacheFormat::encode($data));
        }
        $config = $this->root . '/public/wp-config.php';
        $content = $this->root . '/public/content';
        chmod($config, $configMode);
        chmod($content, $contentMode);
        try {
            [, $checks] = $this->diagnose();
            self::assertSame($configStatus, $checks['permissions.configuration']);
            self::assertSame($contentStatus, $checks['permissions.content']);
        } finally {
            chmod($content, 0700);
            chmod($config, 0600);
        }
    }

    public function testWritableEnvironmentDirectoryWithDumpFailsProductionCheck(): void
    {
        $this->fixture();
        [$exit, $checks] = $this->diagnoseWritableEnvironmentDirectory();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.env-dir-readonly']);

        [$exit, $checks] = $this->diagnose();
        self::assertSame(0, $exit);
        self::assertSame('pass', $checks['production.env-dir-readonly']);

        [, $checks] = $this->diagnose('--php-user=no-such-sympress-user');
        self::assertSame('unknown', $checks['production.env-dir-readonly']);
    }

    public function testGeneratedDefaultsPassWithoutExecutingConfigOrLeakingSecrets(): void
    {
        $this->fixture();
        $this->write('.env.example', 'DB_NAME=example');
        chmod($this->root . '/.env.example', 0644);
        [$exit, $checks, $output] = $this->diagnose();
        self::assertSame(0, $exit, $output);
        foreach (['production.home', 'production.debug', 'production.debug-display', 'production.file-mods', 'production.auto-updates', 'production.salts', 'production.wordpress-hardening-switch', 'production.unfiltered-html', 'production.unfiltered-uploads', 'production.external-http'] as $name) {
            self::assertSame('pass', $checks[$name]);
        }
        self::assertFileDoesNotExist($this->root . '/executed');
        self::assertStringNotContainsString('private-credential', $output);
    }

    public function testBadHttpsDebugAndExplicitHardeningOverridesFail(): void
    {
        $this->fixture();
        file_put_contents($this->root . '/.env', "WP_HOME=http://example.test\nWP_DEBUG=true\nWP_DEBUG_DISPLAY=true\nDISALLOW_FILE_MODS=false\nSYMPRESS_ENABLE_WORDPRESS_HARDENING=false\nDISALLOW_UNFILTERED_HTML=false\nALLOW_UNFILTERED_UPLOADS=true\nWP_HTTP_BLOCK_EXTERNAL=false\n", FILE_APPEND);
        $this->dump();
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        foreach (['production.home', 'production.debug', 'production.debug-display', 'production.file-mods', 'production.wordpress-hardening-switch', 'production.unfiltered-html', 'production.unfiltered-uploads'] as $name) {
            self::assertSame('fail', $checks[$name]);
        }
        self::assertSame('pass', $checks['production.external-http']);
        self::assertSame('not-applicable', $checks['production.external-http-hosts']);
    }

    public function testExplicitlyDisabledEnvironmentCacheFailsProductionCheck(): void
    {
        $this->fixture();
        $this->configuration(['cache-env' => false]);
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.env-cache']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function outboundHostLists(): iterable
    {
        yield 'empty' => ['', 'fail'];
        yield 'global wildcard' => ['*', 'fail'];
        yield 'repeated global wildcard' => ['**', 'fail'];
        yield 'all domain wildcard' => ['*.*', 'fail'];
        yield 'global wildcard beside approved host' => ['api.wordpress.org,*', 'fail'];
        yield 'empty list entry' => ['api.wordpress.org, ', 'fail'];
        yield 'approved integration' => ['api.wordpress.org,downloads.wordpress.org,api.payments.example', 'pass'];
    }

    #[DataProvider('outboundHostLists')]
    public function testProductionDoctorValidatesOptInHttpHosts(string $hosts, string $expected): void
    {
        $this->fixture();
        file_put_contents($this->root . '/.env', "WP_HTTP_BLOCK_EXTERNAL=true\nWP_ACCESSIBLE_HOSTS=" . $hosts . "\n", FILE_APPEND);
        $this->dump();
        [$exit, $checks] = $this->diagnose();
        self::assertSame($expected === 'pass' ? 0 : 1, $exit);
        self::assertSame($expected, $checks['production.external-http-hosts']);
    }

    public function testHardeningSwitchDoesNotClaimHookActivation(): void
    {
        $this->fixture();
        [$exit, $checks] = $this->diagnose();
        self::assertSame(0, $exit);
        self::assertArrayNotHasKey('production.wordpress-hardening', $checks);
        self::assertSame('pass', $checks['production.wordpress-hardening-switch']);
        self::assertSame('unverified', $checks['production.wordpress-hardening-activation']);
    }

    public function testConfiguredForwardedSslRequiresValidTrustedProxyConfiguration(): void
    {
        $this->fixture();
        file_put_contents($this->root . '/.env', "WP_FORCE_SSL_FORWARDED_PROTO=true\n", FILE_APPEND);
        $this->dump();
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.proxy-trust']);
        file_put_contents($this->root . '/.env', "SYMPRESS_RUNTIME_TRUSTED_PROXIES=invalid/999\n", FILE_APPEND);
        $this->dump();
        self::assertSame('fail', $this->diagnose()[1]['production.proxy-trust']);
        file_put_contents($this->root . '/.env', "SYMPRESS_RUNTIME_TRUSTED_PROXIES=192.0.2.0/24,2001:db8::/32\n", FILE_APPEND);
        $this->dump();
        self::assertSame('pass', $this->diagnose()[1]['production.proxy-trust']);
    }

    public function testObservedForwardedProtoHeaderRequiresTrustEvenWhenFixIsDisabled(): void
    {
        $this->fixture();
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/runtime', '-n', 'doctor', '--production', '--json', '--webroot=public'], $this->root, ['COMPOSER' => false, 'COMPOSER_VENDOR_DIR' => false, 'HTTP_X_FORWARDED_PROTO' => 'https']);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $process->getExitCode());
        self::assertSame('fail', array_column($report['checks'], 'status', 'id')['production.proxy-trust']);
    }

    public function testDoctorNeverExecutesPersistedDynamicCommands(): void
    {
        $this->fixture();
        $file = $this->root . '/.env.dump.php';
        $data = EnvCacheFormat::read($file);
        $data['interpolation'] = ['dependencies' => [], 'templates' => [], 'transient' => ['RTV_COMMAND' => true], 'expressions' => [$this->root . '/.env' => 'RTV_COMMAND=$(touch ' . $this->root . "/shell-executed)\n"]];
        file_put_contents($file, EnvCacheFormat::encode($data));
        $this->diagnose();
        self::assertFileDoesNotExist($this->root . '/shell-executed');
    }

    public function testMissingDumpPublicSecretsAndInsecurePermissionsFail(): void
    {
        $this->fixture();
        unlink($this->root . '/.env.dump.php');
        chmod($this->root . '/.env', 0644);
        [$exit, $checks] = $this->diagnose('--webroot=.');
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.dump']);
        self::assertSame('fail', $checks['production.env-mode.0']);
        self::assertSame('fail', $checks['production.env-location.0']);
    }

    public function testCommentedOrDefaultSaltsDoNotCountAsPrivateKeys(): void
    {
        $this->fixture();
        $this->write('public/wp-config.php', "<?php\n/* define('AUTH_KEY', '" . str_repeat('a', 64) . "'); */\ndefine('AUTH_KEY', 'put your unique phrase here');\n");
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.salts']);
    }

    public function testCommandSubstitutionCannotExecuteWithOrWithoutDump(): void
    {
        $this->fixture();
        file_put_contents($this->root . '/.env', 'EVIL=$(touch ' . $this->root . "/shell-executed)\n", FILE_APPEND);
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.commands']);
        unlink($this->root . '/.env.dump.php');
        [$exit] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertFileDoesNotExist($this->root . '/shell-executed');
    }

    /** @return iterable<string, array{string}> */
    public static function customEnvironmentNames(): iterable
    {
        yield 'PHP suffix' => ['secrets.php'];
        yield 'example suffix' => ['secrets.example'];
        yield 'default example basename' => ['.env.example'];
    }

    #[DataProvider('customEnvironmentNames')]
    public function testCommandScanIncludesEveryExplicitDotenvFilename(string $name): void
    {
        $this->fixture();
        unlink($this->root . '/.env.dump.php');
        $this->configuration(['env-file' => $name]);
        $this->write($name, 'ATTACK=$(touch ' . $this->root . "/shell-executed)\n");
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['environment.commands']);
        self::assertFileDoesNotExist($this->root . '/shell-executed');
    }

    public function testCommandScanTreatsEnvironmentDirectoryAsLiteralPath(): void
    {
        $this->fixture();
        $this->configuration(['env-dir' => 'config/[secrets]']);
        $this->write('config/[secrets]/.env', 'ATTACK=$(touch ' . $this->root . "/shell-executed)\n");
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['environment.commands']);
        self::assertFileDoesNotExist($this->root . '/shell-executed');
    }

    public function testUnlistableTraversableEnvironmentDirectoryFailsBeforeParsing(): void
    {
        $this->fixture();
        $this->configuration(['env-dir' => 'secrets']);
        $this->write('secrets/.env', 'ATTACK=$(touch ' . $this->root . "/shell-executed)\n");
        $directory = $this->root . '/secrets';
        chmod($directory, 0111);
        try {
            self::assertTrue(is_readable($directory . '/.env'));
            // The CLI must fail closed when directory enumeration cannot establish scan coverage.
            [$exit, $checks] = $this->diagnose();
            self::assertSame(1, $exit);
            self::assertSame('fail', $checks['runtime-inspection']);
            self::assertFileDoesNotExist($this->root . '/shell-executed');
        } finally {
            chmod($directory, 0755);
        }
    }

    public function testEarlyLiteralDefinesOverrideEnvironmentAndUnchangedDefaultSections(): void
    {
        $this->fixture();
        file_put_contents($this->root . '/.env', "WP_DEBUG=false\nDISALLOW_FILE_MODS=true\n", FILE_APPEND);
        $this->dump();
        $file = $this->root . '/public/wp-config.php';
        $source = file_get_contents($file);
        self::assertIsString($source);
        file_put_contents($file, str_replace('<?php', "<?php define('WP_DEBUG', true); define('DISALLOW_FILE_MODS', false);", $source));
        [$exit, $checks] = $this->diagnose();
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.debug']);
        self::assertSame('fail', $checks['production.file-mods']);
    }

    /** @return iterable<string, array{string}> */
    public static function opaqueBootstrapCases(): iterable
    {
        foreach (['prefix', 'section', 'keys-section', 'between-sections', 'hook', 'environment-bootstrap', 'autoload'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('opaqueBootstrapCases')]
    public function testOpaqueBootstrapRequiresRuntimeEvidenceAndIsNotExecuted(string $case): void
    {
        $this->fixture();
        $file = $this->root . '/public/wp-config.php';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $sideEffect = "file_put_contents(__DIR__ . '/executed', 'never');";
        if ($case === 'prefix') {
            file_put_contents($file, str_replace('<?php', '<?php ' . $sideEffect, $source));
        }
        if ($case === 'section') {
            file_put_contents($file, str_replace('DEFAULT_ENV : {', 'EARLY_HOOKS : { ' . $sideEffect . " } #@@/EARLY_HOOKS\nDEFAULT_ENV : {", $source));
        }
        if ($case === 'keys-section') {
            file_put_contents($file, str_replace('DEFAULT_ENV : {', "KEYS : { define('WP_DEBUG', true); } #@@/KEYS\nDEFAULT_ENV : {", $source));
        }
        if ($case === 'between-sections') {
            file_put_contents($file, str_replace('COMPOSER_MANAGED : {', "define('DISALLOW_FILE_MODS', false);\nCOMPOSER_MANAGED : {", $source));
        }
        if ($case === 'hook') {
            $this->write('early.php', '<?php ' . $sideEffect);
            $this->configuration(['early-hook-file' => 'early.php']);
        }
        if ($case === 'environment-bootstrap') {
            $this->write('production.php', '<?php ' . $sideEffect);
        }
        if ($case === 'autoload') {
            $this->configuration(['wp-config-autoload' => true]);
        }
        [$exit, $checks, $output] = $this->diagnose();
        self::assertSame(2, $exit, $output);
        foreach (['production.bootstrap', 'production.debug', 'production.file-mods', 'production.auto-updates'] as $name) {
            self::assertSame('unknown', $checks[$name]);
        }
        self::assertFileDoesNotExist($this->root . '/executed');
        self::assertFileDoesNotExist($this->root . '/public/executed');
    }

    public function testCompleteGeneratedConfigurationRemainsStaticallyVerifiable(): void
    {
        $this->fixture();
        $this->configuration(['require-wp' => false]);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/runtime', '-n', 'wpconfig', '--force'], $this->root, ['COMPOSER' => false, 'COMPOSER_VENDOR_DIR' => dirname(__DIR__, 2) . '/vendor']);
        $process->mustRun();
        [$exit, $checks, $output] = $this->diagnose();
        self::assertSame(0, $exit, $output);
        self::assertSame('pass', $checks['production.bootstrap']);
    }

    public function testActiveFilesRespectProfileProcessPrecedenceAndTestLocalRules(): void
    {
        $this->write('.env', "WP_ENVIRONMENT_TYPE=staging\nWP_ENV=production\n");
        foreach (['local', 'staging', 'staging.local', 'production', 'test', 'test.local', 'inactive'] as $suffix) {
            $this->write('.env.' . $suffix, "RTV_VALUE=fixture\n");
        }
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = 'require ' . var_export($autoload, true) . '; $paths = new SymPress\\Runtime\\Filesystem\\Paths(getcwd()); $config = new SymPress\\Runtime\\Config\\Config([], new SymPress\\Runtime\\Config\\Validator($paths), $argv[1]); echo json_encode(array_map("basename", (new SymPress\\Runtime\\Console\\EnvironmentFiles($config, $paths))->activeFiles()));';
        foreach ([['native', false, ['.env', '.env.local', '.env.staging', '.env.staging.local']], ['release-3.0.1', false, ['.env', '.env.production']], ['native', 'test', ['.env', '.env.test', '.env.test.local']]] as [$profile, $environment, $expected]) {
            $process = new Process([PHP_BINARY, '-r', $script, $profile], $this->root, ['WP_ENVIRONMENT_TYPE' => $environment, 'WP_ENV' => false, 'WORDPRESS_ENV' => false]);
            $process->mustRun();
            self::assertSame($expected, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function testPhpIdentityChecksParentTraversal(): void
    {
        $this->fixture();
        $user = posix_getpwuid(posix_geteuid());
        self::assertIsArray($user);
        [$exit, $checks, $output] = $this->diagnose('--php-user=' . $user['name']);
        self::assertSame(0, $exit, $output);
        self::assertSame('pass', $checks['production.readable.0']);
        chmod($this->root, 0700);
        chmod($this->root . '/.env', 0644);
        [$exit, $checks] = $this->diagnose('--php-user=nobody');
        self::assertSame(1, $exit);
        self::assertSame('fail', $checks['production.readable.0']);
    }

    public function testSymlinkArtifactAndUnknownPhpIdentityDoNotPass(): void
    {
        $this->fixture();
        rename($this->root . '/.env.dump.php', $this->root . '/secret-dump');
        symlink($this->root . '/secret-dump', $this->root . '/.env.dump.php');
        [$exit, $checks] = $this->diagnose('--php-user=no-such-sympress-user');
        self::assertSame(1, $exit);
        self::assertContains('fail', array_filter($checks, static fn (string $id): bool => str_starts_with($id, 'production.env-symlink.'), ARRAY_FILTER_USE_KEY));
        self::assertSame('unknown', $checks['production.readable.0']);
    }
}
