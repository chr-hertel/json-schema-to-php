<?php

namespace Hertel\JsonSchemaToPhp\Generator;

use Hertel\JsonSchemaToPhp\Ast\AnyType;
use Hertel\JsonSchemaToPhp\Ast\BooleanType;
use Hertel\JsonSchemaToPhp\Ast\ClassType;
use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\IntegerType;
use Hertel\JsonSchemaToPhp\Ast\ListType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\MapType;
use Hertel\JsonSchemaToPhp\Ast\NullType;
use Hertel\JsonSchemaToPhp\Ast\NumberType;
use Hertel\JsonSchemaToPhp\Ast\ObjectType;
use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Ast\ReferenceType;
use Hertel\JsonSchemaToPhp\Ast\StringType;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Model\Definition;
use Hertel\JsonSchemaToPhp\Model\Kind;
use Hertel\JsonSchemaToPhp\Model\Model;

/**
 * Generates the immutable class of an object definition.
 */
final class ClassGenerator
{
    private Imports $imports;
    private TypeRenderer $types;

    /** @var array<string, Method> the hydrators of unions the current class needs */
    private array $unionMethods = [];

    public function __construct(
        private readonly Model $model,
        private readonly Config $config,
        private readonly Annotator $annotator,
    ) {
    }

    public function generate(Definition $definition): ClassCode
    {
        $this->imports = new Imports($definition->class);
        $this->types = new TypeRenderer($this->model, $this->imports->name(...));
        $this->unionMethods = [];

        $code = new ClassCode($this->imports, $definition->shortName(), $this->config->isFinal($definition->key));
        $code->docBlock = $this->annotator->describe($definition, $code->isFinal ? [] : ['@final']);
        $code->traits = array_map($this->imports->name(...), $definition->traits);

        $unions = $this->model->unionsOf($definition);
        $code->implements = array_map($this->imports->name(...), [
            ...array_map(static fn (Definition $union): string => $union->class, $unions),
            ...$definition->options->interfaces,
        ]);
        if ([] === $code->implements) {
            $code->implements = ['\JsonSerializable'];
        }

        foreach ($this->literals($definition) as $property) {
            \assert($property->type instanceof LiteralType);
            $code->constants[Naming::constant($property->name)] = $property->type->value;
        }

        $this->addConstructor($code, $definition);

        $code->methods['fromArray'] = new Method(
            'public static function fromArray(array $data): self',
            $this->hydrate($definition, '$data', $definition->shortName().' data'),
            tags: ['@param array<string, mixed> $data'],
        );

        foreach ($this->parameters($definition) as $property) {
            if ($this->tracksPresence($definition, $property)) {
                $flag = 'has'.ucfirst($this->phpName($definition, $property));
                $code->methods[$flag] = new Method(\sprintf('public function %s(): bool', $flag), \sprintf('return $this->%s;', $flag));
            }
        }

        $canBeEmpty = $this->canBeEmpty($definition);
        $isEmpty = $definition->type instanceof ObjectType && [] === $definition->properties() && null === $definition->type->additional;
        $code->methods['jsonSerialize'] = new Method(
            'public function jsonSerialize(): '.($isEmpty ? '' : 'array').($canBeEmpty && !$isEmpty ? '|' : '').($canBeEmpty ? '\stdClass' : ''),
            $this->serialize($definition, $canBeEmpty ? 'new \stdClass()' : null),
            tags: $isEmpty ? [] : ['@return '.$this->serializedShape($definition).($canBeEmpty ? '|\stdClass' : '')],
        );

        $this->addUnionMethods($code);

        foreach ($this->config->extensions as $extension) {
            $extension->extend($code, $definition, $this);
        }

        return $code;
    }

