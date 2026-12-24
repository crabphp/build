<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * The application a build is made of, as its folder is now. Nothing in the
 * folder is changed: what is packed is a copy, with dependencies of its own.
 */
final readonly class Project
{
    /**
     * At the top of the folder, what is of this machine or for development. Names that start with a dot, .env among
     * them, are left out as well.
     */
    private const LEFT_OUT = [
        'vendor',
        'storage',
        'tests',
        'node_modules',
        'dist',
        'phpunit.xml',
        'phpunit.xml.dist',
        'mago.toml',
    ];

    public string $name;
    /**
     * @var array<string, mixed>
     */
    private array $lock;
    /**
     * @var array<string, mixed>
     */
    private array $composer;
    /**
     * @var list<string>
     */
    private array $exclude;
    /**
     * @var array<string, string>
     */
    public array $ini;

    public function __construct(
        public string $directory,
    ) {
        foreach (['app.php', 'composer.json'] as $file) {
            if (!is_file("{$directory}/{$file}")) {
                throw new BuildException(
                    "{$directory} is not a Crab application: it has no {$file}. Run crab-build in the application's folder.",
                );
            }
        }
        if (!is_file("{$directory}/composer.lock")) {
            throw new BuildException(
                'There is no composer.lock to say which versions to pack. Run `composer update`, and commit the file.',
            );
        }
        $this->composer = self::json("{$directory}/composer.json");
        $this->lock = self::json("{$directory}/composer.lock");
        $name = basename((string) ($this->composer['name'] ?? $directory));
        $this->name = preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) === 1 ? $name : 'app';

        $settings = $this->composer['extra']['crab-build'] ?? [];
        $unknown = is_array($settings) ? array_diff(array_keys($settings), ['exclude', 'ini']) : ['it'];
        if ($unknown !== []) {
            throw new BuildException(
                'In composer.json, extra.crab-build takes "exclude", a list of paths, and "ini", PHP settings by name; not '
                . implode(', ', $unknown)
                . '.',
            );
        }
        $exclude = [];
        foreach ((array) ($settings['exclude'] ?? []) as $path) {
            if (!is_string($path) || trim($path, '/') === '') {
                throw new BuildException(
                    'In composer.json, extra.crab-build.exclude is a list of paths in the application, such as "docs".',
                );
            }
            $exclude[] = trim($path, '/');
        }
        $this->exclude = $exclude;
        // Without a php.ini, PHP would write its errors where a command writes its results.
        $ini = ['display_errors' => 'stderr'];
        foreach ((array) ($settings['ini'] ?? []) as $key => $value) {
            if (
                !is_string($key)
                || preg_match('/^[A-Za-z0-9_.]+$/D', $key) !== 1
                || !is_scalar($value)
                || preg_match('/["\r\n]/', (string) $value) === 1
            ) {
                throw new BuildException(
                    'In composer.json, extra.crab-build.ini is PHP settings by name, such as {"memory_limit": "256M"}.',
                );
            }
            $ini[$key] = is_bool($value) ? (string) (int) $value : (string) $value;
        }
        $this->ini = $ini;
    }

    /**
     * The extensions the application and what it installs ask for, by Composer's names without "ext-".
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        $needed = [];
        $provided = [];
        foreach ([$this->composer, ...($this->lock['packages'] ?? [])] as $package) {
            $needed += $package['require'] ?? [];
            // A polyfill stands in for the extension it names.
            $provided += ($package['provide'] ?? []) + ($package['replace'] ?? []);
        }
        $extensions = [];
        foreach (array_keys(array_diff_key($needed, $provided)) as $name) {
            if (str_starts_with($name, 'ext-')) {
                $extensions[] = strtolower(substr($name, 4));
            }
        }
        sort($extensions);
        return $extensions;
    }

    /**
     * Copies the application into an empty folder and installs there the versions composer.lock names, without those
     * for development.
     *
     * @param string|null $php The PHP it will run on, which Composer checks the packages against.
     */
    public function stage(string $directory, ?string $php): void
    {
        $secrets = [];
        $taken = function (string $path): bool {
            $top = !str_contains($path, '/');
            return (
                !($top && ($path[0] === '.' || in_array($path, self::LEFT_OUT, true)))
                && !in_array($path, $this->exclude, true)
                && !in_array(basename($path), ['.git', 'node_modules'], true)
            );
        };
        foreach (Files::in($this->directory, $taken) as $path => $file) {
            if (!$file->isFile()) {
                throw new BuildException(
                    "{$path} is a link to a folder, or not a file, and cannot be packed. Put the files themselves there, or leave it out with extra.crab-build.exclude in composer.json.",
                );
            }
            $name = basename($path);
            if (($name === '.env' || str_starts_with($name, '.env.')) && $name !== '.env.example') {
                $secrets[] = $path;
                continue;
            }
            $to = "{$directory}/{$path}";
            if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0o700, true) || !@copy($file->getPathname(), $to)) {
                throw new BuildException("{$path} could not be copied to {$directory}. Check the disk's free space.");
            }
        }
        if ($secrets !== []) {
            throw new BuildException(
                implode(', ', $secrets)
                    . ' would put secrets in the executable, where anyone who has it can read them. Remove it, or leave it out with extra.crab-build.exclude in composer.json.',
            );
        }
        $this->install($directory, $php);
    }

    /**
     * What will not work as it does from a folder, found by reading the application's own files.
     *
     * @return list<string>
     */
    public function warnings(string $staged): array
    {
        $warnings = [];
        if (is_dir("{$staged}/public") && iterator_count(Files::in("{$staged}/public")) > 0) {
            $warnings[] = 'public/ is not served from inside an executable: a request for one of its files is answered 404. Serve them from a proxy or a CDN.';
        }
        $written = '~(?:__DIR__|dirname\s*\(|base_path)[^;\n]*[\'"](?:[^\'"\n]*/)?storage(?:/[^\'"\n]*)?[\'"]~';
        $code = static fn(string $path): bool => $path !== 'vendor';
        foreach (Files::in($staged, $code) as $path => $file) {
            if (str_ends_with($path, '.sqlite')) {
                $warnings[] = "{$path} is packed, and can only be read there. Keep a database that is written in storage/.";
            }
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $line => $text) {
                if (preg_match($written, $text) === 1) {
                    $warnings[] =
                        "{$path}:"
                        . ($line + 1)
                        . " names storage/ by the code's own folder, where nothing can be written. Use storage_path().";
                }
            }
        }
        return $warnings;
    }

    private function install(string $directory, ?string $php): void
    {
        $lock = $this->lock;
        $linked = [];
        foreach (['packages', 'packages-dev'] as $list) {
            foreach ($lock[$list] ?? [] as $index => $package) {
                if (($package['dist']['type'] ?? null) !== 'path') {
                    continue;
                }
                // A package in a folder beside the application is copied from there, not linked to.
                $url = (string) $package['dist']['url'];
                $lock[$list][$index]['dist']['url'] = $url[0] === '/' ? $url : "{$this->directory}/{$url}";
                $lock[$list][$index]['transport-options'] = ['symlink' => false, 'relative' => false];
                $linked[] = (string) $package['name'];
            }
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        // The object form, since an empty one, such as "require-dev": {}, is not a list to Composer.
        $written = json_decode((string) file_get_contents("{$this->directory}/composer.json"));
        if ($php !== null) {
            $written->config ??= new \stdClass();
            $written->config->platform ??= new \stdClass();
            $written->config->platform->php = $php;
        }
        file_put_contents("{$directory}/composer.json", json_encode($written, $flags));
        file_put_contents("{$directory}/composer.lock", json_encode($lock, $flags));

        $binary = getenv('COMPOSER_BINARY');
        $program = is_string($binary) && is_file($binary) ? [PHP_BINARY, $binary] : ['composer'];
        [$status, $output] = Process::run(
            [
                ...$program,
                'install',
                '--no-dev',
                '--classmap-authoritative',
                '--no-scripts',
                '--no-interaction',
                '--no-progress',
                // The extensions are those of the PHP inside, not of the one that builds; extensions() checks them.
                '--ignore-platform-req=ext-*',
            ],
            $directory,
            getenv(),
        );
        if ($status !== 0) {
            throw new BuildException("Composer could not install the application's packages:\n\n{$output}");
        }
        // Composer read the tokens for private repositories in it, and whoever has the executable must not.
        Files::remove("{$directory}/auth.json");
        // Not what a package's own developer installed in it. One from an archive has none, or means to.
        foreach ($linked as $name) {
            foreach (['vendor', '.git', 'node_modules'] as $folder) {
                Files::remove("{$directory}/vendor/{$name}/{$folder}");
            }
        }
        Files::remove("{$directory}/vendor/bin");
        foreach (glob("{$directory}/vendor/*/*", GLOB_ONLYDIR) ?: [] as $package) {
            self::trim($package);
        }
    }

    /**
     * Removes what a package has at its top for whoever reads or develops it: its guide, its lock file, its caches.
     */
    private static function trim(string $package): void
    {
        foreach (array_diff(scandir($package) ?: [], ['.', '..']) as $name) {
            $path = "{$package}/{$name}";
            $guide = $name === 'docs' && is_dir($path);
            if ($guide) {
                foreach (Files::in($path) as $file) {
                    // Code, whatever its folder is called.
                    $guide = $guide && $file->getExtension() !== 'php';
                }
            }
            $license = preg_match('/^(?:licen[cs]e|copying|notice)/i', $name) === 1;
            if ($guide || $name[0] === '.' || $name === 'composer.lock' || str_ends_with($name, '.md') && !$license) {
                Files::remove($path);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $file): array
    {
        $value = json_decode((string) file_get_contents($file), true);
        if (!is_array($value)) {
            throw new BuildException("{$file} is not valid JSON: " . json_last_error_msg() . '.');
        }
        return $value;
    }
}
