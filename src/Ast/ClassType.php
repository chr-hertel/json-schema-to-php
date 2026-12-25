<?php

namespace Hertel\JsonSchemaToPhp\Ast;

/**
 * A class that is not generated but takes part in the model: it has `fromArray()` and is serializable.
 */
final class ClassType implements Type
{
    public function __construct(
        public readonly string $class,
    ) {
    }
}
