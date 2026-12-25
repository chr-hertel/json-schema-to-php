<?php

namespace Hertel\JsonSchemaToPhp\Ast;

/**
 * An object without declared properties: a map from any name to a value.
 */
final class MapType implements Type
{
    public function __construct(
        public readonly Type $value,
    ) {
    }
}
