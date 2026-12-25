<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class ObjectType implements Type
{
    /**
     * @param array<string, Property> $properties
     * @param Type|null               $additional type of the values under any other name, if the schema mentions them
     */
    public function __construct(
        public readonly array $properties,
        public readonly string $description = '',
        public readonly bool $deprecated = false,
        public readonly ?Type $additional = null,
    ) {
    }
}
