<?php

namespace Hertel\JsonSchemaToPhp\Schema;

/**
 * Rewrites the spellings of the JSON Schema drafts into one, so the later phases only know that one.
 *
 * @internal
 */
final class Normalizer
{
    public function normalize(Document $document): Document
    {
        return $document->withDefinitions(array_map($this->normalizeSchema(...), $document->definitions));
    }

    private function normalizeSchema(mixed $schema): mixed
    {
        // the empty schema admits every value, like `true`
        if ([] === $schema) {
            return true;
        }

        if (!\is_array($schema)) {
            return $schema;
        }

        $schema = $this->composeReference($schema);
        $schema = $this->normalizeRequired($schema);

        if (isset($schema['extends'])) {
            $extends = \is_array($schema['extends']) && array_is_list($schema['extends']) ? $schema['extends'] : [$schema['extends']];
            $schema['allOf'] = [...$schema['allOf'] ?? [], ...$extends];
            unset($schema['extends']);
        }

        // draft 2020-12 renamed the tuple form of "items" to "prefixItems", and "additionalItems" to "items"
        if (isset($schema['items']) && \is_array($schema['items']) && [] !== $schema['items'] && array_is_list($schema['items'])) {
            $schema['prefixItems'] = $schema['items'];
            $schema['items'] = $schema['additionalItems'] ?? true;
        }
        unset($schema['additionalItems']);

        if (\array_key_exists('unevaluatedProperties', $schema)) {
            $schema['additionalProperties'] ??= $schema['unevaluatedProperties'];
            unset($schema['unevaluatedProperties']);
        }

        if (\is_array($schema['type'] ?? null) && 1 === \count($schema['type'])) {
            $schema['type'] = $schema['type'][0];
        }

        if (isset($schema['enum']) && 1 === \count($schema['enum'])) {
            $schema['const'] = array_values($schema['enum'])[0];
            unset($schema['enum']);
        }

        $schema = $this->normalizeNullable($schema);

        return Keywords::map($schema, $this->normalizeSchema(...));
    }

    /**
     * Before draft 2019-09 the siblings of a `$ref` were ignored, now they apply along with it. The ones that
     * add to the referenced schema make it an `allOf`, the others describe whatever holds the reference.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function composeReference(array $schema): array
    {
        if (!isset($schema['$ref'])) {
            return $schema;
        }

        if ([] === array_intersect(Keywords::EXTENDING, array_keys($schema))) {
            return $schema;
        }

        $schema['allOf'] = [...$schema['allOf'] ?? [], ['$ref' => $schema['$ref']]];
        unset($schema['$ref']);

        return $schema;
    }

    /**
     * Draft 3 flags the property itself with `required: true` instead of listing its name.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function normalizeRequired(array $schema): array
    {
        if (\is_bool($schema['required'] ?? null)) {
            unset($schema['required']);
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (\is_array($property) && true === ($property['required'] ?? null)) {
                $schema['required'] = array_values(array_unique([...$schema['required'] ?? [], (string) $name]));
            }
        }

        return $schema;
    }

    /**
     * OpenAPI 3.0 has `nullable` in place of the type `null`.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function normalizeNullable(array $schema): array
    {
        $nullable = $schema['nullable'] ?? false;
        unset($schema['nullable']);

        if (true !== $nullable) {
            return $schema;
        }

        $annotations = array_intersect_key($schema, ['description' => 1, 'title' => 1, 'deprecated' => 1, 'default' => 1]);

        return [...$annotations, 'anyOf' => [array_diff_key($schema, $annotations), ['type' => 'null']]];
    }
}
