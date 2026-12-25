<?php

namespace Hertel\JsonSchemaToPhp\Schema;

/**
 * Merges the revisions of a schema into one that describes the values of all of them.
 *
 * Going from the oldest revision to the newest, nothing is ever taken away: a definition or property that a later
 * revision drops stays, one that a later revision adds comes last, and a property is required only if every revision
 * that has the definition requires it. The merged schema of a longer list of revisions therefore only ever adds
 * optional properties at the end, as long as a revision doesn't change what it already had.
 *
 * If it does, the newest one decides, but a revision that is not released yet only adds: what released revisions have
 * keeps its type, and stays required.
 */
final class Merger
{
    /** Annotation that lists the revisions a definition or property occurs in. */
    public const REVISIONS = 'x-revisions';

    public function __construct(
        private readonly ?string $unreleased = null,
    ) {
    }

    /**
     * @param non-empty-list<Document> $documents normalized documents, from the oldest revision to the newest
     */
    public function merge(array $documents): Document
    {
        if (1 === \count($documents)) {
            return $documents[0];
        }

        $merged = [];
        foreach ($documents as $document) {
            foreach ($document->definitions as $name => $schema) {
                $schema = $this->annotate($schema, $document->revision);
                $merged[$name] = match (true) {
                    !isset($merged[$name]) => $schema,
                    $document->revision === $this->unreleased => $this->addSchema($merged[$name], $schema),
                    default => $this->mergeSchema($merged[$name], $schema),
                };
            }
        }

        return new Document($merged);
    }

    /**
     * Merges schemas that describe the same value, the later ones taking precedence.
     */
    public function mergeSchema(mixed $older, mixed $newer): mixed
    {
        if (!\is_array($older) || !\is_array($newer)) {
            return $newer;
        }

        $merged = $newer;

        if (isset($older[self::REVISIONS]) || isset($newer[self::REVISIONS])) {
            $merged[self::REVISIONS] = array_values(array_unique([...$older[self::REVISIONS] ?? [], ...$newer[self::REVISIONS] ?? []]));
        }

        if (isset($older['properties'], $newer['properties'])) {
            $merged['properties'] = $older['properties'];
            foreach ($newer['properties'] as $name => $property) {
                $merged['properties'][$name] = isset($older['properties'][$name]) ? $this->mergeSchema($older['properties'][$name], $property) : $property;
            }

            return $this->withRequired($merged, array_intersect($older['required'] ?? [], $newer['required'] ?? []));
        }

        // a revision that dropped the last property of an object, or did not have any yet
        if (isset($older['properties']) && 'object' === ($newer['type'] ?? null) && !\is_array($newer['additionalProperties'] ?? null)) {
            $merged['properties'] = $older['properties'];

            return $this->withRequired($merged, []);
        }

        if (isset($newer['properties']) && 'object' === ($older['type'] ?? null)) {
            return $this->withRequired($merged, []);
        }

        $olderValues = $this->values($older);
        $newerValues = $this->values($newer);
        if (null !== $olderValues && null !== $newerValues && $olderValues !== $newerValues) {
            unset($merged['const']);
            $merged['enum'] = array_values(array_unique([...$olderValues, ...$newerValues], \SORT_REGULAR));

            return $merged;
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($older[$keyword], $newer[$keyword])) {
                $merged[$keyword] = $newer[$keyword];
                foreach ($older[$keyword] as $member) {
                    if (!\in_array($this->shape($member), array_map($this->shape(...), $merged[$keyword]), true)) {
                        $merged[$keyword][] = $member;
                    }
                }
            }
        }

        if (isset($older['items'], $newer['items'])) {
            $merged['items'] = $this->mergeSchema($older['items'], $newer['items']);
        }

        return $merged;
    }

    /**
     * Adds to a schema what another one has on top, without changing what is there.
     *
     * @param bool $isDefinition whether a new member of a union is a new class for it, and not a new type of a property
     */
    private function addSchema(mixed $schema, mixed $addition, bool $isDefinition = true): mixed
    {
        if (!\is_array($schema) || !\is_array($addition)) {
            return $schema;
        }

        $merged = [...$schema, ...array_intersect_key($addition, ['description' => 1, 'title' => 1, 'deprecated' => 1])];
        if (isset($schema[self::REVISIONS]) || isset($addition[self::REVISIONS])) {
            $merged[self::REVISIONS] = array_values(array_unique([...$schema[self::REVISIONS] ?? [], ...$addition[self::REVISIONS] ?? []]));
        }

        if (isset($schema['properties'], $addition['properties'])) {
            foreach ($addition['properties'] as $name => $property) {
                $merged['properties'][$name] = isset($schema['properties'][$name]) ? $this->addSchema($schema['properties'][$name], $property, false) : $property;
            }

            return $merged;
        }

        $values = $this->values($schema);
        $added = $this->values($addition);
        if (null !== $values && null !== $added && isset($schema['enum'])) {
            $merged['enum'] = array_values(array_unique([...$values, ...$added], \SORT_REGULAR));
        }

        foreach ($isDefinition ? ['anyOf', 'oneOf'] : [] as $keyword) {
            foreach (isset($schema[$keyword]) ? $addition[$keyword] ?? [] : [] as $member) {
                if (!\in_array($this->shape($member), array_map($this->shape(...), $merged[$keyword]), true)) {
                    $merged[$keyword][] = $member;
                }
            }
        }

        if (isset($schema['items'], $addition['items'])) {
            $merged['items'] = $this->addSchema($schema['items'], $addition['items'], false);
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string>        $required
     *
     * @return array<string, mixed>
     */
    private function withRequired(array $schema, array $required): array
    {
        unset($schema['required']);

        return [] === $required ? $schema : [...$schema, 'required' => array_values($required)];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<mixed>|null
     */
    private function values(array $schema): ?array
    {
        if (\array_key_exists('const', $schema)) {
            return [$schema['const']];
        }

        return isset($schema['enum']) ? array_values($schema['enum']) : null;
    }

    private function annotate(mixed $schema, string $revision): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        $schema[self::REVISIONS] = [$revision];

        return $this->annotateProperties($schema, $revision);
    }

    private function annotateProperties(mixed $schema, string $revision): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        $schema = Keywords::map($schema, fn (mixed $subSchema): mixed => $this->annotateProperties($subSchema, $revision));

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $schema['properties'][$name] = \is_array($property) ? [...$property, self::REVISIONS => [$revision]] : [self::REVISIONS => [$revision]];
        }

        return $schema;
    }

    /**
     * What a schema admits, leaving out what merely describes it.
     */
    private function shape(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        unset($schema['description'], $schema['title'], $schema[self::REVISIONS]);
        ksort($schema);

        return Keywords::map($schema, $this->shape(...));
    }
}
