<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class ListType implements Type
{
    public function __construct(
        public readonly Type $item,
    ) {
    }
}
