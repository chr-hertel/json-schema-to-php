<?php

namespace Hertel\JsonSchemaToPhp\Model;

use Hertel\JsonSchemaToPhp\Ast\AnyType;
use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\IntegerType;
use Hertel\JsonSchemaToPhp\Ast\ListType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\MapType;
use Hertel\JsonSchemaToPhp\Ast\NeverType;
use Hertel\JsonSchemaToPhp\Ast\NumberType;
use Hertel\JsonSchemaToPhp\Ast\StringType;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;

/**
 * Builds the simplest type that admits what the members of a union admit.
 *
 * @internal
 */
final class TypeOptimizer
{
    private function __construct()
    {
    }

    /**
     * @param list<Type> $members
     */
    public static function union(array $members): Type
    {
        $flat = [];
        foreach ($members as $member) {
            // A | (B | C) is A | B | C
            array_push($flat, ...$member instanceof UnionType ? $member->members : [$member]);
        }

        // a union with a type that admits everything admits everything, one that admits nothing adds nothing
        if ([] !== array_filter($flat, static fn (Type $type): bool => $type instanceof AnyType)) {
            return new AnyType();
        }
        $flat = array_values(array_filter($flat, static fn (Type $type): bool => !$type instanceof NeverType));

        $flat = self::mergeStrings($flat);

        if (self::has($flat, NumberType::class)) {
            $flat = array_filter($flat, static fn (Type $type): bool => !$type instanceof IntegerType);
        }

        $flat = self::mergeCollections(self::unique($flat));

        return match (\count($flat)) {
            0 => new NeverType(),
            1 => $flat[0],
            default => new UnionType($flat),
        };
    }

    /**
     * Literals and enums of strings become one enum, or disappear next to `string`.
     *
     * @param list<Type> $types
     *
     * @return list<Type>
     */
    private static function mergeStrings(array $types): array
    {
        $values = [];
        $rest = [];
        foreach ($types as $type) {
            if ($type instanceof LiteralType && \is_string($type->value)) {
                $values[] = $type->value;
            } elseif ($type instanceof EnumType && \is_string($type->values[0])) {
                array_push($values, ...$type->values);
            } else {
                $rest[] = $type;
            }
        }

        if ([] === $values || self::has($rest, StringType::class)) {
            return $rest;
        }

        $values = array_values(array_unique($values));

        /* @var non-empty-list<string> $values */
        return [1 === \count($values) ? new LiteralType($values[0]) : new EnumType($values), ...$rest];
    }

    /**
     * PHP has one type for arrays, so a union holds at most one list and one map.
     *
     * @param list<Type> $types
     *
     * @return list<Type>
     */
    private static function mergeCollections(array $types): array
    {
        $lists = array_values(array_filter($types, static fn (Type $type): bool => $type instanceof ListType));
        $maps = array_values(array_filter($types, static fn (Type $type): bool => $type instanceof MapType));

        if (\count($lists) < 2 && \count($maps) < 2) {
            return $types;
        }

        $types = array_values(array_filter($types, static fn (Type $type): bool => !$type instanceof ListType && !$type instanceof MapType));
        if ([] !== $lists) {
            $types[] = new ListType(self::union(array_map(static fn (ListType $type): Type => $type->item, $lists)));
        }
        if ([] !== $maps) {
            $types[] = new MapType(self::union(array_map(static fn (MapType $type): Type => $type->value, $maps)));
        }

        return $types;
    }

    /**
     * @param array<Type> $types
     *
     * @return list<Type>
     */
    private static function unique(array $types): array
    {
        $unique = [];
        foreach ($types as $type) {
            // `==` would take the literals 1 and "1" for the same
            $unique[serialize($type)] ??= $type;
        }

        return array_values($unique);
    }

    /**
     * @param array<Type>        $types
     * @param class-string<Type> $class
     */
    private static function has(array $types, string $class): bool
    {
        return [] !== array_filter($types, static fn (Type $type): bool => $type instanceof $class);
    }
}
