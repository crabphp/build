<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * Joins an application and a PHP into one executable.
 */
final class Packer
{
    /**
     * What PHP runs first. The certificates HTTPS is checked with are at another place on each kind of Linux, and
     * the PHP inside knows one of them.
     */
    private const MAIN = <<<'PHP'
        <?php

        declare(strict_types=1);

        if (getenv('SSL_CERT_FILE') === false && !is_file(openssl_get_cert_locations()['default_cert_file'])) {
            foreach ([
                '/etc/ssl/certs/ca-certificates.crt',
                '/etc/pki/tls/certs/ca-bundle.crt',
                '/etc/ssl/ca-bundle.pem',
            ] as $certificates) {
                if (is_file($certificates)) {
                    putenv("SSL_CERT_FILE={$certificates}");
                    break;
                }
            }
        }
        require __DIR__ . '/vendor/autoload.php';
        exit(Crab\Cua::run(__DIR__ . '/app.php', array_slice($argv, 1)));

        PHP;

    /**
     * @param string $application The folder to pack, as Project::stage() leaves it.
     * @param array<string, string> $ini PHP settings the executable starts with.
     * @param string $output The file to write.
     */
    public static function pack(string $application, Runtime $runtime, array $ini, string $output): void
    {
        if (file_exists("{$application}/crab-main.php")) {
            throw new BuildException('The application has a crab-main.php, the name of what starts it. Rename it.');
        }
        $file = "{$output}.phar";
        try {
            $phar = new \Phar($file);
            // Not compressed: PHP unpacks a compressed file through a handle the forked workers share, and they spoil
            // one another's reads. One that is not compressed is read from memory.
            $phar->startBuffering();
            $phar->buildFromIterator(Files::in($application), $application);
            $phar->addFromString('crab-main.php', self::MAIN);
            $phar->setStub(
                "<?php Phar::mapPhar('crab.phar'); require 'phar://crab.phar/crab-main.php'; __HALT_COMPILER();",
            );
            $phar->stopBuffering();
            unset($phar);
        } catch (\PharException|\UnexpectedValueException $error) {
            throw new BuildException("The application could not be packed: {$error->getMessage()}", previous: $error);
        }
        $settings = '';
        foreach ($ini as $name => $value) {
            $settings .= "{$name}=\"{$value}\"\n";
        }
        // How micro takes settings: a mark, the length of what follows, and an ini file's text.
        $header = "\xfd\xf6\x69\xe6" . pack('N', strlen($settings)) . $settings;
        $written = @file_put_contents($output, file_get_contents($runtime->file) . $header);
        $written = $written !== false && @file_put_contents($output, file_get_contents($file), FILE_APPEND) !== false;
        @unlink($file);
        if (!$written || !@chmod($output, 0o755)) {
            throw new BuildException(
                "{$output} cannot be written. Check the folder's permissions and the disk's free space.",
            );
        }
    }
}
