<?php

namespace Hertel\JsonSchemaToPhp\Diff;

/**
 * @internal
 */
final class Change
{
    public function __construct(
        public readonly Impact $impact,
        public readonly string $subject,
        public readonly string $message,
    ) {
    }
}
