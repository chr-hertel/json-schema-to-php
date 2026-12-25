<?php

namespace Hertel\JsonSchemaToPhp\Generator;

use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Model\Definition;

/**
 * Derives doc tags from what the schema and its revisions say about a definition.
 *
 * @internal
 */
final class Annotator
{
    /**
     * @param list<string> $revisions from the oldest to the newest
     */
    public function __construct(
        public readonly DocBlock $docBlock,
        private readonly Config $config,
        private readonly array $revisions,
    ) {
    }

    /**
     * The doc block of a class, enum or interface.
     *
     * @param list<string> $tags
     */
    public function describe(Definition $definition, array $tags = []): string
    {
        return $this->annotate(
            [$definition->description, $this->config->note],
            $definition->revisions,
            $this->revisions,
            $definition->deprecated ? $definition->options->deprecated ?? '' : $definition->options->deprecated,
            $definition->options->internal ? ['@internal', ...$tags] : $tags,
        );
    }

    /**
     * The doc block of a property.
     *
     * @param list<string> $tags
     */
    public function describeProperty(Definition $definition, Property $property, array $tags): string
    {
        $deprecated = $definition->propertyOptions($property)->deprecated;

        return $this->annotate(
            [$property->description],
            $property->revisions,
            [] === $definition->revisions ? $this->revisions : $definition->revisions,
            $property->deprecated ? $deprecated ?? '' : $deprecated,
            $tags,
        );
    }

    /**
     * @param list<string> $paragraphs
     * @param list<string> $revisions  the ones that have the element
     * @param list<string> $all        the ones that could have it
     * @param list<string> $tags
     */
    private function annotate(array $paragraphs, array $revisions, array $all, ?string $deprecated, array $tags = []): string
    {
        if ([$this->config->unreleased] === $revisions && 1 < \count($this->revisions)) {
            $tags[] = \sprintf('@experimental only part of the unreleased %s "%s"', $this->config->revisionName, $this->config->unreleased);
        } else {
            $paragraphs[] = $this->availability($revisions, $all);
        }

        if (null !== $deprecated) {
            $tags[] = trim('@deprecated '.$deprecated);
        }

        return $this->docBlock->render(implode("\n\n", array_filter($paragraphs, static fn (string $paragraph): bool => '' !== $paragraph)), $tags);
    }

    /**
     * @param list<string> $revisions
     * @param list<string> $all
     */
    private function availability(array $revisions, array $all): string
    {
        if ([] === $revisions || [] === $all) {
            return '';
        }

        $first = $revisions[0];
        $last = $revisions[\count($revisions) - 1];
        $isFirst = $first === $all[0];
        $isLast = $last === $all[\count($all) - 1];

        return match (true) {
            $isFirst && $isLast => '',
            $isFirst => \sprintf('Last part of %s %s.', $this->config->revisionName, $last),
            $isLast => \sprintf('Since %s %s.', $this->config->revisionName, $first),
            default => \sprintf('Only part of %s %s.', $this->config->revisionName, $first === $last ? $first : $first.' to '.$last),
        };
    }
}
