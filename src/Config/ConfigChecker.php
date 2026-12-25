<?php

namespace Hertel\JsonSchemaToPhp\Config;

use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Model\Definition;
use Hertel\JsonSchemaToPhp\Model\Model;
use Hertel\JsonSchemaToPhp\Schema\Document;

/**
 * Finds entries of the config that match nothing, e.g. because the schema renamed a definition. Such a class would lose
 * its name, its order or its behavior without anybody noticing.
 *
 * @internal
 */
final class ConfigChecker
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * @param array<string, true> $names the names of definitions before they were renamed and transformed
     */
    public function check(Model $model, Document $document, array $names): void
    {
        $paths = $names + array_fill_keys(array_keys($model->definitions), true);
        foreach ($document->definitions as $name => $schema) {
            $paths[$name] = true;
            foreach (\is_array($schema) ? array_keys($schema['properties'] ?? []) : [] as $property) {
                $paths[$name.'.'.$property] = true;
            }
        }
        foreach ($model->definitions as $key => $definition) {
            $paths += array_fill_keys(array_map(static fn (string|int $name): string => $key.'.'.$name, array_keys($definition->properties())), true);
        }
        $paths = array_map(strval(...), array_keys($paths));

        $unused = [];
        foreach ([
            'namespaces' => array_keys($this->config->namespaces),
            'exclude' => $this->config->exclude,
            'inlined' => $this->config->inlined,
            'opaque' => $this->config->opaque,
            'external' => array_keys($this->config->external),
            'nonEmpty' => $this->config->nonEmpty,
            'lenient' => $this->config->lenient,
            'final' => $this->config->final ?? [],
            'renames' => array_keys($this->config->renames),
            'classes' => array_keys($this->config->classes),
        ] as $option => $patterns) {
            foreach ($patterns as $pattern) {
                if (!$this->matchesAny($pattern, 'classes' === $option ? array_map(strval(...), array_keys($model->definitions)) : $paths)) {
                    $unused[] = \sprintf('%s: "%s"', $option, $pattern);
                }
            }
        }

        foreach ($model->definitions as $key => $definition) {
            if (isset($this->config->classes[$key])) {
                array_push($unused, ...$this->unknownMembers($definition));
            }
        }

        if ([] !== $unused) {
            throw new ConfigurationException(\sprintf("These entries of the config match nothing in the schema. Remove them, or use the current name:\n%s", implode("\n", $unused)));
        }
    }

    /**
     * @return list<string>
     */
    private function unknownMembers(Definition $definition): array
    {
        $members = $definition->type instanceof EnumType ? $definition->type->values : array_map(strval(...), array_keys($definition->properties()));

        $unknown = [];
        foreach (['order' => $definition->options->order, 'properties' => array_keys($definition->options->properties)] as $option => $names) {
            foreach (array_diff($names, $members) as $name) {
                $unknown[] = \sprintf('classes: "%s", %s: "%s"', $definition->key, $option, $name);
            }
        }

        return $unknown;
    }

    /**
     * @param list<string> $paths
     */
    private function matchesAny(string $pattern, array $paths): bool
    {
        return \in_array($pattern, $paths, true) || str_contains($pattern, '*') && [] !== preg_grep('/^'.str_replace('\*', '[^.]*', preg_quote($pattern, '/')).'$/', $paths);
    }
}
