<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * The crab-build command. It is a program of its own and not a command of
 * `php cua`: that would need a plugin in app.php, and an application packed
 * without its development packages could not load it.
 */
final readonly class Cli
{
    private const HELP = <<<'TEXT'
        Builds the application in this folder into one executable, with PHP inside.

        Usage: vendor/bin/crab-build [options]

        Options:
          --target=linux-x86_64   What it is to run on: linux-x86_64, linux-aarch64 or macos-aarch64.
                                  This machine's when left out.
          --output=dist/shop      The file to write. dist/ and the application's name when left out.
          --php=8.4               The PHP inside. The version that runs the build when left out.
          --runtime=micro.sfx     A PHP you built with static-php-cli, in place of a prebuilt one.
          --help                  Show this.

        Copy the file to a server, put a .env beside it, and run it as you run `php cua`:

          ./shop migrate
          ./shop start --daemon

        TEXT;

    private const EXAMPLES = [
        'target' => 'linux-x86_64',
        'output' => 'dist/app',
        'php' => '8.4',
        'runtime' => 'path/to/micro.sfx',
    ];

    /**
     * @var \Closure(string): void
     */
    private \Closure $write;

    /**
     * @param (\Closure(string): void)|null $write Takes each line; standard output when left out.
     */
    public function __construct(
        ?\Closure $write = null,
        private ?Runtimes $runtimes = null,
    ) {
        $this->write = $write ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };
    }

    /**
     * @param list<string> $arguments
     * @return int The exit status.
     */
    public function run(array $arguments, string $directory): int
    {
        if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
            ($this->write)(rtrim(self::HELP));
            return 0;
        }
        try {
            $this->build(self::options($arguments), $directory);
            return 0;
        } catch (BuildException $error) {
            ($this->write)("Not built. {$error->getMessage()}");
            return 1;
        }
    }

    /**
     * @param array<string, string> $options
     */
    private function build(array $options, string $directory): void
    {
        $project = new Project($directory);
        $target = $options['target'] ?? Runtimes::host();
        $output = $options['output'] ?? "dist/{$project->name}";
        $output = $output[0] === '/' ? $output : "{$directory}/{$output}";
        if (is_dir($output)) {
            throw new BuildException("{$output} is a folder. Name a file, as --output=dist/{$project->name}.");
        }
        $here = $target === Runtimes::host();
        $runtime = $this->runtime($options, $directory, $target, $here);
        $lacks = $runtime->lacks($project->extensions());
        if ($lacks !== []) {
            throw new BuildException(
                'The application needs '
                . implode(', ', array_map(static fn(string $name): string => "ext-{$name}", $lacks))
                . ', which the PHP to pack does not have. Build one that does with static-php-cli, and give it with --runtime=path/to/micro.sfx.',
            );
        }

        $work = sys_get_temp_dir() . '/crab-build-' . bin2hex(random_bytes(6));
        mkdir($work, 0o700);
        try {
            ($this->write)('Installing the packages without those for development');
            mkdir("{$work}/app", 0o700);
            $project->stage("{$work}/app", $runtime->version);
            foreach ($project->warnings("{$work}/app") as $warning) {
                ($this->write)("  Note: {$warning}");
            }
            ($this->write)("Packing it with PHP {$runtime->version} for {$target}");
            mkdir("{$work}/built", 0o700);
            $built = "{$work}/built/{$project->name}";
            Packer::pack("{$work}/app", $runtime, $project->ini, $built);
            if ($here) {
                ($this->write)('Starting it once, to see that it loads');
                self::try($built, "{$work}/built");
            } else {
                ($this->write)(
                    "  Note: it is for {$target}, so it was not started here. Run it there with `list` first.",
                );
            }
            self::place($built, $output);
        } finally {
            Files::remove($work);
        }
        ($this->write)(sprintf('Built %s, %.1f MB', $output, filesize($output) / 1_000_000));
    }

    /**
     * @param array<string, string> $options
     */
    private function runtime(array $options, string $directory, string $target, bool $here): Runtime
    {
        $file = $options['runtime'] ?? null;
        if ($file === null) {
            $cache = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache';
            $runtimes = $this->runtimes ?? new Runtimes("{$cache}/crab-build", Runtimes::download(...));
            return $runtimes->get($options['php'] ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $target);
        }
        if (isset($options['php'])) {
            throw new BuildException('--runtime is a PHP already, so --php cannot choose one. Give one of the two.');
        }
        $file = $file[0] === '/' ? $file : "{$directory}/{$file}";
        if (!is_file($file)) {
            throw new BuildException("There is no {$file}. Give the micro.sfx static-php-cli built.");
        }
        return $here ? self::inspect($file) : new Runtime($file, null, null);
    }

    /**
     * What a micro.sfx of this machine's own kind says of itself.
     */
    private static function inspect(string $file): Runtime
    {
        $probe = sys_get_temp_dir() . '/crab-build-' . bin2hex(random_bytes(6));
        try {
            file_put_contents(
                $probe,
                file_get_contents($file) . '<?php echo json_encode([PHP_VERSION, get_loaded_extensions()]);',
            );
            chmod($probe, 0o700);
            [$status, $output] = Process::run([$probe], dirname($probe), []);
        } finally {
            @unlink($probe);
        }
        $said = json_decode($output, true);
        if ($status !== 0 || !is_array($said)) {
            throw new BuildException("{$file} does not run on this machine as a micro.sfx does: {$output}");
        }
        return new Runtime($file, $said[0], array_map(static fn(string $name): string => strtolower(str_replace(
            ' ',
            '-',
            $name,
        )), $said[1]));
    }

    /**
     * Lists its commands, which loads the application and serves nothing. It is given none of this machine's
     * environment, as it will have none of it on a server.
     */
    private static function try(string $file, string $directory): void
    {
        [$status, $output] = Process::run([$file, 'list'], $directory, ['PATH' => (string) getenv('PATH')]);
        if ($status !== 0) {
            throw new BuildException(
                "The executable was made, but the application does not load in it:\n\n{$output}\n\nIf it names a class of a development package, that is not packed: move the package to \"require\" in composer.json, or leave its plugin out of app.php.",
            );
        }
    }

    /**
     * Moves the file into place whole: one that is running cannot be written over, but can be replaced.
     */
    private static function place(string $built, string $output): void
    {
        $folder = dirname($output);
        $temporary = $output . '.' . bin2hex(random_bytes(6));
        if (
            !is_dir($folder) && !@mkdir($folder, 0o777, true)
            || !@copy($built, $temporary)
            || !@chmod($temporary, 0o755)
            || !@rename($temporary, $output)
        ) {
            @unlink($temporary);
            throw new BuildException(
                "{$output} cannot be written. Check the folder's permissions and the disk's free space.",
            );
        }
    }

    /**
     * @param list<string> $arguments
     * @return array<string, string>
     */
    private static function options(array $arguments): array
    {
        $options = [];
        foreach ($arguments as $argument) {
            preg_match('/^--([a-z]+)(?:=(.*))?$/Ds', $argument, $match);
            $name = $match[1] ?? '';
            $example = self::EXAMPLES[$name] ?? null;
            if ($example === null) {
                throw new BuildException("There is no {$argument}. `crab-build --help` lists the options.");
            }
            if (($match[2] ?? '') === '') {
                throw new BuildException("--{$name} needs a value; use --{$name}={$example}.");
            }
            $options[$name] = $match[2];
        }
        return $options;
    }
}
