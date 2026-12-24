<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * A PHP that runs the phar appended to it: static-php-cli's micro.sfx.
 */
final readonly class Runtime
{
    /**
     * Part of PHP itself, or of an extension every build has, and so not named in a build's list.
     */
    private const ALWAYS = [
        'core',
        'date',
        'hash',
        'json',
        'libxml',
        'pcre',
        'random',
        'reflection',
        'spl',
        'standard',
    ];

    /**
     * @param string $file Where micro.sfx is.
     * @param string|null $version PHP's version; null when it is not known.
     * @param list<string>|null $extensions Composer's names of its extensions, without "ext-"; null when they are not known.
     */
    public function __construct(
        public string $file,
        public ?string $version,
        public ?array $extensions,
    ) {}

    /**
     * The extensions of a list that this PHP lacks.
     *
     * @param list<string> $needed
     * @return list<string>
     */
    public function lacks(array $needed): array
    {
        return $this->extensions === null ? [] : array_values(array_diff($needed, $this->extensions, self::ALWAYS));
    }
}
