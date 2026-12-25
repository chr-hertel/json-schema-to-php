<?php

namespace Hertel\JsonSchemaToPhp\Model;

use Hertel\JsonSchemaToPhp\Ast\AnyType;
use Hertel\JsonSchemaToPhp\Ast\BooleanType;
use Hertel\JsonSchemaToPhp\Ast\ClassType;
use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\IntegerType;
use Hertel\JsonSchemaToPhp\Ast\ListType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\MapType;
use Hertel\JsonSchemaToPhp\Ast\NumberType;
use Hertel\JsonSchemaToPhp\Ast\ObjectType;
use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Ast\ReferenceType;
use Hertel\JsonSchemaToPhp\Ast\StringType;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Schema\Document;
use Hertel\JsonSchemaToPhp\Schema\Merger;

/**
 * Decides which definitions and inline types become classes, and replaces references to all others by what they stand for.
 *
 * @internal
 */
final class ModelBuilder
{
    private TypeParser $parser;
    private Document $document;

    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @var array<string, list<string>> */
    private array $referrers = [];

    /**
     * @param array<string, list<string|int>> $order properties and enum values in the order they had before, by file
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $order = [],
    ) {
    }

    /**
     * @param list<string> $revisions from the oldest to the newest
     */
    public function build(Document $document, array $revisions = []): Model
    {
        $this->document = $document;
        $this->parser = new TypeParser($document);
        $this->definitions = $this->referrers = [];

        foreach ($document->definitions as $key => $schema) {
            $key = (string) $key;
            if ($this->config->isExcluded($key) || $this->config->isOpaque($key) || isset($this->config->external[$key])) {
                continue;
            }

            if ($this->isClass($key)) {
                $this->define($key, $this->parser->parse($schema), $schema);
            }
        }

        foreach ($this->referrers as $key => $paths) {
            if (!isset($this->definitions[$key])) {
                throw new ConfigurationException(\sprintf('"%s" is excluded, but "%s" refers to it. Generate it, make it opaque or name an external class for it.', $key, $paths[0]));
            }
        }

        $this->assertDistinctClasses();

        return new Model($this->definitions, $revisions);
    }

    /**
     * Whether a definition gets a class of its own, rather than being an alias of a type PHP already has.
     *
     * @param list<string> $path
     */
    private function isClass(string $key, array $path = []): bool
    {
        if ($this->config->isOpaque($key) || isset($this->config->external[$key]) || \in_array($key, $path, true)) {
            return false;
        }

        $type = $this->parser->parse($this->document->definitions[$key] ?? true);

        return match (true) {
            $type instanceof ObjectType, $type instanceof EnumType => true,
            // an interface can only stand for a union if all of its members are classes that can implement it
            $type instanceof UnionType => [] === array_filter($type->members, fn (Type $member): bool => !$member instanceof ReferenceType
                || !$this->isClass($member->key, [...$path, $key])
                || $this->parser->parse($this->document->definitions[$member->key]) instanceof EnumType),
            default => false,
        };
    }

    private function define(string $key, Type $type, mixed $schema): void
    {
        $annotations = \is_array($schema) ? array_filter($schema, static fn (string $keyword): bool => str_starts_with($keyword, 'x-'), \ARRAY_FILTER_USE_KEY) : [];

        $class = $this->config->className($key, self::toPascalCase($key));

        $this->definitions[$key] = new Definition(
            $key,
            $class,
            match (true) {
                $type instanceof EnumType => Kind::Enum,
                $type instanceof UnionType => Kind::Union,
                default => Kind::Object,
            },
            match (true) {
                $type instanceof ObjectType => $this->hoist($type, $key),
                $type instanceof UnionType => new UnionType(array_map(fn (Type $member): Type => $this->inline($member, $key), $type->members)),
                $type instanceof EnumType => $type,
                default => throw new \LogicException(\sprintf('"%s" is not a class.', $key)),
            },
            $this->config->classOptions($key),
            \is_array($schema) ? $schema['description'] ?? '' : ($type instanceof ObjectType ? $type->description : ''),
            \is_array($schema) && true === ($schema['deprecated'] ?? false),
            $annotations[Merger::REVISIONS] ?? [],
            array_diff_key($annotations, [Merger::REVISIONS => 1]),
            $this->traits($class, $this->config->classOptions($key)->traits),
            $this->order[$this->config->path($class)] ?? [],
        );
    }

    /**
     * @param class-string       $class
     * @param list<class-string> $traits
     *
     * @return list<class-string>
     */
    private function traits(string $class, array $traits): array
    {
        $trait = $this->config->namespace.'\\Behavior'.substr($class, (int) strrpos($class, '\\')).'Behavior';

        return trait_exists($trait) ? array_values(array_unique([$trait, ...$traits])) : $traits;
    }

