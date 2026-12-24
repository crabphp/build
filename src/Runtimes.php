<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * The prebuilt PHP that static-php-cli 3 publishes: its "common" builds,
 * whose extensions cover what Crab and its packages use. Each is checked
 * against the SHA-256 in the published index whenever it is used, and kept
 * in a cache folder, from which a build works without a network.
 */
final readonly class Runtimes
{
    public const SOURCE = 'https://dl.static-php.dev/v3/php-bin/common';

    /**
     * @param \Closure(string): string $fetch Gives the content of a URL, or throws.
     */
    public function __construct(
        private string $cache,
        private \Closure $fetch,
        private string $source = self::SOURCE,
    ) {}

    /**
     * The platform this machine builds for unless told another, such as "linux-x86_64".
     */
    public static function host(): string
    {
        $system = ['Darwin' => 'macos'][PHP_OS_FAMILY] ?? strtolower(PHP_OS_FAMILY);
        $machine = strtolower(php_uname('m'));
        return $system . '-' . (['arm64' => 'aarch64', 'amd64' => 'x86_64'][$machine] ?? $machine);
    }

    /**
     * Reads a URL over HTTPS.
     */
    public static function download(string $url): string
    {
        $context = stream_context_create(['http' => ['timeout' => 60, 'user_agent' => 'crab-build']]);
        $content = @file_get_contents($url, false, $context);
        if ($content === false) {
            throw new BuildException(
                "Could not download {$url}: " . (error_get_last()['message'] ?? 'no reason was given') . '.',
            );
        }
        return $content;
    }

    /**
     * @param string $minor "8.4"
     * @param string $target "linux-x86_64"
     */
    public function get(string $minor, string $target): Runtime
    {
        $index = $this->index($minor);
        $build = $index['artifacts'][$target]['micro'] ?? null;
        if (!is_array($build)) {
            throw new BuildException(
                "There is no prebuilt PHP {$minor} for {$target}. There is one for: "
                . implode(', ', array_keys($index['artifacts']))
                . '. For another platform, build micro.sfx with static-php-cli and give it with --runtime=path/to/micro.sfx.',
            );
        }
        $name = basename((string) $build['file']);
        $archive = "{$this->cache}/{$name}";
        if (!is_file($archive) || hash_file('sha256', $archive) !== $build['sha256']) {
            $content = ($this->fetch)("{$this->source}/{$name}");
            if (hash('sha256', $content) !== $build['sha256']) {
                throw new BuildException(
                    "{$this->source}/{$name} is not the file its index describes: the SHA-256 differs. It was not used. Try again later.",
                );
            }
            $this->keep($archive, $content);
        }
        preg_match('/"([a-z0-9_,-]+)"/', (string) $index['build-command'], $extensions);
        return new Runtime(
            $this->unpack($archive),
            (string) $index['php-version'],
            isset($extensions[1]) ? explode(',', $extensions[1]) : null,
        );
    }

    /**
     * What is published for one minor version; the copy kept from the last build when it cannot be reached.
     *
     * @return array{php-version: string, build-command: string, artifacts: array<string, array<string, mixed>>}
     */
    private function index(string $minor): array
    {
        if (preg_match('/^\d+\.\d+$/D', $minor) !== 1) {
            throw new BuildException("\"{$minor}\" is not a PHP version to build with; give one as --php=8.4.");
        }
        $name = 'version_' . str_replace('.', '', $minor) . '.json';
        $kept = "{$this->cache}/{$name}";
        try {
            $json = ($this->fetch)("{$this->source}/{$name}");
        } catch (BuildException $error) {
            if (!is_file($kept)) {
                throw new BuildException(
                    "{$error->getMessage()} There may be no prebuilt PHP {$minor}, or no network.",
                    previous: $error,
                );
            }
            $json = (string) file_get_contents($kept);
        }
        $index = json_decode($json, true);
        if (!is_array($index) || !isset($index['php-version'], $index['build-command'], $index['artifacts'])) {
            throw new BuildException("{$this->source}/{$name} is not an index this version of crabphp/build can read.");
        }
        $this->keep($kept, $json);
        return $index;
    }

    /**
     * Unpacked anew each time, so that only the archive has to be trusted, and it was just checked.
     */
    private function unpack(string $archive): string
    {
        $file = "{$this->cache}/" . basename($archive, '.tar.gz') . '.sfx';
        try {
            $content = new \PharData($archive)['micro.sfx']->getContent();
        } catch (\Exception $error) {
            throw new BuildException("{$archive} holds no micro.sfx: {$error->getMessage()}", previous: $error);
        }
        $this->keep($file, $content);
        return $file;
    }

    private function keep(string $file, string $content): void
    {
        if (!is_dir($this->cache) && !@mkdir($this->cache, 0o700, true) && !is_dir($this->cache)) {
            throw new BuildException("The cache folder {$this->cache} cannot be made.");
        }
        // Moved into place whole, since another build may be reading it.
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new BuildException(
                "{$file} cannot be written. Check the folder's permissions and the disk's free space.",
            );
        }
    }
}
