<?php

namespace Hertel\JsonSchemaToPhp\Schema;

use Hertel\JsonSchemaToPhp\Exception\InvalidSchemaException;

/**
 * Refuses schemas the later phases would silently misread.
 *
 * @internal
 */
final class Validator
{
    public function validate(Document $document): void
    {
        $errors = [];
        foreach ($document->definitions as $name => $schema) {
            $this->check($schema, (string) $name, $errors);
        }

        if ([] !== $errors) {
            throw new InvalidSchemaException("Invalid schema:\n - ".implode("\n - ", $errors));
        }
    }

    /**
     * @param list<string> $errors
     */
    private function check(mixed $schema, string $path, array &$errors): void
    {
        if (\is_bool($schema)) {
            return;
        }

        if (!\is_array($schema)) {
            $errors[] = \sprintf('%s: a schema must be an object or a boolean, got %s', $path, get_debug_type($schema));

            return;
        }

        foreach (['properties', 'patternProperties', 'enum', 'anyOf', 'oneOf', 'allOf', 'prefixItems'] as $keyword) {
            if (\array_key_exists($keyword, $schema) && !\is_array($schema[$keyword])) {
                $errors[] = \sprintf('%s: "%s" must not be %s', $path, $keyword, get_debug_type($schema[$keyword]));

                return;
            }
        }

        if (isset($schema['enum']) && [] === $schema['enum']) {
            $errors[] = \sprintf('%s: "enum" must not be empty', $path);
        }

        if (isset($schema['deprecated']) && !\is_bool($schema['deprecated'])) {
            $errors[] = \sprintf('%s: "deprecated" must be a boolean', $path);
        }

        if (\is_int($schema['minItems'] ?? null) && \is_int($schema['maxItems'] ?? null) && $schema['minItems'] > $schema['maxItems']) {
            $errors[] = \sprintf('%s: "minItems" must not exceed "maxItems"', $path);
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $this->check($property, $path.'.'.$name, $errors);
        }

        unset($schema['properties']);
        Keywords::map($schema, function (mixed $subSchema) use ($path, &$errors): mixed {
            $this->check($subSchema, $path, $errors);

            return $subSchema;
        });
    }
}
