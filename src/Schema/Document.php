<?php

namespace Hertel\JsonSchemaToPhp\Schema;

/**
 * The definitions of one schema, or of one revision of it. Every `$ref` holds the key of another definition.
 *
 * @phpstan-type Schema array<string, mixed>|bool
 */
final class Document
{
    /**
     * @param array<string, Schema> $definitions
     */
    public function __construct(
        public readonly array $definitions,
        public readonly string $revision = '',
    ) {
    }

    /**
     * @param array<string, Schema> $definitions
     */
    public function withDefinitions(array $definitions): self
    {
        return new self($definitions, $this->revision);
    }
}