    /**
     * Statements that create the object from the array in a variable.
     *
     * @param string $context what the array is, for error messages
     */
    public function hydrate(Definition $definition, string $variable, string $context): string
    {
        $arguments = [];
        foreach ($this->parameters($definition) as $property) {
            $arguments[] = \sprintf('    %s: %s,', $this->phpName($definition, $property), $this->hydrateProperty($definition, $property, $variable, $context));
        }

        if (null !== $additional = $definition->additional()) {
            $names = implode(', ', array_map(static fn (string $name): string => var_export($name, true).' => true', array_map(strval(...), array_keys($definition->properties()))));
            $values = \sprintf('array_diff_key(%s, [%s])', $variable, $names);
            $item = $this->hydrateValue($additional, '$item', '*', $context, 'additionalProperties');
            $arguments[] = \sprintf('    additionalProperties: %s,', '$item' === $item ? $values : \sprintf('array_map(static fn (mixed $item): %s => %s, %s)', $this->types->native($additional), $item, $values));
        }

        return [] === $arguments ? 'return new self();' : "return new self(\n".implode("\n", $arguments)."\n);";
    }

    /**
     * Statements that return the object as an array to be encoded as JSON.
     *
     * @param string|null $empty the expression to return in place of an empty array
     */
    public function serialize(Definition $definition, ?string $empty = null): string
    {
        $entries = '';
        $statements = '';

        foreach ($this->literals($definition) as $property) {
            $entries .= \sprintf("    %s => self::%s,\n", var_export($property->name, true), Naming::constant($property->name));
        }

        foreach ($this->parameters($definition) as $property) {
            $name = '$this->'.$this->phpName($definition, $property);
            $key = var_export($property->name, true);
            $value = $this->serializeValue($property->type, $name);

            if ($this->isAlwaysSerialized($definition, $property)) {
                $entries .= \sprintf("    %s => %s,\n", $key, $this->isNullable($property) && $value !== $name ? \sprintf('null === %s ? null : %s', $name, $value) : $value);

                continue;
            }

            $condition = match (true) {
                $this->tracksPresence($definition, $property) => '$this->has'.ucfirst($this->phpName($definition, $property)),
                $definition->propertyOptions($property)->omitDefault => $this->defaultValue($definition, $property).' !== '.$name,
                default => 'null !== '.$name,
            };
            $statements .= \sprintf("\nif (%s) {\n    \$data[%s] = %s;\n}\n", $condition, $key, $value);
        }

        if (null !== $additional = $definition->additional()) {
            $item = $this->serializeValue($additional, '$item');
            $statements .= \sprintf("\n\$data += %s;\n", '$item' === $item ? '$this->additionalProperties' : \sprintf('array_map(static fn (%s $item): mixed => %s, $this->additionalProperties)', $this->types->native($additional), $item));
        }

        if ('' === $statements) {
            return '' === $entries ? 'return '.($empty ?? '[]').';' : "return [\n".$entries.'];';
        }

        return ('' === $entries ? "\$data = [];\n" : "\$data = [\n".$entries."];\n").$statements."\n".(null === $empty ? 'return $data;' : \sprintf('return [] === $data ? %s : $data;', $empty));
    }

    /**
     * Whether an object can have nothing to serialize.
     */
    public function canBeEmpty(Definition $definition): bool
    {
        return [] === array_filter($definition->properties(), fn (Property $property): bool => $property->type instanceof LiteralType || $this->isAlwaysSerialized($definition, $property));
    }

    /**
     * The array shape `serialize()` returns.
     */
    public function serializedShape(Definition $definition): string
    {
        $shape = '';
        foreach ($this->literals($definition) as $property) {
            \assert($property->type instanceof LiteralType);
            $shape .= \sprintf("    %s: %s,\n", self::shapeKey($property->name), var_export($property->type->value, true));
        }

        foreach ($this->parameters($definition) as $property) {
            $always = $this->isAlwaysSerialized($definition, $property);
            $shape .= \sprintf("    %s%s: %s,\n", self::shapeKey($property->name), $always ? '' : '?', $this->serializedType($property->type));
        }

        if (null !== $definition->additional()) {
            return 'array<string, mixed>';
        }

        return '' === $shape ? 'array{}' : "array{\n".$shape.'}';
    }

