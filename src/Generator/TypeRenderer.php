<?php

namespace Hertel\JsonSchemaToPhp\Generator;

use Hertel\JsonSchemaToPhp\Ast\AnyType;
use Hertel\JsonSchemaToPhp\Ast\BooleanType;
use Hertel\JsonSchemaToPhp\Ast\ClassType;
use Hertel\JsonSchemaToPhp\Ast\IntegerType;
use Hertel\JsonSchemaToPhp\Ast\ListType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\MapType;
use Hertel\JsonSchemaToPhp\Ast\NeverType;
use Hertel\JsonSchemaToPhp\Ast\NullType;
use Hertel\JsonSchemaToPhp\Ast\NumberType;
use Hertel\JsonSchemaToPhp\Ast\ReferenceType;
use Hertel\JsonSchemaToPhp\Ast\StringType;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Model\Model;

/**
 * Writes a type as a native PHP type, or as the more precise type of a doc block.
 *
 * @internal
 */
final class TypeRenderer
{
    /**
     * @param \Closure(string): string $className the name to write for a class
     */
    public function __construct(
        private readonly Model $model,
        private readonly \Closure $className,
    ) {
    }

    public function native(Type $type, bool $nullable = false): string
    {
        $names = [];
        foreach ($type instanceof UnionType ? $type->members : [$type] as $member) {
            $names[] = match (true) {
                $member instanceof ListType, $member instanceof MapType => 'array',
                default => $this->name($member),
            };
        }

        return $this->combine($names, $nullable);
    }

    public function doc(Type $type, bool $nullable = false): string
    {
        $names = [];
        foreach ($type instanceof UnionType ? $type->members : [$type] as $member) {
            $names[] = match (true) {
                $member instanceof ListType => 'list<'.$this->doc($member->item).'>',
                $member instanceof MapType => 'array<string, '.$this->doc($member->value).'>',
                default => $this->name($member),
            };
        }

        return $this->combine($names, $nullable);
    }

    private function name(Type $type): string
    {
        return match (true) {
            $type instanceof AnyType => 'mixed',
            $type instanceof NullType => 'null',
            $type instanceof BooleanType => 'bool',
            $type instanceof IntegerType => 'int',
            $type instanceof NumberType => 'float',
            $type instanceof StringType => 'string',
            $type instanceof LiteralType => get_debug_type($type->value),
            $type instanceof ReferenceType => ($this->className)($this->model->get($type->key)->class),
            $type instanceof ClassType => ($this->className)($type->class),
            $type instanceof NeverType => throw new ConfigurationException('No value can fit a schema that is `false`; exclude the property.'),
            default => throw new \LogicException(\sprintf('Unexpected type "%s".', $type::class)),
        };
    }

    /**
     * @param list<string> $names
     */
    private function combine(array $names, bool $nullable): string
    {
        $names = array_values(array_unique($names));

        if (\in_array('mixed', $names, true)) {
            return 'mixed';
        }

        $withoutNull = array_values(array_diff($names, ['null']));
        if (!$nullable && \count($withoutNull) === \count($names)) {
            return implode('|', $names);
        }

        return 1 === \count($withoutNull) && !str_contains($withoutNull[0], '<') ? '?'.$withoutNull[0] : implode('|', [...$withoutNull, 'null']);
    }
}
