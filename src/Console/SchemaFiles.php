<?php

namespace Hertel\JsonSchemaToPhp\Console;

use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;

/**
 * @internal
 */
final class SchemaFiles
{
    private function __construct()
    {
    }

    /**
     * Resolves the schema argument of a command.
     *
     * @param non-empty-list<string> $paths files, or one directory with a file per revision
     *
     * @return string|non-empty-array<string, string> one schema, or its revisions by name in the order they are given
     */
    public static function resolve(array $paths): string|array
    {
        if (1 === \count($paths) && is_dir($paths[0])) {
            $paths = glob(rtrim($paths[0], '/').'/*.json') ?: throw new ConfigurationException(\sprintf('There are no schemas in "%s".', $paths[0]));
            natsort($paths);
        } elseif (1 === \count($paths)) {
            return $paths[0];
        }

        $schemas = [];
        foreach ($paths as $path) {
            // "schema/2025-11-25/schema.json" and "schema/2025-11-25.json" are both the revision "2025-11-25"
            $name = pathinfo($path, \PATHINFO_FILENAME);
            $schemas['schema' === $name ? basename(\dirname($path)) : $name] = $path;
        }

        if (\count($schemas) !== \count($paths)) {
            throw new ConfigurationException('The names of the files, or of their directories, do not tell the revisions apart.');
        }

        return $schemas;
    }

    public static function config(string $path): Config
    {
        if (!is_file($path)) {
            throw new ConfigurationException(\sprintf('There is no config file "%s".', $path));
        }

        $config = require $path;

        return $config instanceof Config ? $config : throw new ConfigurationException(\sprintf('"%s" does not return a %s.', $path, Config::class));
    }
}
