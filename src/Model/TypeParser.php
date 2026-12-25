<?php

namespace Hertel\JsonSchemaToPhp\Model;

use Hertel\JsonSchemaToPhp\Ast\AnyType;
use Hertel\JsonSchemaToPhp\Ast\BooleanType;
use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\IntegerType;
use Hertel\JsonSchemaToPhp\Ast\ListType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\MapType;
use Hertel\JsonSchemaToPhp\Ast\NeverType;
use Hertel\JsonSchemaToPhp\Ast\NullType;
use Hertel\JsonSchemaToPhp\Ast\NumberType;
use Hertel\JsonSchemaToPhp\Ast\ObjectType;
use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Ast\ReferenceType;
use Hertel\JsonSchemaToPhp\Ast\StringType;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Exception\InvalidSchemaException;
use Hertel\JsonSchemaToPhp\Schema\Document;
use Hertel\JsonSchemaToPhp\Schema\Merger;

/**
 * Turns a normalized schema into a type.
 *
 * PHP has no anonymous object types, so where TypeScript would intersect object types (`allOf`, or `anyOf` next to
 * `properties`), their properties are collected into one object instead.
 *
 * @internal
 */
final class TypeParser
{
    public function __construct(
        private readonly Document $document,
    ) {
    }

    public function parse(mixed $schema): Type
    {
        if (false === $schema) {
            return new NeverType();
        }

        if (!\is_array($schema)) {
            return new AnyType();
        }

        if (isset($schema['$ref'])) {
            return new ReferenceType($schema['$ref']);
        }

        if (\array_key_exists('const', $schema)) {
            return $this->parseValues([$schema['const']]);
        }

        if (isset($schema['enum'])) {
            return $this->parseValues(array_values($schema['enum']));
        }

        if (isset($schema['allOf'])) {
            return $this->parseIntersection($schema);
        }

        $branches = $schema['anyOf'] ?? $schema['oneOf'] ?? null;
        if (null !== $branches) {
            return isset($schema['properties']) ? $this->parseObject($schema) : TypeOptimizer::union(array_map($this->parse(...), array_values($branches)));
        }

        if (\is_array($schema['type'] ?? null)) {
            return TypeOptimizer::union(array_map(fn (string $type): Type => $this->parse([...$schema, 'type' => $type]), array_values($schema['type'])));
        }

        return match ($schema['type'] ?? $this->inferType($schema)) {
            'string' => new StringType(),
            'integer' => new IntegerType(),
            'number' => new NumberType(),
            'boolean' => new BooleanType(),
            'null' => new NullType(),
            'array' => $this->parseArray($schema),
            'object' => $this->parseObject($schema),
            default => new AnyType(),
        };
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function inferType(array $schema): ?string
    {
        return match (true) {
            isset($schema['properties']), isset($schema['patternProperties']), isset($schema['required']), \is_array($schema['additionalProperties'] ?? null) => 'object',
            isset($schema['items']), isset($schema['prefixItems']) => 'array',
            \is_string($schema['default'] ?? null) => 'string',
            \is_bool($schema['default'] ?? null) => 'boolean',
            \is_int($schema['default'] ?? null), \is_float($schema['default'] ?? null) => 'number',
            default => null,
        };
    }

    /**
     * @param list<mixed> $values
     */
    private function parseValues(array $values): Type
    {
        if (1 === \count($values) && \is_scalar($values[0])) {
            return new LiteralType($values[0]);
        }

        if ([] !== $strings = array_values(array_filter($values, \is_string(...)))) {
            if (\count($strings) === \count($values)) {
                return new EnumType($strings);
            }

            // `null` among the values makes the enum nullable
            if (\count($strings) === \count($values) - 1 && \in_array(null, $values, true)) {
                return TypeOptimizer::union([$this->parseValues($strings), new NullType()]);
            }
        }

        if ([] !== $values && [] === array_filter($values, static fn (mixed $value): bool => !\is_int($value))) {
            /* @var non-empty-list<int> $values */
            return new EnumType($values);
        }

        // a PHP enum is backed by strings or integers only, any other mix is as good as its types
        return TypeOptimizer::union(array_map(static fn (mixed $value): Type => match (true) {
            null === $value => new NullType(),
            \is_bool($value) => new BooleanType(),
            \is_int($value) => new IntegerType(),
            \is_float($value) => new NumberType(),
            \is_string($value) => new StringType(),
            default => new AnyType(),
        }, $values));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function parseArray(array $schema): Type
    {
        if (!isset($schema['prefixItems'])) {
            return new ListType($this->parse($schema['items'] ?? true));
        }

        $items = array_map($this->parse(...), array_values($schema['prefixItems']));
        if (false !== ($schema['items'] ?? true)) {
            $items[] = $this->parse($schema['items'] ?? true);
        }

        return new ListType(TypeOptimizer::union($items));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function parseObject(array $schema): Type
    {
        $properties = $this->collectProperties($schema, []);

        // an object that allows nothing is an empty class, any other without properties a map
        if ([] !== $properties || [] === ($schema['properties'] ?? null) && false === ($schema['additionalProperties'] ?? null)) {
            return $this->object($properties, $schema);
        }

        $values = array_values($schema['patternProperties'] ?? []);
        if (\is_array($schema['additionalProperties'] ?? null) || [] === $values) {
            $values[] = $schema['additionalProperties'] ?? true;
        }

        $value = TypeOptimizer::union(array_map($this->parse(...), $values));

        return new MapType($value instanceof NeverType ? new AnyType() : $value);
    }

    /**
     * @param array<string, Property> $properties
     * @param array<string, mixed>    $schema
     */
    private function object(array $properties, array $schema): ObjectType
    {
        // JSON Schema allows any other property unless told otherwise, only a schema that says so means it
        $additional = $schema['additionalProperties'] ?? false;

        return new ObjectType(
            $properties,
            $schema['description'] ?? '',
            $schema['deprecated'] ?? false,
            false === $additional ? null : $this->parse($additional),
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function parseIntersection(array $schema): Type
    {
        $properties = $this->collectProperties($schema, []);
        if ([] !== $properties) {
            return $this->object($properties, $schema);
        }

        // not objects: the first member that says something about the type stands for all of them
        foreach ($schema['allOf'] as $member) {
            $type = $this->parse($member);
            if (!$type instanceof AnyType) {
                return $type;
            }
        }

        unset($schema['allOf']);

        return $this->parse($schema);
    }

    /**
     * The properties of an object with those its `allOf`, `anyOf` and `oneOf` contribute.
     *
     * @param list<string> $path the references followed so far
     *
     * @return array<string, Property>
     */
    private function collectProperties(mixed $schema, array $path): array
    {
        if (!\is_array($schema)) {
            return [];
        }

        if (isset($schema['$ref'])) {
            if (\in_array($schema['$ref'], $path, true)) {
                throw new InvalidSchemaException(\sprintf('"%s" extends itself.', $schema['$ref']));
            }

            return $this->collectProperties($this->document->definitions[$schema['$ref']] ?? true, [...$path, $schema['$ref']]);
        }

        $properties = [];
        foreach ($schema['allOf'] ?? [] as $member) {
            foreach ($this->collectProperties($member, $path) as $name => $property) {
                $properties[$name] = $this->intersect($properties[$name] ?? null, $property);
            }
        }

        foreach ($schema['properties'] ?? [] as $name => $propertySchema) {
            $properties[$name] = $this->intersect($properties[$name] ?? null, new Property(
                (string) $name,
                $this->parse($propertySchema),
                \in_array((string) $name, $schema['required'] ?? [], true),
                $propertySchema['description'] ?? '',
                $propertySchema['deprecated'] ?? false,
                $propertySchema[Merger::REVISIONS] ?? [],
            ));
        }

        foreach ($schema['required'] ?? [] as $name) {
            $known = $properties[$name] ?? new Property($name, new AnyType(), true);
            $properties[$name] = new Property($known->name, $known->type, true, $known->description, $known->deprecated, $known->revisions);
        }

        // only one branch has to match, so none of what a branch declares can be relied on
        foreach ([...$schema['anyOf'] ?? [], ...$schema['oneOf'] ?? []] as $branch) {
            foreach ($this->collectProperties($branch, $path) as $name => $property) {
                $properties[$name] ??= new Property($property->name, $property->type, false, $property->description, $property->deprecated, $property->revisions);
            }
        }

        return $properties;
    }

    private function intersect(?Property $first, Property $second): Property
    {
        if (null === $first) {
            return $second;
        }

        return new Property(
            $second->name,
            $second->type instanceof AnyType ? $first->type : $second->type,
            $first->required || $second->required,
            '' === $second->description ? $first->description : $second->description,
            $first->deprecated || $second->deprecated,
            [] === $second->revisions ? $first->revisions : $second->revisions,
        );
    }
}
