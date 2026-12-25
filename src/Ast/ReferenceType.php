<?php

namespace Hertel\JsonSchemaToPhp\Ast;

/**
 * A reference to a definition of the model, by its key. References stay symbolic, so recursive schemas need no care.
 */
final class ReferenceType implements Type
{
    public function __construct(
        public readonly string $key,
    ) {
    }
}
