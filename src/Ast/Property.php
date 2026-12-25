<?php

namespace Hertel\JsonSchemaToPhp\Ast;

final class Property
{
    /**
     * @param list<string> $revisions the revisions that know the property; empty if the schema has only one
     */
    public function __construct(
        public readonly string $name,
        public readonly Type $type,
        public readonly bool $required,
        public readonly string $description = '',
        public readonly bool $deprecated = false,
        public readonly array $revisions = [],
    ) {
    }

    public function with(Type $type, bool $required): self
    {
        return new self($this->name, $type, $required, $this->description, $this->deprecated, $this->revisions);
    }
}
