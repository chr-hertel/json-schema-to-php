<?php

namespace Hertel\JsonSchemaToPhp\Schema;

use Hertel\JsonSchemaToPhp\Exception\InvalidSchemaException;

/**
 * Reads a schema file and collects its definitions, following `$ref`s within the file and to other local files.
 *
 * @internal
 */
final class Loader
{
    /** @var array<string, array<string, mixed>|bool> */
    private array $files = [];

    /** @var array<string, array<string, mixed>|bool> */
    private array $definitions = [];

    /** @var array<string, string> maps "file#pointer" to the key of its definition */
    private array $keys = [];

    /**
     * @param string|null $rootName the name of the root schema; by default its title, "$id" or the name of the file
     */
    public function load(string $path, string $revision = '', ?string $rootName = null): Document
    {
        $this->files = $this->definitions = $this->keys = [];

        $file = $this->realPath($path);
        $schema = $this->read($file);

        if (\is_bool($schema)) {
            return new Document([], $revision);
        }

        foreach (['definitions', '$defs'] as $keyword) {
            foreach (array_keys(\is_array($schema[$keyword] ?? null) ? $schema[$keyword] : []) as $name) {
                $this->resolve('#/'.$keyword.'/'.self::escape((string) $name), $file);
            }
        }

        if ([] !== array_diff(array_keys($schema), ['$schema', '$id', 'id', '$comment', 'title', 'description', 'definitions', '$defs'])) {
            $this->register($file.'#', $rootName ?? $this->nameOf($schema, $file), $schema, $file);
        }

        return new Document($this->definitions, $revision);
    }

    private function resolve(string $ref, string $file): string
    {
        [$target, $pointer] = explode('#', $ref, 2) + [1 => ''];

        if (str_contains($target, '://')) {
            throw new InvalidSchemaException(\sprintf('Cannot resolve "$ref": "%s" in "%s": only references to local files are supported, download the schema first.', $ref, $file));
        }

        if ('' !== $target) {
            $file = $this->realPath(\dirname($file).'/'.rawurldecode($target));
        }

        $pointer = rtrim(rawurldecode($pointer), '/');
        $id = $file.'#'.$pointer;

        if (isset($this->keys[$id])) {
            return $this->keys[$id];
        }

        $schema = $this->read($file);
        $segments = '' === $pointer ? [] : \array_slice(explode('/', $pointer), 1);

        if ('' !== $pointer && !str_starts_with($pointer, '/')) {
            throw new InvalidSchemaException(\sprintf('Cannot resolve "$ref": "%s" in "%s": only JSON pointers are supported, not anchors.', $ref, $file));
        }

        foreach ($segments as $segment) {
            $segment = strtr($segment, ['~1' => '/', '~0' => '~']);
            if (!\is_array($schema) || !\array_key_exists($segment, $schema)) {
                throw new InvalidSchemaException(\sprintf('Cannot resolve "$ref": "%s" in "%s".', $ref, $file));
            }
            $schema = $schema[$segment];
        }

        if (!\is_array($schema) && !\is_bool($schema)) {
            throw new InvalidSchemaException(\sprintf('"$ref": "%s" in "%s" does not point to a schema.', $ref, $file));
        }

        $name = [] === $segments ? $this->nameOf($schema, $file) : strtr(end($segments), ['~1' => '/', '~0' => '~']);

        return $this->register($id, $name, $schema, $file);
    }

    /**
     * @param array<string, mixed>|bool $schema
     */
    private function register(string $id, string $name, array|bool $schema, string $file): string
    {
        if (isset($this->keys[$id])) {
            return $this->keys[$id];
        }

        $key = $name;
        for ($i = 2; \in_array($key, $this->keys, true); ++$i) {
            $key = $name.$i;
        }

        // registered before its references are resolved, as it can refer to itself
        $this->keys[$id] = $key;
        $this->definitions[$key] = true;

        if (\is_array($schema)) {
            unset($schema['definitions'], $schema['$defs']);
        }

        $this->definitions[$key] = $this->rewriteReferences($schema, $file);

        return $key;
    }

    private function rewriteReferences(mixed $schema, string $file): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        if (isset($schema['$ref']) && \is_string($schema['$ref'])) {
            $schema['$ref'] = $this->resolve($schema['$ref'], $file);
        }

        return Keywords::map($schema, fn (mixed $subSchema): mixed => $this->rewriteReferences($subSchema, $file));
    }

    /**
     * @return array<string, mixed>|bool
     */
    private function read(string $file): array|bool
    {
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }

        try {
            $schema = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidSchemaException(\sprintf('"%s" is not valid JSON: %s', $file, $e->getMessage()), 0, $e);
        }

        if (!\is_array($schema) && !\is_bool($schema)) {
            throw new InvalidSchemaException(\sprintf('"%s" is not a JSON Schema.', $file));
        }

        return $this->files[$file] = $schema;
    }

    private function realPath(string $path): string
    {
        $file = realpath($path);
        if (false === $file || !is_file($file)) {
            throw new InvalidSchemaException(\sprintf('The schema file "%s" does not exist.', $path));
        }

        return $file;
    }

    /**
     * @param array<string, mixed>|bool $schema
     */
    private function nameOf(array|bool $schema, string $file): string
    {
        $title = \is_array($schema) ? $schema['title'] ?? null : null;

        return \is_string($title) && '' !== $title ? $title : (string) preg_replace('/\.schema$/', '', pathinfo($file, \PATHINFO_FILENAME));
    }

    private static function escape(string $segment): string
    {
        return rawurlencode(strtr($segment, ['~' => '~0', '/' => '~1']));
    }
}
