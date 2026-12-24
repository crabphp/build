<?php

declare(strict_types=1);

namespace Crab\Build\Tests;

use Crab\Build\BuildException;
use Crab\Build\Files;
use Crab\Build\Runtimes;
use PHPUnit\Framework\TestCase;

final class RuntimesTest extends TestCase
{
    private string $directory;
    /**
     * What the pretended server has, by file name; a name that is missing cannot be downloaded.
     *
     * @var array<string, string>
     */
    private array $served = [];
    /**
     * @var list<string>
     */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/crab-build-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $archive = $this->directory . '/php.tar';
        $tar = new \PharData($archive);
        $tar->addFromString('micro.sfx', 'a PHP');
        $tar->compress(\Phar::GZ);
        $content = (string) file_get_contents($archive . '.gz');
        $this->served = [
            'php-8.4.29-1-micro-linux-x86_64.tar.gz' => $content,
            'version_84.json' => (string) json_encode([
                'php-version' => '8.4.29',
                'build-command' => 'bin/spc build --build-micro "ctype,mbstring,pdo_sqlite" --debug --dl-with-php="8.4.29"',
                'artifacts' => [
                    'linux-x86_64' => ['micro' => [
                        'file' => 'php-8.4.29-1-micro-linux-x86_64.tar.gz',
                        'sha256' => hash('sha256', $content),
                    ]],
                ],
            ]),
        ];
    }

    protected function tearDown(): void
    {
        Files::remove($this->directory);
    }

    public function testAPhpIsDownloadedOnceAndKept(): void
    {
        $runtime = $this->runtimes()->get('8.4', 'linux-x86_64');
        self::assertSame('a PHP', file_get_contents($runtime->file));
        self::assertSame('8.4.29', $runtime->version);
        self::assertSame(['ctype', 'mbstring', 'pdo_sqlite'], $runtime->extensions);
        self::assertSame(['intl'], $runtime->lacks(['json', 'intl', 'mbstring']));

        $this->asked = [];
        $this->runtimes()->get('8.4', 'linux-x86_64');
        self::assertSame(['version_84.json'], $this->asked);
    }

    public function testWhatIsKeptServesWithoutANetwork(): void
    {
        $this->runtimes()->get('8.4', 'linux-x86_64');
        $this->served = [];
        self::assertSame('8.4.29', $this->runtimes()->get('8.4', 'linux-x86_64')->version);
    }

    public function testAFileThatIsNotTheOneDescribedIsNeverUsed(): void
    {
        $this->served['php-8.4.29-1-micro-linux-x86_64.tar.gz'] = 'something else';
        try {
            $this->runtimes()->get('8.4', 'linux-x86_64');
            self::fail('It was used.');
        } catch (BuildException $error) {
            self::assertStringContainsString('SHA-256 differs', $error->getMessage());
        }
        self::assertSame([], glob($this->directory . '/cache/*micro*'));
    }

    public function testAKeptFileThatChangedIsDownloadedAgain(): void
    {
        $this->runtimes()->get('8.4', 'linux-x86_64');
        file_put_contents($this->directory . '/cache/php-8.4.29-1-micro-linux-x86_64.tar.gz', 'changed');
        $runtime = $this->runtimes()->get('8.4', 'linux-x86_64');
        self::assertSame('a PHP', file_get_contents($runtime->file));
    }

    public function testAnUnknownTargetNamesThoseThereAre(): void
    {
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('There is one for: linux-x86_64.');
        $this->runtimes()->get('8.4', 'macos-x86_64');
    }

    public function testAVersionThatIsNotPublishedIsRefused(): void
    {
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('There may be no prebuilt PHP 8.9');
        $this->runtimes()->get('8.9', 'linux-x86_64');
    }

    private function runtimes(): Runtimes
    {
        return new Runtimes($this->directory . '/cache', function (string $url): string {
            $this->asked[] = basename($url);
            return $this->served[basename($url)] ?? throw new BuildException("Could not download {$url}.");
        });
    }
}