    /**
     * The properties that are parameters of the constructor: required ones first, unless the known order has an
     * optional one before them.
     *
     * @return list<Property>
     */
    public function parameters(Definition $definition): array
    {
        $properties = array_filter($definition->properties(), static fn (Property $property): bool => !$property->type instanceof LiteralType);
        $pinned = array_filter(array_map(static fn (string|int $name): ?Property => $properties[$name] ?? null, $definition->order));
        while ([] !== $pinned && !end($pinned)->required) {
            array_pop($pinned);
        }

        /** @var array<string, Property> $properties */
        $properties = [...array_intersect_key(array_flip($definition->order), $properties), ...$properties];
        $isPinned = static fn (Property $property): bool => \in_array($property, $pinned, true);
        $rest = array_filter($properties, static fn (Property $property): bool => !$isPinned($property));

        return [
            ...array_values($pinned),
            ...array_values(array_filter($rest, static fn (Property $property): bool => $property->required)),
            ...array_values(array_filter($rest, static fn (Property $property): bool => !$property->required)),
        ];
    }

    public function phpName(Definition $definition, Property $property): string
    {
        return $definition->propertyOptions($property)->name ?? Naming::property($property->name);
    }

    public function type(Definition $definition, Property $property): string
    {
        return $this->types->doc($property->type, $this->isNullable($property, $definition));
    }

    private function addConstructor(ClassCode $code, Definition $definition): void
    {
        $parameters = $this->parameters($definition);
        foreach ($parameters as $position => $property) {
            $options = $definition->propertyOptions($property);
            $name = $this->phpName($definition, $property);
            $nullable = $this->isNullable($property, $definition);
            $native = $this->types->native($property->type, $nullable);
            $doc = $this->types->doc($property->type, $nullable);
            $isLeading = [] !== array_filter(\array_slice($parameters, $position), static fn (Property $next): bool => $next->required);
            $default = $isLeading ? '' : ' = '.$this->defaultValue($definition, $property);

            $docBlock = $this->annotator->describeProperty($definition, $property, $doc === $native ? [] : ['@var '.$doc]);

            if ($this->tracksPresence($definition, $property)) {
                \assert(null !== $this->config->absent);
                [$class, $constant] = explode('::', $this->config->absent);
                $absent = $this->imports->name($class).'::'.$constant;
                $flag = 'has'.ucfirst($name);

                $code->properties[] = $docBlock.\sprintf('public readonly mixed $%s;', $name);
                $code->properties[] = \sprintf('private readonly bool $%s;', $flag);
                $code->parameters[] = \sprintf('mixed $%s = %s,', $name, $absent);
                $code->constructorBody[] = \sprintf('$this->%s = %s !== $%s;', $flag, $absent, $name);
                $code->constructorBody[] = \sprintf('$this->%s = $this->%s ? $%1$s : null;', $name, $flag);

                continue;
            }

            if (null !== $options->normalize) {
                $code->properties[] = $docBlock.\sprintf('public readonly %s $%s;', $native, $name);
                $code->parameters[] = \sprintf('%s $%s%s,', $native, $name, $default);
                if ($doc !== $native) {
                    $code->constructorParameters['$'.$name] = $doc;
                }
                $normalized = \sprintf('self::%s($%s)', $options->normalize, $name);
                $code->constructorBody[] = \sprintf('$this->%s = %s;', $name, $nullable ? \sprintf('null === $%s ? null : %s', $name, $normalized) : $normalized);

                continue;
            }

            $code->parameters[] = $docBlock.\sprintf('public readonly %s $%s%s,', $native, $name, $default);
        }

        foreach ($this->parameters($definition) as $property) {
            if ([] !== $classes = $this->itemClasses($property->type)) {
                $name = $this->phpName($definition, $property);
                $code->constructorBody[] = \sprintf('%s::assertItems($this->%s, %s, %s);', $this->support(), $name, var_export($definition->shortName().'::$'.$name, true), implode(', ', array_map(static fn (string $class): string => $class.'::class', $classes)));
            }
        }

        if (null !== $additional = $definition->additional()) {
            $code->parameters[] = $this->annotator->docBlock->render('Any other property.', ['@var array<string, '.$this->types->doc($additional).'>']).'public readonly array $additionalProperties = [],';
        }

        if ([] !== array_filter($definition->traits, static fn (string $trait): bool => method_exists($trait, 'validate'))) {
            $code->constructorBody[] = '$this->validate();';
        }
    }

