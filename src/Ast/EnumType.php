<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class EnumType implements Type
{
    /**
     * @param non-empty-list<string>|non-empty-list<int> $values
     */
    public function __construct(
        public readonly array $values,
    ) {
    }
}
