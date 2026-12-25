<?php

namespace Hertel\JsonSchemaToPhp\Generator;

/**
 * @internal
 */
final class Naming
{
    private function __construct()
    {
    }

    public static function property(string $name): string
    {
        $camel = lcfirst(implode('', array_map(ucfirst(...), self::words($name))));

        return '' === $camel || 'this' === $camel || ctype_digit($camel[0]) ? '_'.$camel : $camel;
    }

    public static function enumCase(string|int $value): string
    {
        if (\is_int($value)) {
            return ($value < 0 ? 'Minus' : 'Value').abs($value);
        }

        $case = implode('', array_map(static fn (string $word): string => ucfirst(strtoupper($word) === $word ? strtolower($word) : $word), self::words($value)));

        return match (true) {
            '' === $case => 'Empty',
            ctype_digit($case[0]) => 'V'.$case,
            // the only name an enum case must not have
            'class' === strtolower($case) => 'Class_',
            default => $case,
        };
    }

    public static function constant(string $name): string
    {
        return strtoupper((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', self::property($name)));
    }

    /**
     * @return list<string>
     */
    private static function words(string $name): array
    {
        return preg_split('/[^a-zA-Z0-9]+/', $name, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