    private function defaultValue(Definition $definition, Property $property): string
    {
        $default = $definition->propertyOptions($property)->default;

        if (null === $default || [] === $default) {
            return null === $default ? 'null' : '[]';
        }

        if ($property->type instanceof ReferenceType && Kind::Enum === $this->model->get($property->type->key)->kind) {
            if (!\in_array($default, $this->enumValues($property->type), true)) {
                throw new ConfigurationException(\sprintf('The default of "%s.%s" is not one of its values.', $definition->key, $property->name));
            }

            return $this->imports->name($this->model->get($property->type->key)->class).'::'.Naming::enumCase($default);
        }

        return var_export($default, true);
    }

    /**
     * The classes the items of a list have to be of, which the native type `array` does not say.
     *
     * @return list<string>
     */
    private function itemClasses(Type $type): array
    {
        $lists = array_filter($type instanceof UnionType ? $type->members : [$type], static fn (Type $member): bool => $member instanceof ListType);
        $list = array_values($lists)[0] ?? null;
        if (null === $list) {
            return [];
        }

        $classes = [];
        foreach ($list->item instanceof UnionType ? $list->item->members : [$list->item] as $member) {
            if (!$member instanceof ReferenceType && !$member instanceof ClassType) {
                return [];
            }
            $classes[] = $this->imports->name($member instanceof ClassType ? $member->class : $this->model->get($member->key)->class);
        }

        return $classes;
    }

    private function hydrateProperty(Definition $definition, Property $property, string $variable, string $context): string
    {
        $options = $definition->propertyOptions($property);
        $key = var_export($property->name, true);
        $raw = $variable.'['.$key.']';

        if ($this->tracksPresence($definition, $property)) {
            \assert(null !== $this->config->absent);
            [$class, $constant] = explode('::', $this->config->absent);

            return \sprintf('\array_key_exists(%s, %s) ? %s : %s::%s', $key, $variable, $raw, $this->imports->name($class), $constant);
        }

        if ($property->type instanceof AnyType && null === $options->hydrate) {
            return $property->required ? \sprintf('%s::any(%s, %s, %s)', $this->support(), $variable, $key, var_export($context, true)) : $raw.' ?? null';
        }

        $isRequired = $property->required && !$this->isNullable($property);
        $value = $isRequired ? $raw.' ?? null' : $raw;
        $hydrated = null === $options->hydrate
            ? $this->hydrateValue($property->type, $value, $property->name, $context, $this->phpName($definition, $property))
            : \sprintf('self::%s(%s)', $options->hydrate, $value);

        if ($property->type instanceof StringType && $this->config->isNonEmpty($definition->key.'.'.$property->name)) {
            $hydrated = str_replace('::string(', '::nonEmptyString(', $hydrated);
        }

        if ($isRequired) {
            return $hydrated;
        }

        if ($hydrated !== $value && $this->config->isLenient($definition->key.'.'.$property->name)) {
            $default = $this->defaultValue($definition, $property);
            $hydrated = \sprintf('%s::lenient(static fn (): %s => %s)', $this->support(), $this->types->native($property->type), $hydrated).('null' === $default ? '' : ' ?? '.$default);
        }

        return \sprintf('isset(%s) ? %s : %s', $raw, $hydrated, $this->defaultValue($definition, $property));
    }

