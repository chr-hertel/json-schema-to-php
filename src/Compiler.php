<?php

namespace Hertel\JsonSchemaToPhp;

use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Config\ConfigChecker;
use Hertel\JsonSchemaToPhp\Generator\File;
use Hertel\JsonSchemaToPhp\Generator\Generator;
use Hertel\JsonSchemaToPhp\Model\Model;
use Hertel\JsonSchemaToPhp\Model\ModelBuilder;
use Hertel\JsonSchemaToPhp\Schema\Document;
use Hertel\JsonSchemaToPhp\Schema\Loader;
use Hertel\JsonSchemaToPhp\Schema\Merger;
use Hertel\JsonSchemaToPhp\Schema\Normalizer;
use Hertel\JsonSchemaToPhp\Schema\Validator;

/**
 * Runs all phases, from schema files to PHP files.
 */
final class Compiler
{
    /** @var array<string, true> names of the definitions as the schemas have them, before anything changes them */
    private array $names = [];

    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * @param string|non-empty-array<string, string> $schemas path of the schema, or the paths of its revisions by name, from the oldest to the newest
     * @param array<string, list<string|int>>        $order   the order of the last run, by file, which this one keeps
     *
     * @return list<File>
     */
    public function compile(string|array $schemas, array $order = []): array
    {
        $document = $this->merge($schemas);
        $model = $this->build($document, $schemas, $order);
        (new ConfigChecker($this->config))->check($model, $document, $this->names);

        return (new Generator($this->config))->generate($model);
    }

    /**
     * @param string|non-empty-array<string, string> $schemas
     */
    public function model(string|array $schemas): Model
    {
        return $this->build($this->merge($schemas), $schemas);
    }

    /**
     * @param string|non-empty-array<string, string> $schemas
     */
    public function merge(string|array $schemas): Document
    {
        $loader = new Loader();
        $validator = new Validator();
        $normalizer = new Normalizer();

        $documents = [];
        $this->names = [];
        foreach ((array) $schemas as $revision => $path) {
            $document = $loader->load($path, (string) $revision);
            $validator->validate($document);
            $document = $normalizer->normalize($document);
            $this->names += array_fill_keys(array_keys($document->definitions), true);
            $document = $this->rename($document);

            foreach ($this->config->transformers as $transformer) {
                $document = $transformer->transform($document);
            }

            $documents[] = $document;
        }

        return (new Merger($this->config->unreleased))->merge($documents);
    }

    /**
     * @param string|non-empty-array<string, string> $schemas
     * @param array<string, list<string|int>>        $order
     */
    private function build(Document $document, string|array $schemas, array $order = []): Model
    {
        $revisions = \is_string($schemas) ? [] : array_map(strval(...), array_keys($schemas));

        return (new ModelBuilder($this->config, $order))->build($document, $revisions);
    }

    private function rename(Document $document): Document
    {
        if ([] === $this->config->renames) {
            return $document;
        }

        $definitions = [];
        foreach ($document->definitions as $name => $schema) {
            $definitions[$this->config->renames[$name] ?? $name] = $this->renameReferences($schema);
        }

        return $document->withDefinitions($definitions);
    }

    private function renameReferences(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        if (isset($schema['$ref'])) {
            $schema['$ref'] = $this->config->renames[$schema['$ref']] ?? $schema['$ref'];
        }

        return Schema\Keywords::map($schema, $this->renameReferences(...));
    }
}
