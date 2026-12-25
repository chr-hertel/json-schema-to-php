<?php

namespace Hertel\JsonSchemaToPhp\Schema;

/**
 * The JSON Schema keywords the generator tells apart. A keyword that is not listed is left alone.
 *
 * @internal
 */
final class Keywords
{
    public const SCHEMA = 'schema';
    public const SCHEMA_LIST = 'list';
    public const SCHEMA_MAP = 'map';

    /**
     * Keywords whose value is, or contains, schemas.
     */
    public const SUBSCHEMAS = [
        'anyOf' => self::SCHEMA_LIST,
        'allOf' => self::SCHEMA_LIST,
        'oneOf' => self::SCHEMA_LIST,
        'properties' => self::SCHEMA_MAP,
        'patternProperties' => self::SCHEMA_MAP,
        'additionalProperties' => self::SCHEMA,
        'unevaluatedProperties' => self::SCHEMA,
        'items' => self::SCHEMA,
        'prefixItems' => self::SCHEMA_LIST,
        'additionalItems' => self::SCHEMA,
        'dependentSchemas' => self::SCHEMA_MAP,
        'definitions' => self::SCHEMA_MAP,
        '$defs' => self::SCHEMA_MAP,
        'not' => self::SCHEMA,
        'if' => self::SCHEMA,
        'then' => self::SCHEMA,
        'else' => self::SCHEMA,
        'extends' => self::SCHEMA,
    ];

    /**
     * Keywords that extend a referenced schema when they sit next to a `$ref`; any other one only describes the reference.
     */
    public const EXTENDING = ['anyOf', 'allOf', 'oneOf', 'properties', 'patternProperties', 'required', 'extends'];

    private function __construct()
    {
    }

    /**
     * Applies a callback to every direct subschema. Data that only looks like a schema (`default`, `enum`) is not visited.
     *
     * @param array<string, mixed>   $schema
     * @param callable(mixed): mixed $callback
     *
     * @return array<string, mixed>
     */
    public static function map(array $schema, callable $callback): array
    {
        foreach (self::SUBSCHEMAS as $keyword => $holds) {
            if (!\array_key_exists($keyword, $schema)) {
                continue;
            }

            $value = $schema[$keyword];
            $isList = \is_array($value) && [] !== $value && array_is_list($value);

            // "items" and "extends" hold one schema or a list of them
            if (self::SCHEMA === $holds && !$isList) {
                $schema[$keyword] = $callback($value);
            } elseif (\is_array($value)) {
                $schema[$keyword] = array_map($callback, $value);
            }
        }

        return $schema;
    }
}
