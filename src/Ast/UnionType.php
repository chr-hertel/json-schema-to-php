<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class UnionType implements Type
{
    /**
     * @param list<Type> $members
     */
    public function __construct(
        public readonly array $members,
    ) {
    }
}
