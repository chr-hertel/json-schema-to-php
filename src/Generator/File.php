<?php

namespace Hertel\JsonSchemaToPhp\Generator;

final class File
{
    /**
     * @param string           $path  relative to the directory of the target namespace
     * @param list<string|int> $order JSON names of the constructor parameters, or the values of an enum
     */
    public function __construct(
        public readonly string $path,
        public readonly string $content,
        public readonly array $order = [],
    ) {
    }
}
