<?php

namespace Hertel\JsonSchemaToPhp\Config;

/**
 * How the class, enum or interface of a definition looks.
 */
final class ClassOptions
{
    /**
     * @param string|null                    $name       the class name relative to the target namespace, e.g. `Enum\Role`
     * @param list<string>                   $order      JSON names of properties, or values of an enum, that come first; the schema decides on the rest
     * @param array<string, PropertyOptions> $properties options by JSON name
     * @param list<class-string>             $traits     hand-written behavior the class uses
     * @param list<class-string>             $interfaces
     * @param string|null                    $validate   method, usually of a trait, the constructor calls last
     * @param string|null                    $deprecated text of the `@deprecated` tag
     * @param bool                           $closed     drops properties the schema doesn't name, even if it allows them explicitly
     * @param bool                           $internal   adds an `@internal` tag
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly array $order = [],
        public readonly array $properties = [],
        public readonly array $traits = [],
        public readonly array $interfaces = [],
        public readonly ?string $validate = null,
        public readonly ?string $deprecated = null,
        public readonly bool $closed = false,
        public readonly bool $internal = false,
    ) {
    }
}
