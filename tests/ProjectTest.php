<?php

declare(strict_types=1);

namespace Crab\Build\Tests;

use Crab\Build\BuildException;
use Crab\Build\Files;
use Crab\Build\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/crab-build-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/out', 0o700, true);
        $this->write('app.php', '<?php');
        $this->composer(['name' => 'acme/shop']);
        $this->lock([], []);
    }

    protected function tearDown(): void
    {
        Files::remove($this->directory);
    }

    public function testOnlyTheApplicationIsCopied(): void
    {
        foreach ([
            'config/app.php',
            'app/storage/Kept.php',
            'app/tests/Kept.php',
            '.env',
            '.env.example',
            '.git/config',
            'storage/database.sqlite',
            'tests/ATest.php',
            'vendor/old/file.php',
            'dist/shop',
            'docs/guide.md',
        ] as $file) {
            $this->write($file, '<?php');
        }
        $this->composer(['name' => 'acme/shop', 'extra' => ['crab-build' => ['exclude' => ['docs/']]]]);
        $project = new Project($this->directory . '/app');
        $project->stage($this->directory . '/out', null);

        $files = array_filter(
            array_keys(iterator_to_array(Files::in($this->directory . '/out'))),
            static fn(string $file): bool => !str_starts_with($file, 'vendor/'),
        );
        sort($files);
        self::assertSame(
            [
                'app.php',
                'app/storage/Kept.php',
                'app/tests/Kept.php',
                'composer.json',
                'composer.lock',
                'config/app.php',
            ],
            $files,
        );
        self::assertFileDoesNotExist($this->directory . '/out/vendor/old/file.php');
        self::assertFileExists($this->directory . '/out/vendor/autoload.php');
        self::assertFileExists($this->directory . '/app/vendor/old/file.php');
    }

    public function testComposersTokensAreNotPacked(): void
    {
        $this->write('auth.json', '{"http-basic": {"repo.example.test": {"username": "u", "password": "token"}}}');

        new Project($this->directory . '/app')->stage($this->directory . '/out', null);

        self::assertFileDoesNotExist($this->directory . '/out/auth.json');
        self::assertFileExists($this->directory . '/app/auth.json');
    }

    public function testAPackageBesideTheApplicationIsCopiedWithoutItsOwnVendor(): void
    {
        $this->write('../lib/composer.json', '{"name": "acme/lib", "autoload": {"psr-4": {"Lib\\\\": "src/"}}}');
        $this->write('../lib/src/Thing.php', '<?php namespace Lib; class Thing {}');
        $this->write('../lib/vendor/huge/file.php', '<?php');
        foreach (['LICENSE.md', 'README.md', 'composer.lock', '.cache/run', 'docs/guide.md'] as $file) {
            $this->write('../lib/' . $file, '');
        }
        $this->composer(['name' => 'acme/shop', 'require' => ['acme/lib' => '1.0.0']]);
        $this->lock([[
            'name' => 'acme/lib',
            'version' => '1.0.0',
            'dist' => ['type' => 'path', 'url' => '../lib', 'reference' => 'abc'],
            'autoload' => ['psr-4' => ['Lib\\' => 'src/']],
            'type' => 'library',
            'transport-options' => ['symlink' => true, 'relative' => true],
        ]], []);
        new Project($this->directory . '/app')->stage($this->directory . '/out', null);

        $installed = $this->directory . '/out/vendor/acme/lib';
        self::assertFalse(is_link($installed));
        self::assertFileExists($installed . '/src/Thing.php');
        self::assertSame(
            ['LICENSE.md', 'composer.json', 'src'],
            array_values(array_diff(scandir($installed) ?: [], ['.', '..'])),
        );
        self::assertFileExists($this->directory . '/lib/vendor/huge/file.php');
    }

    public function testAnEnvironmentFileDeeperInStopsTheBuild(): void
    {
        $this->write('config/.env.production', 'KEY=secret');
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('config/.env.production would put secrets in the executable');
        new Project($this->directory . '/app')->stage($this->directory . '/out', null);
    }

    public function testExtensionsAreThoseAskedForAndNotPolyfilled(): void
    {
        $this->composer(['name' => 'acme/shop', 'require' => ['php' => '^8.4', 'ext-intl' => '*']]);
        $this->lock([
            ['name' => 'a/a', 'require' => ['ext-MBstring' => '*', 'ext-ctype' => '*']],
            ['name' => 'a/polyfill', 'provide' => ['ext-ctype' => '*']],
        ], [['name' => 'a/dev', 'require' => ['ext-xdebug' => '*']]]);
        self::assertSame(['intl', 'mbstring'], new Project($this->directory . '/app')->extensions());
    }

    public function testItWarnsOfWhatWorksOnlyInAFolder(): void
    {
        $this->write('public/app.css', '');
        $this->write('config/a.php', "<?php\nreturn dirname(__DIR__) . '/storage/a.sqlite';");
        $this->write('config/b.php', "<?php\nreturn storage_path('b.sqlite');");
        $warnings = new Project($this->directory . '/app')->warnings($this->directory . '/app');
        self::assertCount(2, $warnings);
        self::assertStringContainsString('public/ is not served', $warnings[0]);
        self::assertStringStartsWith('config/a.php:2 names storage/', $warnings[1]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('wrongSettings')]
    public function testSettingsAreChecked(array $settings, string $message): void
    {
        $this->composer(['name' => 'acme/shop', 'extra' => ['crab-build' => $settings]]);
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage($message);
        new Project($this->directory . '/app');
    }

    public static function wrongSettings(): iterable
    {
        yield 'an unknown one' => [['excludes' => []], 'not excludes.'];
        yield 'an empty path' => [['exclude' => ['/']], 'a list of paths'];
        yield 'a setting with a new line' => [['ini' => ['a' => "1\nb=2"]], 'PHP settings by name'];
    }

    public function testAFolderWithoutALockIsRefused(): void
    {
        unlink($this->directory . '/app/composer.lock');
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('There is no composer.lock');
        new Project($this->directory . '/app');
    }

    /**
     * @param array<string, mixed> $composer
     */
    private function composer(array $composer): void
    {
        $this->write('composer.json', (string) json_encode($composer));
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @param list<array<string, mixed>> $development
     */
    private function lock(array $packages, array $development): void
    {
        $this->write(
            'composer.lock',
            (string) json_encode([
                'content-hash' => 'none',
                'minimum-stability' => 'dev',
                'stability-flags' => [],
                'platform' => new \stdClass(),
                'platform-dev' => new \stdClass(),
                'packages' => $packages,
                'packages-dev' => $development,
            ]),
        );
    }

    private function write(string $file, string $content): void
    {
        $path = $this->directory . '/app/' . $file;
        @mkdir($this->directory . '/app');
        @mkdir(dirname($path), 0o700, true);
        file_put_contents($path, $content);
    }
}
