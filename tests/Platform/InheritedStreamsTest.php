<?php

declare(strict_types=1);

namespace SymPress\Runtime\Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;
use SymPress\Runtime\Tests\Support\TemporaryProject;

final class InheritedStreamsTest extends TemporaryProject
{
    /** @return iterable<string, array{string, bool}> */
    public static function launchers(): iterable
    {
        foreach (['composer', 'layout', 'wp-cli'] as $entry) {
            yield "{$entry} separate" => [$entry, false];
            yield "{$entry} combined" => [$entry, true];
        }
    }

    #[DataProvider('launchers')]
    public function testBootstrapInheritsFilePositionsAfterAnEarlierChild(string $entry, bool $combined): void
    {
        $this->write('input', 'once');
        $this->write('composer.json', '{}');
        $probe = '<?php fwrite(STDOUT, "second(" . stream_get_contents(STDIN) . ")"); fwrite(STDERR, "err2"); exit(0);';
        $this->write('vendor/autoload.php', $probe);
        if ($entry === 'layout') {
            $this->write('var/runtime/package-layout.pending.json', '{}');
            $this->write('vendor/composer/ClassLoader.php', $probe);
        }
        $this->write('host.php', <<<'PHPHOST'
<?php
[$script, $entry, $package] = $argv;
putenv('COMPOSER');
putenv('COMPOSER_VENDOR_DIR');
$first = proc_open([PHP_BINARY, '-r', 'fwrite(STDOUT, "first(" . stream_get_contents(STDIN) . ")"); fwrite(STDERR, "err1");'], [], $pipes);
if (!is_resource($first) || proc_close($first) !== 0) {
    exit(1);
}
if ($entry === 'composer') {
    require $package . '/src/Application/RunContext.php';
    require $package . '/src/Composer/ContextFile.php';
    require $package . '/src/Composer/RunnerProcess.php';
    $context = new SymPress\Runtime\Application\RunContext(getcwd(), getcwd() . '/vendor', getcwd() . '/vendor/bin');
    exit((new SymPress\Runtime\Composer\RunnerProcess())->run($context, ['doctor']));
}
if ($entry === 'layout') {
    require $package . '/src/Composer/LayoutBootstrap.php';
    SymPress\Runtime\Composer\LayoutBootstrap::prepare(getcwd(), getcwd() . '/vendor', getcwd() . '/composer.json', ['runtime']);
    exit(0);
}
final class WP_CLI {
    public static function get_config(string $name): ?bool { return null; }
    public static function halt(int $code): never { exit($code); }
}
require $package . '/src/Bridge/WpCli/Command.php';
(new SymPress\Runtime\Bridge\WpCli\Command($package . '/bin/runtime', getcwd()))(['doctor'], []);
PHPHOST);
        $spec = [
            ['file', $this->root . '/input', 'rb'],
            ['file', $this->root . '/stdout', 'wb'],
            $combined ? ['redirect', 1] : ['file', $this->root . '/stderr', 'wb'],
        ];
        $process = proc_open([PHP_BINARY, $this->root . '/host.php', $entry, dirname(__DIR__, 2)], $spec, $pipes, $this->root);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
        self::assertSame($combined ? 'first(once)err1second()err2' : 'first(once)second()', file_get_contents($this->root . '/stdout'));
        if ($combined) {
            return;
        }
        self::assertSame('err1err2', file_get_contents($this->root . '/stderr'));
    }
}