    private function hydrateValue(Type $type, string $value, string $path, string $context, string $name): string
    {
        $arguments = \sprintf('%s, %s, %s', $value, var_export($path, true), var_export($context, true));
        $support = $this->support();

        if ($type instanceof ReferenceType && Kind::Enum === $this->model->get($type->key)->kind) {
            return \sprintf('%s::enum(%s::class, %s)', $support, $this->imports->name($this->model->get($type->key)->class), $arguments);
        }

        if ($type instanceof ReferenceType && Kind::Object === $this->model->get($type->key)->kind) {
            return \sprintf('%s::fromArray(%s::map(%s))', $this->imports->name($this->model->get($type->key)->class), $support, $arguments);
        }

        if ($type instanceof ClassType) {
            return \sprintf('%s::fromArray(%s::map(%s))', $this->imports->name($type->class), $support, $arguments);
        }

        if ($type instanceof ListType || $type instanceof MapType) {
            $items = \sprintf('%s::%s(%s)', $support, $type instanceof ListType ? 'list' : 'map', $arguments);
            $itemType = $type instanceof ListType ? $type->item : $type->value;
            $item = $this->hydrateValue($itemType, '$item', $path.'[]', $context, $name);

            return '$item' === $item ? $items : \sprintf('array_map(static fn (mixed $item): %s => %s, %s)', $this->types->native($itemType), $item, $items);
        }

        if ($type instanceof UnionType) {
            return $this->hydrateUnion($type, $value, $path, $context, $name);
        }

        if ($type instanceof ReferenceType) {
            $method = $this->unionMethod($this->model->objectsOf(new UnionType([$type])), $path, $context, $name);

            return \sprintf('self::%s(%s::map(%s))', $method, $support, $arguments);
        }

        return match (true) {
            $type instanceof StringType => \sprintf('%s::string(%s)', $support, $arguments),
            $type instanceof IntegerType => \sprintf('%s::int(%s)', $support, $arguments),
            $type instanceof NumberType => \sprintf('%s::float(%s)', $support, $arguments),
            $type instanceof BooleanType => \sprintf('%s::bool(%s)', $support, $arguments),
            default => $value,
        };
    }

    private function hydrateUnion(UnionType $union, string $value, string $path, string $context, string $name): string
    {
        $members = array_values(array_filter($union->members, static fn (Type $member): bool => !$member instanceof NullType));
        if (1 === \count($members)) {
            return $this->hydrateValue($members[0], $value, $path, $context, $name);
        }

        $objects = $this->model->objectsOf($union);
        $lists = array_values(array_filter($members, static fn (Type $member): bool => $member instanceof ListType));
        $arguments = \sprintf('%s, %s, %s', $value, var_export($path, true), var_export($context, true));

        $references = array_filter($members, static fn (Type $member): bool => $member instanceof ReferenceType);
        if ([] !== $objects && \count($references) + \count($lists) === \count($members)) {
            $method = $this->unionMethod($objects, $path, $context, $name);
            $object = \sprintf('self::%s(%s::map(%s))', $method, $this->support(), $arguments);

            if ([] === $lists) {
                return $object;
            }

            // only reachable for a value that is set, so it can be read without a fallback
            $raw = str_replace(' ?? null', '', $value);

            return \sprintf('%s::isList(%s) ? %s : %s', $this->support(), $value, $this->hydrateValue($lists[0], $raw, $path, $context, $name), $object);
        }

        $scalars = array_filter($members, static fn (Type $member): bool => $member instanceof StringType || $member instanceof IntegerType);
        if (2 === \count($members) && \count($scalars) === \count($members)) {
            return \sprintf('%s::stringOrInt(%s)', $this->support(), $arguments);
        }

        // PHP checks a mix of types itself where it is native, and only the doc block knows it within an array
        return $value;
    }

