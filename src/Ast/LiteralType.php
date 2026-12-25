<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class LiteralType implements Type
{
    public function __construct(
        public readonly string|int|float|bool $value,
    ) {
    }
}
