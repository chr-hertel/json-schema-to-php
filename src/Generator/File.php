<?php

namespace Hertel\JsonSchemaToPhp\Generator;

final class File
{
    /**
     * @param string $path relative to the directory of the target namespace
     */
    public function __construct(
        public readonly string $path,
        public readonly string $content,
    ) {
    }
}
