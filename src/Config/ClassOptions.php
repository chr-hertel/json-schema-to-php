<?php

namespace Hertel\JsonSchemaToPhp\Config;

/**
 * How the class, enum or interface of a definition looks.
 */
final class ClassOptions
{
    /**
     * @param string|null                    $name        the class name relative to the target namespace, e.g. `Enum\Role`
     * @param array<string, PropertyOptions> $properties  options by JSON name; for an enum by value, where only the description counts
     * @param list<class-string>             $traits      hand-written behavior the class uses, besides the trait with its name
     * @param list<class-string>             $interfaces
     * @param bool                           $closed      drops properties the schema doesn't name, even if it allows them explicitly
     * @param bool                           $internal    adds an `@internal` tag
     * @param string|null                    $description text that follows the one of the schema
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly array $properties = [],
        public readonly array $traits = [],
        public readonly array $interfaces = [],
        public readonly bool $closed = false,
        public readonly bool $internal = false,
        public readonly ?string $description = null,
    ) {
    }
}
