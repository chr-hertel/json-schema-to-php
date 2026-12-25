<?php

namespace Hertel\JsonSchemaToPhp\Tests;

use Hertel\JsonSchemaToPhp\Compiler;
use Hertel\JsonSchemaToPhp\Config\Config;
use PHPUnit\Framework\TestCase;

abstract class CompilerTestCase extends TestCase
{
    private static int $namespaces = 0;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/json-schema-to-php-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * A namespace no other test has classes in.
     */
    protected static function uniqueNamespace(): string
    {
        return 'Generated\Case'.++self::$namespaces;
    }

    /**
     * @param array<string, mixed> $definitions
     */
    protected function schema(array $definitions, string $revision = 'schema'): string
    {
        $path = $this->directory.'/'.$revision.'.json';
        file_put_contents($path, json_encode(['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$defs' => $definitions], \JSON_THROW_ON_ERROR));

        return $path;
    }

    protected function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    /**
     * Generates the classes of a schema and loads them.
     *
     * @param array<string, mixed> $definitions
     */
    protected function load(array $definitions, ?Config $config = null): Classes
    {
        $config ??= new Config(self::uniqueNamespace());
        $files = (new Compiler($config))->compile($this->schema($definitions));

        return new Classes($config->namespace, array_column($files, 'content', 'path'));
    }
}
