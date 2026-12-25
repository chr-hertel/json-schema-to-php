<?php

namespace Hertel\JsonSchemaToPhp\Diff;

use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Ast\LiteralType;
use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Ast\Type;
use Hertel\JsonSchemaToPhp\Ast\UnionType;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Generator\Annotator;
use Hertel\JsonSchemaToPhp\Generator\ClassGenerator;
use Hertel\JsonSchemaToPhp\Generator\DocBlock;
use Hertel\JsonSchemaToPhp\Generator\Naming;
use Hertel\JsonSchemaToPhp\Generator\TypeRenderer;
use Hertel\JsonSchemaToPhp\Model\Definition;
use Hertel\JsonSchemaToPhp\Model\Kind;
use Hertel\JsonSchemaToPhp\Model\Model;
use Hertel\JsonSchemaToPhp\Schema\Document;
use Hertel\JsonSchemaToPhp\Schema\Keywords;
use Hertel\JsonSchemaToPhp\Schema\Merger;

/**
 * Compares the PHP API two versions of a schema lead to.
 *
 * @internal
 */
final class ChangeDetector
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * @return list<Change>
     */
    public function compare(Model $old, Model $new): array
    {
        $oldClasses = $this->byClass($old);
        $newClasses = $this->byClass($new);
        $changes = [];

        foreach ($oldClasses as $class => $definition) {
            if (!isset($newClasses[$class])) {
                $changes[] = new Change(Impact::Breaking, $class, \sprintf('%s removed%s', $definition->kind->value, [$this->config->unreleased] === $definition->revisions ? ', but it was experimental' : ''));
            } elseif ($newClasses[$class]->kind !== $definition->kind) {
                $changes[] = new Change(Impact::Breaking, $class, \sprintf('%s became %s', $definition->kind->value, $newClasses[$class]->kind->value));
            } else {
                array_push($changes, ...$this->compareDefinitions($old, $definition, $new, $newClasses[$class]));
            }
        }

        foreach (array_diff_key($newClasses, $oldClasses) as $class => $definition) {
            $changes[] = new Change(Impact::Additive, $class, \sprintf('%s added', $definition->kind->value));
        }

        return $changes;
    }

    /**
     * @param string|array<string, string> $old paths of the schemas by revision
     * @param string|array<string, string> $new
     *
     * @return list<Change>
     */
    public function compareRevisions(string|array $old, string|array $new): array
    {
        if (!\is_array($old) || !\is_array($new)) {
            return [];
        }

        $changes = [];
        foreach (array_keys(array_diff_key($new, $old)) as $revision) {
            $changes[] = new Change(Impact::Manual, (string) $revision, \sprintf('%s added', $this->config->revisionName));
        }
        foreach (array_keys(array_diff_key($old, $new)) as $revision) {
            $changes[] = new Change(Impact::Manual, (string) $revision, \sprintf('%s removed', $this->config->revisionName));
        }

        return $changes;
    }

    /**
     * Changes of definitions the config leaves to hand-written code, which the models know nothing about.
     *
     * @return list<Change>
     */
    public function compareUnmanaged(Document $old, Document $new): array
    {
        $changes = [];
        foreach ($old->definitions + $new->definitions as $name => $_) {
            $name = (string) $name;
            if ($this->config->isInlined($name)) {
                continue;
            }

            if (!$this->config->isExcluded($name) && !$this->config->isOpaque($name) && !isset($this->config->external[$name])) {
                continue;
            }

            if (!isset($old->definitions[$name])) {
                $changes[] = new Change(Impact::Manual, $name, 'definition added, but the config leaves it out');
            } elseif (!isset($new->definitions[$name])) {
                $changes[] = new Change(Impact::Manual, $name, 'definition removed');
            } elseif ($this->shape($old->definitions[$name]) !== $this->shape($new->definitions[$name])) {
                $changes[] = new Change(Impact::Manual, $name, 'definition changed, but is not generated');
            }
        }

        return $changes;
    }

    /**
     * Changes of the newest revision that the merged model hides, as it keeps what older revisions have.
     *
     * @param list<Change> $known the changes of the merged model
     *
     * @return list<Change>
     */
    public function compareNewest(Model $old, Model $new, string $revision, array $known): array
    {
        $subjects = array_fill_keys(array_map(static fn (Change $change): string => $change->subject, array_filter($known, static fn (Change $change): bool => Impact::Documentation !== $change->impact)), true);

        $changes = [];
        foreach ($this->compare($old, $new) as $change) {
            $class = (string) strstr($change->subject.'::', '::', true);
            if (Impact::Documentation === $change->impact || isset($subjects[$change->subject]) || isset($subjects[$class]) && $class !== $change->subject) {
                continue;
            }

            $changes[] = new Change(Impact::Manual, $change->subject, \sprintf('only in %s %s: %s', $this->config->revisionName, $revision, $change->message));
        }

        return $changes;
    }

    /**
     * Changes of types that the config sets, which the models know nothing about either.
     *
     * @return list<Change>
     */
    public function compareOverridden(Document $old, Document $new): array
    {
        $paths = array_filter([...array_keys($this->config->external), ...$this->config->opaque], static fn (string $path): bool => str_contains($path, '.') && !str_contains($path, '*'));
        foreach ($this->config->classes as $key => $options) {
            foreach ($options->properties as $name => $property) {
                if (null !== $property->type) {
                    $paths[] = $key.'.'.$name;
                }
            }
        }

        $changes = [];
        foreach (array_unique($paths) as $path) {
            if ($this->shape($this->at($old, $path)) !== $this->shape($this->at($new, $path))) {
                $changes[] = new Change(Impact::Manual, $path, 'changed, but the config sets its type');
            }
        }

        return $changes;
    }

    private function at(Document $document, string $path): mixed
    {
        $names = explode('.', $path);
        $schema = $document->definitions[array_shift($names)] ?? null;
        foreach ($names as $name) {
            $schema = \is_array($schema) ? $schema['properties'][$name] ?? null : null;
        }

        return $schema;
    }

    /**
     * @return array<string, Definition>
     */
    private function byClass(Model $model): array
    {
        $classes = [];
        foreach ($model->definitions as $definition) {
            $classes[$definition->class] ??= $definition;
        }

        return $classes;
    }

    /**
     * @return list<Change>
     */
    private function compareDefinitions(Model $oldModel, Definition $old, Model $newModel, Definition $new): array
    {
        $class = $old->class;
        $changes = [...$this->compareAvailability($class, $old->revisions, $oldModel, $new->revisions, $newModel), ...$this->compareDeprecation($class, $old->deprecated, $new->deprecated)];

        if ($old->type instanceof EnumType && $new->type instanceof EnumType) {
            if (\is_int($old->type->values[0]) !== \is_int($new->type->values[0])) {
                return [...$changes, new Change(Impact::Breaking, $class, 'type of the values changed')];
            }

            foreach (array_diff($old->type->values, $new->type->values) as $value) {
                $changes[] = new Change(Impact::Breaking, $class.'::'.Naming::enumCase($value), 'case removed');
            }
            foreach (array_diff($new->type->values, $old->type->values) as $value) {
                $changes[] = new Change(Impact::Additive, $class.'::'.Naming::enumCase($value), 'case added');
            }
        }

        if ($old->type instanceof UnionType && $new->type instanceof UnionType) {
            $oldMembers = array_map(static fn (Definition $member): string => $member->class, $oldModel->objectsOf($old->type));
            $newMembers = array_map(static fn (Definition $member): string => $member->class, $newModel->objectsOf($new->type));
            foreach (array_diff($oldMembers, $newMembers) as $member) {
                $changes[] = new Change(Impact::Breaking, $class, \sprintf('no longer implemented by `%s`', $member));
            }
            foreach (array_diff($newMembers, $oldMembers) as $member) {
                $changes[] = new Change(Impact::Additive, $class, \sprintf('implemented by `%s`', $member));
            }
        }

        if (Kind::Object === $old->kind) {
            array_push($changes, ...$this->compareProperties($oldModel, $old, $newModel, $new));
        }

        if ([] === $changes && ($old->description !== $new->description || $this->descriptions($old) !== $this->descriptions($new))) {
            $changes[] = new Change(Impact::Documentation, $class, 'description changed');
        }

        return $changes;
    }

    /**
     * @return list<Change>
     */
    private function compareProperties(Model $oldModel, Definition $old, Model $newModel, Definition $new): array
    {
        $changes = [];
        $newProperties = $new->properties();

        foreach ($old->properties() as $name => $property) {
            $subject = $old->class.'::$'.$this->phpName($old, $property);

            if (!isset($newProperties[$name])) {
                $changes[] = new Change(Impact::Breaking, $subject, 'property removed');
                continue;
            }

            $newProperty = $newProperties[$name];
            array_push($changes, ...$this->compareDeprecation($subject, $property->deprecated, $newProperty->deprecated));
            // what a class as a whole gains or loses is reported once
            if ($this->isCurrent($new->revisions, $newModel) && !$this->isReleased($old->revisions, $new->revisions)) {
                array_push($changes, ...$this->compareAvailability($subject, $property->revisions, $oldModel, $newProperty->revisions, $newModel));
            }

            if ($property->type instanceof LiteralType || $newProperty->type instanceof LiteralType) {
                if (!$property->type instanceof LiteralType || !$newProperty->type instanceof LiteralType || $property->type->value !== $newProperty->type->value) {
                    $changes[] = new Change(Impact::Breaking, $subject, 'constant value changed');
                }
                continue;
            }

            $oldTypes = $this->types($oldModel, $property->type);
            $newTypes = $this->types($newModel, $newProperty->type);
            if ($oldTypes !== $newTypes) {
                $widened = ['mixed'] === $newTypes || [] === array_diff($oldTypes, $newTypes);
                $changes[] = new Change(
                    Impact::Breaking,
                    $subject,
                    \sprintf('type %s from `%s` to `%s`', $widened ? 'widened' : 'changed', str_replace('`', '', implode('|', $oldTypes)), str_replace('`', '', implode('|', $newTypes))),
                );
            }

            if ($property->required !== $newProperty->required) {
                $changes[] = new Change(Impact::Breaking, $subject, $newProperty->required ? 'became required' : 'became optional, so it can be null');
            }
        }

        foreach (array_diff_key($newProperties, $old->properties()) as $property) {
            $breaking = $property->required && !$property->type instanceof LiteralType;
            $changes[] = new Change($breaking ? Impact::Breaking : Impact::Additive, $new->class.'::$'.$this->phpName($new, $property), $breaking ? 'required property added' : 'optional property added');
        }

        $additional = [$old->additional(), $new->additional()];
        if ($additional != [null, null]) {
            [$oldType, $newType] = array_map(fn (?Type $type, Model $model): string => null === $type ? '' : implode('|', $this->types($model, $type)), $additional, [$oldModel, $newModel]);
            if ($oldType !== $newType) {
                $changes[] = '' === $oldType
                    ? new Change(Impact::Additive, $old->class, 'keeps additional properties')
                    : new Change(Impact::Breaking, $old->class, '' === $newType ? 'does not keep additional properties anymore' : 'type of the additional properties changed');
            } elseif ([] !== array_diff_key($newProperties, $old->properties())) {
                $changes[] = new Change(Impact::Breaking, $old->class, 'the constructor parameter with the additional properties moved, as it is always the last one');
            }
        }

        $oldParameters = $this->parameterNames($oldModel, $old);
        $newParameters = $this->parameterNames($newModel, $new);
        // removed parameters are reported already
        if ([] === array_diff($oldParameters, $newParameters) && $oldParameters !== \array_slice($newParameters, 0, \count($oldParameters))) {
            $changes[] = new Change(Impact::Breaking, $new->class, 'position of constructor parameters changed, which breaks calls without named arguments');
        }

        return $changes;
    }

    /**
     * The merged schema keeps what a newer revision drops, so nothing else tells.
     *
     * @param list<string> $oldRevisions
     * @param list<string> $newRevisions
     *
     * @return list<Change>
     */
    private function compareAvailability(string $subject, array $oldRevisions, Model $old, array $newRevisions, Model $new): array
    {
        if ($this->isReleased($oldRevisions, $newRevisions)) {
            return [new Change(Impact::Additive, $subject, 'released, so it is not experimental anymore')];
        }

        $wasCurrent = $this->isCurrent($oldRevisions, $old);
        $isCurrent = $this->isCurrent($newRevisions, $new);
        if ($wasCurrent === $isCurrent) {
            return [];
        }

        $newest = \sprintf('%s %s', $this->config->revisionName, $new->revisions[\count($new->revisions) - 1] ?? '');

        return [$isCurrent
            ? new Change(Impact::Additive, $subject, \sprintf('part of %s again', $newest))
            : new Change(Impact::Manual, $subject, \sprintf('kept, but not part of %s anymore', $newest))];
    }

    /**
     * @return list<Change>
     */
    private function compareDeprecation(string $subject, bool $was, bool $is): array
    {
        return $was === $is ? [] : [new Change(Impact::Additive, $subject, $is ? 'deprecated' : 'not deprecated anymore')];
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    private function isReleased(array $old, array $new): bool
    {
        return null !== $this->config->unreleased && [$this->config->unreleased] === $old && [] !== array_diff($new, $old);
    }

    /**
     * @param list<string> $revisions the ones that have an element; empty if it is not known
     */
    private function isCurrent(array $revisions, Model $model): bool
    {
        return [] === $revisions || [] === $model->revisions || \in_array($model->revisions[\count($model->revisions) - 1], $revisions, true);
    }

    /**
     * @return list<string>
     */
    private function parameterNames(Model $model, Definition $definition): array
    {
        $generator = new ClassGenerator($model, $this->config, new Annotator(new DocBlock(), $this->config, $model->revisions));

        return array_map(static fn (Property $property): string => $property->name, $generator->parameters($definition));
    }

    private function phpName(Definition $definition, Property $property): string
    {
        return $definition->propertyOptions($property)->name ?? Naming::property($property->name);
    }

    /**
     * @return list<string>
     */
    private function types(Model $model, Type $type): array
    {
        $renderer = new TypeRenderer($model, static fn (string $class): string => substr($class, (int) strrpos('\\'.$class, '\\')));
        $types = array_map($renderer->doc(...), $type instanceof UnionType ? $type->members : [$type]);
        sort($types);

        return $types;
    }

    /**
     * @return array<string, string>
     */
    private function descriptions(Definition $definition): array
    {
        return array_map(static fn (Property $property): string => $property->description, $definition->properties());
    }

    /**
     * What a schema says apart from descriptions, in a form that can be compared.
     */
    private function shape(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        unset($schema['description'], $schema['title'], $schema['$comment'], $schema[Merger::REVISIONS]);
        ksort($schema);

        $schema = Keywords::map($schema, $this->shape(...));

        return [] === $schema ? true : $schema;
    }
}