    private function hoist(ObjectType $object, string $key): ObjectType
    {
        $options = $this->config->classOptions($key);
        $properties = [];

        foreach ($object->properties as $name => $property) {
            $propertyOptions = $options->properties[$name] ?? null;
            if ($this->config->isExcluded($key.'.'.$name)) {
                continue;
            }

            $type = $propertyOptions->type ?? $this->inline($property->type, $key.'.'.$name, $property);
            $required = $propertyOptions->required ?? $property->required;
            if ($type instanceof LiteralType && !$required) {
                // an optional constant says something by being there, unlike one that never changes
                $type = $this->scalarOf($type);
            }

            $properties[$name] = $property->with($type, $required);
        }

        $additional = null === $object->additional || $options->closed ? null : $this->inline($object->additional, $key.'.additionalProperties');

        return new ObjectType($properties, $object->description, $object->deprecated, $additional);
    }

    /**
     * Replaces references to aliases by the type they stand for, and inline objects and enums by a reference to a class.
     *
     * @param list<string> $aliases the aliases being resolved, as one can refer to itself (JSON values do)
     */
    private function inline(Type $type, string $path, ?Property $property = null, array $aliases = []): Type
    {
        if (isset($this->config->external[$path]) && ($type instanceof ObjectType || $type instanceof EnumType)) {
            return new ClassType($this->config->external[$path]);
        }

        if ($type instanceof ListType) {
            return new ListType($this->inline($type->item, $path, $property, $aliases));
        }

        if ($type instanceof MapType && isset($this->config->classes[$path])) {
            // it has no properties yet, but the config asks for a class
            $type = new ObjectType([], $property->description ?? '', false, $type->value);
        }

        if ($type instanceof MapType) {
            return new MapType($this->inline($type->value, $path, $property, $aliases));
        }

        if ($type instanceof UnionType) {
            $members = [];
            foreach ($type->members as $member) {
                $members[] = $this->inline($member, $path.($member instanceof ObjectType && \count($type->members) > 1 ? '.'.(\count($members) + 1) : ''), $property, $aliases);
            }

            return TypeOptimizer::union($members);
        }

        if ($type instanceof ObjectType || $type instanceof EnumType) {
            if ($this->config->isOpaque($path)) {
                return new MapType(new AnyType());
            }

            $this->define($path, $type, [
                'description' => $type instanceof ObjectType ? $type->description : ($property->description ?? ''),
                Merger::REVISIONS => $property->revisions ?? [],
            ]);

            return new ReferenceType($path);
        }

        if (!$type instanceof ReferenceType) {
            return $type;
        }

        $key = $type->key;
        if (isset($this->config->external[$key])) {
            return new ClassType($this->config->external[$key]);
        }

        if ($this->config->isOpaque($key)) {
            return $this->inline(new MapType(new AnyType()), $path, $property);
        }

        if ($this->isClass($key)) {
            $this->referrers[$key][] = $path;

            return $type;
        }

        if (\in_array($key, $aliases, true)) {
            return new AnyType();
        }

        return $this->inline($this->parser->parse($this->document->definitions[$key] ?? true), $path, $property, [...$aliases, $key]);
    }

    private function scalarOf(LiteralType $type): Type
    {
        return match (true) {
            \is_string($type->value) => new StringType(),
            \is_int($type->value) => new IntegerType(),
            \is_bool($type->value) => new BooleanType(),
            default => new NumberType(),
        };
    }

    /**
     * Inline types can share a class (the same enum on several objects), but only if they are the same.
     */
    private function assertDistinctClasses(): void
    {
        $byClass = [];
        foreach ($this->definitions as $key => $definition) {
            $other = $byClass[$definition->class] ??= $definition;

            if ($other->type instanceof EnumType && $definition->type instanceof EnumType) {
                if ([] === array_diff($definition->type->values, $other->type->values) && [] === array_diff($other->type->values, $definition->type->values)) {
                    continue;
                }
            } elseif ($other == $definition || array_map($this->shapeOf(...), $other->properties()) == array_map($this->shapeOf(...), $definition->properties()) && $other->kind === $definition->kind && Kind::Union !== $other->kind) {
                continue;
            }

            throw new ConfigurationException(\sprintf('"%s" and "%s" would both become "%s", but they differ. Configure a name for one of them.', $other->key, $key, $definition->class));
        }
    }

    /**
     * @return array{Type, bool}
     */
    private function shapeOf(Property $property): array
    {
        return [$property->type, $property->required];
    }

    private static function toPascalCase(string $key): string
    {
        $words = preg_split('/[^a-zA-Z0-9]+/', $key, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $name = implode('', array_map(ucfirst(...), $words));

        return 1 === preg_match('/^\d/', $name) || '' === $name ? '_'.$name : $name;
    }
}
