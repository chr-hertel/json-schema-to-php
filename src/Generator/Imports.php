<?php

namespace Hertel\JsonSchemaToPhp\Generator;

/**
 * Collects the classes a file uses and gives each one the name to write in the code.
 */
final class Imports
{
    /** @var array<string, string> class by short name */
    private array $classes = [];

    /**
     * @param class-string $current the class the file declares
     */
    public function __construct(
        private readonly string $current,
    ) {
        $this->classes[self::shortName($current)] = $current;
    }

    public function name(string $class): string
    {
        $class = ltrim($class, '\\');
        $short = self::shortName($class);

        if (!str_contains($class, '\\') || $class !== ($this->classes[$short] ??= $class)) {
            return '\\'.$class;
        }

        return $short;
    }

    public function render(): string
    {
        $namespace = substr($this->current, 0, (int) strrpos($this->current, '\\'));
        $classes = array_filter($this->classes, static fn (string $class): bool => substr($class, 0, (int) strrpos($class, '\\')) !== $namespace);
        sort($classes);

        return [] === $classes ? '' : implode('', array_map(static fn (string $class): string => 'use '.$class.";\n", $classes))."\n";
    }

    private static function shortName(string $class): string
    {
        return substr($class, (int) strrpos('\\'.$class, '\\'));
    }
}
