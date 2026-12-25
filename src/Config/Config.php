<?php

namespace Hertel\JsonSchemaToPhp\Config;

use Hertel\JsonSchemaToPhp\Extension\ClassExtensionInterface;
use Hertel\JsonSchemaToPhp\Extension\SchemaTransformerInterface;

/**
 * Definitions are addressed by their name in the schema, inline types by the path to them (`Tool.annotations`).
 * Wherever a pattern is accepted, `*` stands for any characters but the dot.
 */
final class Config
{
    /**
     * @param string                           $namespace    the target namespace
     * @param array<string, ClassOptions>      $classes      options by name, path or pattern; the first match wins, exact names go first
     * @param array<string, string>            $namespaces   sub-namespaces by pattern, for classes without a configured name
     * @param list<string>                     $exclude      names or patterns of definitions and properties (`Tool.icons`) that are not generated
     * @param list<string>                     $inlined      like `exclude`, for definitions whose content ends up in others, so changes show there
     * @param list<string>                     $opaque       names or patterns of definitions that stay plain arrays
     * @param array<string, class-string>      $external     hand-written classes that take the place of a definition or inline type
     * @param list<string>                     $lenient      names or patterns of optional properties (`*.title`) that `fromArray()` ignores if the value does not fit, instead of throwing
     * @param list<string>                     $nonEmpty     names or patterns of required strings that `fromArray()` does not accept if they are empty
     * @param array<string, list<string>>      $deprecated   names or patterns of definitions and properties, by the text of their `@deprecated` tag
     * @param list<string>|null                $final        names or patterns of definitions whose class is `final`, the others are only tagged `@final`; `null` for all
     * @param array<string, string>            $renames      older names of definitions, mapped to the current one
     * @param list<SchemaTransformerInterface> $transformers change the definitions of each revision before they are merged
     * @param list<ClassExtensionInterface>    $extensions   change generated classes
     * @param string                           $fileHeader   text of the comment at the top of each file
     * @param string                           $note         text at the end of each class description, e.g. how to regenerate it
     * @param class-string<\Throwable>         $exception    what `fromArray()` throws on data that does not fit
     * @param string|null                      $absent       enum case or constant (`Foo\Bar::Baz`) that stands for "not given" where `null` is a value
     * @param string                           $support      name of the generated helper class, relative to the target namespace
     * @param string|null                      $unreleased   the revision that can still change; what only it has is tagged `@experimental`
     * @param string                           $revisionName how descriptions call a revision
     */
    public function __construct(
        public readonly string $namespace,
        public readonly array $classes = [],
        public readonly array $namespaces = [],
        public readonly array $exclude = [],
        public readonly array $inlined = [],
        public readonly array $opaque = [],
        public readonly array $external = [],
        public readonly array $renames = [],
        public readonly array $transformers = [],
        public readonly array $extensions = [],
        public readonly string $fileHeader = '',
        public readonly string $note = 'This class is generated from a JSON Schema, do not edit it.',
        public readonly string $exception = \InvalidArgumentException::class,
        public readonly ?string $absent = null,
        public readonly string $support = 'Internal\Data',
        public readonly ?string $unreleased = null,
        public readonly string $revisionName = 'revision',
        public readonly array $lenient = [],
        public readonly array $nonEmpty = [],
        public readonly ?array $final = null,
        public readonly array $deprecated = [],
    ) {
    }

    public function classOptions(string $key): ClassOptions
    {
        return $this->classes[$key] ?? self::match($this->classes, $key) ?? new ClassOptions();
    }

    public function isNonEmpty(string $key): bool
    {
        return null !== self::match(array_fill_keys($this->nonEmpty, true), $key);
    }

    /**
     * The text of the `@deprecated` tag, or `null` if there is none.
     */
    public function deprecation(string $key): ?string
    {
        foreach ($this->deprecated as $text => $names) {
            if (null !== self::match(array_fill_keys($names, true), $key)) {
                return $text;
            }
        }

        return null;
    }

    public function isFinal(string $key): bool
    {
        return null === $this->final || null !== self::match(array_fill_keys($this->final, true), $key);
    }

    public function isLenient(string $key): bool
    {
        return null !== self::match(array_fill_keys($this->lenient, true), $key);
    }

    public function isExcluded(string $key): bool
    {
        return $this->isInlined($key) || null !== self::match(array_fill_keys($this->exclude, true), $key);
    }

    public function isInlined(string $key): bool
    {
        return null !== self::match(array_fill_keys($this->inlined, true), $key);
    }

    public function isOpaque(string $key): bool
    {
        return null !== self::match(array_fill_keys($this->opaque, true), $key);
    }

    /**
     * @return class-string
     */
    public function className(string $key, string $default): string
    {
        $name = $this->classOptions($key)->name;

        if (null === $name) {
            $namespace = self::match($this->namespaces, $key);
            $name = null === $namespace ? $default : $namespace.'\\'.$default;
        }

        /** @var class-string $class */
        $class = $this->namespace.'\\'.$name;

        return $class;
    }

    /**
     * The file of a class, relative to the directory of the target namespace.
     *
     * @param class-string $class
     */
    public function path(string $class): string
    {
        return strtr(substr($class, \strlen($this->namespace) + 1), '\\', '/').'.php';
    }

    /**
     * @template T
     *
     * @param array<string, T> $patterns
     *
     * @return T|null
     */
    private static function match(array $patterns, string $key): mixed
    {
        foreach ($patterns as $pattern => $value) {
            if ($pattern === $key) {
                return $value;
            }

            $regex = '/^'.str_replace('\*', '[^.]*', preg_quote($pattern, '/')).'$/';
            if (str_contains($pattern, '*') && 1 === preg_match($regex, $key)) {
                return $value;
            }
        }

        return null;
    }
}
