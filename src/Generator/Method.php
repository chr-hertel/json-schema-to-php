<?php

namespace Hertel\JsonSchemaToPhp\Generator;

/**
 * A method of a class that is being generated. The body is not indented.
 */
final class Method
{
    /**
     * @param list<string> $tags the tags of the doc block
     */
    public function __construct(
        public string $signature,
        public string $body,
        public string $description = '',
        public array $tags = [],
    ) {
    }
}
