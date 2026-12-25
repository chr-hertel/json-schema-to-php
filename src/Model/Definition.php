<?php

namespace Hertel\JsonSchemaToPhp\Model;

use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\ObjectType;
use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;
use Hertel\JsonSchemaToPhp\Config\ClassOptions;
use Hertel\JsonSchemaToPhp\Config\PropertyOptions;

/**
 * A definition or inline type that becomes a class, an enum or an interface.
 */
final class Definition
{
    /**
     * @param class-string         $class
     * @param list<string>         $revisions
     * @param array<string, mixed> $annotations the `x-*` keywords of the schema
     * @param list<class-string>   $traits
     * @param list<string|int>     $order       JSON names of properties, or values of an enum, that come first
     */
    public function __construct(
        public readonly string $key,
        public readonly string $class,
        public readonly Kind $kind,
        public readonly ObjectType|EnumType|UnionType $type,
        public readonly ClassOptions $options,
        public readonly string $description = '',
        public readonly bool $deprecated = false,
        public readonly array $revisions = [],
        public readonly array $annotations = [],
        public readonly array $traits = [],
        public readonly array $order = [],
    ) {
    }

    public function shortName(): string
    {
        return substr($this->class, (int) strrpos('\\'.$this->class, '\\'));
    }

    /**
     * @return array<string, Property>
     */
    public function properties(): array
    {
        return $this->type instanceof ObjectType ? $this->type->properties : [];
    }

    /**
     * The type of the values under names the schema doesn't know, if the object keeps them.
     */
    public function additional(): ?Type
    {
        return $this->type instanceof ObjectType ? $this->type->additional : null;
    }

    public function propertyOptions(Property $property): PropertyOptions
    {
        return $this->options->properties[$property->name] ?? new PropertyOptions();
    }
}
