<?php

declare(strict_types=1);

namespace Crab\Build\Tests;

use Crab\Build\Files;
use Crab\Build\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Builds a real application with the real prebuilt PHP, and runs it. It
 * downloads that PHP the first time; without a network it is skipped.
 */
final class BuildTest extends TestCase
{
    private static string $directory;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/crab-build-test-' . bin2hex(random_bytes(6));
        mkdir(self::$directory . '/app/config', 0o700, true);
        foreach ([
            'app.php' => <<<'PHP'
                <?php
                use Crab\App;
                use Crab\Contracts\Console\Input;
                use Crab\Contracts\Console\Output;
                $app = App::configure(__DIR__)->create();
                $app->console->add('workers', static function (Input $input, Output $output): int {
                    // Every worker loads the same classes, in an order of its own.
                    $classes = array_keys(require __DIR__ . '/vendor/composer/autoload_classmap.php');
                    $classes = array_filter($classes, static fn(string $class): bool => str_starts_with($class, 'Crab\\Http'));
                    $workers = [];
                    for ($i = 0; $i < 6; $i++) {
                        $workers[] = $pid = pcntl_fork();
                        if ($pid === 0) {
                            shuffle($classes);
                            foreach ($classes as $class) {
                                class_exists($class) || interface_exists($class) || trait_exists($class) || exit(1);
                            }
                            exit(0);
                        }
                    }
                    $failed = 0;
                    foreach ($workers as $pid) {
                        pcntl_waitpid($pid, $status);
                        $failed += $status === 0 ? 0 : 1;
                    }
                    $output->line("{$failed} failed of " . count($classes));
                    return $failed;
                });
                $app->console->add('where', static function (Input $input, Output $output): int {
                    $output->line(json_encode([env('SAID'), storage_path(), ini_get('memory_limit'), PHP_SAPI]));
                    return 0;
                });
                return $app;
                PHP,
            'composer.json' => (string) json_encode([
                'name' => 'acme/shop',
                'require' => ['crabphp/framework' => '*'],
                'extra' => ['crab-build' => ['ini' => ['memory_limit' => '200M']]],
            ]),
            'composer.lock' => (string) json_encode([
                'content-hash' => 'none',
                'minimum-stability' => 'dev',
                'stability-flags' => [],
                'platform' => new \stdClass(),
                'platform-dev' => new \stdClass(),
                'packages' => self::packages(),
                'packages-dev' => [],
            ]),
            'config/log.php' => "<?php return ['path' => 'php://stderr'];",
        ] as $file => $content) {
            file_put_contents(self::$directory . '/app/' . $file, $content);
        }
    }

    public static function tearDownAfterClass(): void
    {
        Files::remove(self::$directory);
    }

    public function testTheExecutableRunsWithWhatIsBesideIt(): void
    {
        [$status, $output] = $this->build();
        if (str_contains($output, 'Could not download')) {
            self::markTestSkipped($output);
        }
        self::assertSame(0, $status, $output);
        self::assertSame([], glob(self::$directory . '/app/dist/shop.*'));

        // Somewhere else, with its own .env, and run from another folder.
        mkdir(self::$directory . '/server');
        $shop = self::$directory . '/server/shop';
        rename(self::$directory . '/app/dist/shop', $shop);
        file_put_contents(self::$directory . '/server/.env', "SAID=hello\n");
        [$status, $output] = Process::run([$shop, 'where'], '/', []);
        self::assertSame(0, $status, $output);
        self::assertSame(
            ['hello', realpath(self::$directory) . '/server/storage', '200M', 'micro'],
            json_decode($output, true),
        );

        // Forked workers read their classes out of the one file at once.
        [$status, $output] = Process::run([$shop, 'workers'], '/', []);
        self::assertSame(0, $status, $output);
        self::assertStringStartsWith('0 failed of ', $output);
        self::assertGreaterThan(30, (int) substr($output, strlen('0 failed of ')));
    }

    public function testAnApplicationThatDoesNotLoadIsNotDelivered(): void
    {
        $app = self::$directory . '/app/app.php';
        $code = (string) file_get_contents($app);
        file_put_contents($app, '<?php new Acme\OnlyInDevelopment();');
        try {
            [$status, $output] = $this->build('--output=dist/broken');
        } finally {
            file_put_contents($app, $code);
        }
        if (str_contains($output, 'Could not download')) {
            self::markTestSkipped($output);
        }
        self::assertSame(1, $status);
        self::assertStringContainsString('Acme\OnlyInDevelopment', $output);
        self::assertFileDoesNotExist(self::$directory . '/app/dist/broken');
    }

    #[DataProvider('wrongOptions')]
    public function testAnOptionThatIsWrongIsRefusedBeforeAnythingIsDone(string $option, string $message): void
    {
        [$status, $output] = $this->build($option);
        self::assertSame(1, $status);
        self::assertStringContainsString($message, $output);
    }

    public static function wrongOptions(): iterable
    {
        yield 'unknown' => ['--fast', 'There is no --fast.'];
        yield 'without a value' => ['--target', 'use --target=linux-x86_64.'];
        yield 'a missing runtime' => ['--runtime=none.sfx', 'There is no '];
        yield 'not a version' => ['--php=latest', '"latest" is not a PHP version'];
    }

    /**
     * @return array{int, string}
     */
    private function build(string ...$options): array
    {
        // PHP 8.6 has no prebuilt one yet.
        if (PHP_VERSION_ID >= 80_600 && preg_match('/--(?:php|runtime)=/', implode(' ', $options)) !== 1) {
            $options[] = '--php=8.5';
        }
        return Process::run(
            [PHP_BINARY, dirname(__DIR__) . '/bin/crab-build', ...$options],
            self::$directory . '/app',
            getenv(),
        );
    }

    /**
     * What is installed here for the framework, as a lock file of an application would name it.
     *
     * @return list<array<string, mixed>>
     */
    private static function packages(): array
    {
        $root = dirname(__DIR__) . '/vendor/composer';
        $installed = json_decode((string) file_get_contents($root . '/installed.json'), true);
        $packages = [];
        foreach ($installed['packages'] as $package) {
            if (in_array($package['name'], $installed['dev-package-names'], true)) {
                continue;
            }
            $path = realpath($root . '/' . $package['install-path']);
            $package['dist'] = ['type' => 'path', 'url' => $path, 'reference' => 'installed'];
            unset($package['source'], $package['install-path']);
            $packages[] = $package;
        }
        return $packages;
    }
}