    /**
     * @param list<Definition> $objects
     */
    private function unionMethod(array $objects, string $path, string $context, string $name): string
    {
        $method = 'hydrate'.ucfirst($name);

        $arms = [];
        $default = \sprintf('throw new %s(%s)', $this->imports->name($this->config->exception), var_export(\sprintf('Invalid "%s" in %s: it is none of %s.', $path, $context, implode(', ', array_map(static fn (Definition $object): string => $object->shortName(), $objects))), true));

        foreach ($this->discriminate($objects, $path) as $condition => $object) {
            $hydrated = $this->imports->name($object->class).'::fromArray($data)';
            if ('true' === $condition) {
                // requires nothing the others don't, so it takes whatever is left
                $default = $hydrated;
            } else {
                $arms[] = \sprintf('    %s => %s,', $condition, $hydrated);
            }
        }

        $this->unionMethods[$method] = new Method(
            \sprintf('private static function %s(array $data): %s', $method, implode('|', array_map(fn (Definition $object): string => $this->imports->name($object->class), $objects))),
            \sprintf("return match (true) {\n%s\n    default => %s,\n};", implode("\n", $arms), $default),
            tags: ['@param array<string, mixed> $data'],
        );

        return $method;
    }

    /**
     * Finds the condition each member of a union is recognized by: a constant that differs between all of them
     * (`"type": "text"`), or else everything a member requires that not all of the others require too. The member
     * that requires the most goes first, as its values can fit the others as well.
     *
     * @param list<Definition> $objects
     *
     * @return array<string, Definition>
     */
    private function discriminate(array $objects, string $path): array
    {
        $requirements = [];
        foreach ($objects as $object) {
            $requirements[$object->key] = $this->requirements($object);
        }

        foreach (array_keys(reset($requirements) ?: []) as $name) {
            $column = array_column($requirements, $name);
            if (\count($column) === \count($objects) && \count(array_unique($column)) === \count($objects) && [] === preg_grep('/^\\\\|::/', $column)) {
                return array_combine($column, $objects);
            }
        }

        $shared = array_intersect_assoc(...array_values($requirements));
        $conditions = [];
        foreach ($objects as $object) {
            $own = array_values(array_diff_assoc($requirements[$object->key], $shared));
            $twins = array_filter($objects, static fn (Definition $other): bool => $other !== $object && $requirements[$other->key] === $requirements[$object->key]);

            // the same requirements: an optional property none of the others has is the last chance
            $names = array_keys(array_diff_key($object->properties(), ...array_values(array_map(static fn (Definition $other): array => $other->properties(), $twins))));
            if ([] !== $twins && [] !== $names) {
                $hints = array_map(fn (string $name): string => $this->hasPath([$name]), $names);
                $own[] = 1 === \count($hints) ? $hints[0] : '('.implode(' || ', $hints).')';
            }

            $condition = [] === $own ? 'true' : implode(' && ', $own);
            if (isset($conditions[$condition])) {
                throw new ConfigurationException(\sprintf('Nothing tells "%s" and "%s" apart, which "%s" can be. Configure "hydrate" for the property.', $conditions[$condition][1]->key, $object->key, $path));
            }
            $conditions[$condition] = [\count($own), $object];
        }

        uasort($conditions, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(static fn (array $condition): Definition => $condition[1], $conditions);
    }

    /**
     * The conditions data has to meet for an object, by the path of the property.
     *
     * @param list<string> $path
     *
     * @return array<string, string>
     */
    private function requirements(Definition $object, array $path = []): array
    {
        $requirements = [];
        foreach ($object->properties() as $property) {
            if (!$property->required) {
                continue;
            }

            $propertyPath = [...$path, $property->name];
            $key = implode('.', $propertyPath);
            $definition = $property->type instanceof ReferenceType ? $this->model->get($property->type->key) : null;

            if ($property->type instanceof LiteralType && [] === $path) {
                $requirements[$key] = \sprintf('%s === ($data[%s] ?? null)', var_export($property->type->value, true), var_export($property->name, true));
            } elseif ($definition?->type instanceof EnumType && [] === $path) {
                $requirements[$key] = \sprintf('\in_array($data[%s] ?? null, [%s], true)', var_export($property->name, true), implode(', ', array_map(static fn (string|int $value): string => var_export($value, true), $definition->type->values)));
            } else {
                $requirements[$key] = $this->hasPath($propertyPath);
            }

            if ([] === $path && Kind::Object === $definition?->kind) {
                $requirements += $this->requirements($definition, $propertyPath);
            }
        }

        return $requirements;
    }

    /**
     * @param list<string> $path
     */
    private function hasPath(array $path): string
    {
        return 1 === \count($path)
            ? \sprintf('isset($data[%s])', var_export($path[0], true))
            : \sprintf('%s::has($data, %s)', $this->support(), implode(', ', array_map(static fn (string $name): string => var_export($name, true), $path)));
    }

    private function addUnionMethods(ClassCode $code): void
    {
        foreach ($this->unionMethods as $name => $method) {
            $code->methods[$name] = $method;
        }
    }

    private function serializeValue(Type $type, string $value): string
    {
        if ($type instanceof ReferenceType && Kind::Enum === $this->model->get($type->key)->kind) {
            return $value.'->value';
        }

        if ($type instanceof ListType) {
            $item = $this->serializeValue($type->item, '$item');

            return '$item' === $item
                ? \sprintf('array_values(%s)', $value)
                : \sprintf('array_map(static fn (%s $item): mixed => %s, array_values(%s))', $this->types->native($type->item), $item, $value);
        }

        if ($type instanceof MapType) {
            $item = $this->serializeValue($type->value, '$item');

            return \sprintf('%s::object(%s)', $this->support(), '$item' === $item
                ? $value
                : \sprintf('array_map(static fn (%s $item): mixed => %s, %s)', $this->types->native($type->value), $item, $value));
        }

        if ($type instanceof UnionType) {
            $lists = array_values(array_filter($type->members, static fn (Type $member): bool => $member instanceof ListType));
            $maps = array_filter($type->members, static fn (Type $member): bool => $member instanceof MapType);

            if ([] !== $lists && [] === $maps) {
                return \sprintf('\is_array(%s) ? %s : %1$s', $value, $this->serializeValue($lists[0], $value));
            }

            $others = array_values(array_filter($type->members, static fn (Type $member): bool => !$member instanceof NullType));
            if (1 === \count($others)) {
                return $this->serializeValue($others[0], $value);
            }
        }

        return $value;
    }

    private function serializedType(Type $type): string
    {
        return match (true) {
            $type instanceof ReferenceType && Kind::Enum === $this->model->get($type->key)->kind => \is_int($this->enumValues($type)[0]) ? 'int' : 'string',
            $type instanceof ListType => 'list<'.$this->serializedType($type->item).'>',
            $type instanceof MapType => 'array<string, '.$this->serializedType($type->value).'>|\stdClass',
            $type instanceof UnionType => implode('|', array_unique(array_map($this->serializedType(...), $type->members))),
            default => $this->types->doc($type),
        };
    }

    /**
     * @return non-empty-list<string|int>
     */
    private function enumValues(ReferenceType $type): array
    {
        $enum = $this->model->get($type->key)->type;
        \assert($enum instanceof EnumType);

        return $enum->values;
    }

    /**
     * @return list<Property>
     */
    private function literals(Definition $definition): array
    {
        return array_values(array_filter($definition->properties(), static fn (Property $property): bool => $property->type instanceof LiteralType));
    }

    private function isAlwaysSerialized(Definition $definition, Property $property): bool
    {
        $options = $definition->propertyOptions($property);

        return $property->required || null !== $options->default && !$options->omitDefault;
    }

    private function isNullable(Property $property, ?Definition $definition = null): bool
    {
        if ($property->type instanceof NullType || $property->type instanceof UnionType && [] !== array_filter($property->type->members, static fn (Type $member): bool => $member instanceof NullType)) {
            return true;
        }

        return null !== $definition && !$property->required && null === $definition->propertyOptions($property)->default;
    }

    /**
     * Whether "not given" and `null` are different values of a property.
     */
    private function tracksPresence(Definition $definition, Property $property): bool
    {
        return null !== $this->config->absent && $property->type instanceof AnyType && !$property->required && null === $definition->propertyOptions($property)->default;
    }

    private function support(): string
    {
        return $this->imports->name($this->config->namespace.'\\'.$this->config->support);
    }

    private static function shapeKey(string $name): string
    {
        return 1 === preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) ? $name : var_export($name, true);
    }
}
