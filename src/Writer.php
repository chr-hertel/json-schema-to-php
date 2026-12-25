<?php

namespace Hertel\JsonSchemaToPhp;

use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Generator\File;

/**
 * Keeps the files in a directory the same as the generated ones.
 *
 * A list of the generated files is kept next to them. Only files on this list are ever replaced or removed, so the
 * directory can also hold files of somebody else. The list also has the order of constructor parameters and enum cases,
 * which a schema does not promise to keep.
 *
 * @internal
 */
final class Writer
{
    public const MANIFEST = '.json2php.json';

    public function __construct(
        private readonly string $directory,
    ) {
    }

    /**
     * @param list<File> $files
     */
    public function write(array $files): void
    {
        $known = $this->manifest();
        foreach ($files as $file) {
            $path = $this->directory.'/'.$file->path;
            if (is_file($path) && !\in_array($file->path, $known, true) && file_get_contents($path) !== $file->content) {
                throw new ConfigurationException(\sprintf('"%s" exists, but was not generated. Remove the file, or configure another name for the class.', $path));
            }
        }

        foreach ($files as $file) {
            $this->put($file->path, $file->content);
        }

        foreach ($this->obsolete($files) as $path) {
            unlink($this->directory.'/'.$path);
        }

        $this->put(self::MANIFEST, $this->encode($files));
    }

    /**
     * @param list<File> $files
     *
     * @return list<string> paths of the files that are missing, differ or are not generated anymore
     */
    public function outdated(array $files): array
    {
        $outdated = [];
        foreach ([...$files, new File(self::MANIFEST, $this->encode($files))] as $file) {
            $path = $this->directory.'/'.$file->path;
            if (!is_file($path) || file_get_contents($path) !== $file->content) {
                $outdated[] = $file->path;
            }
        }

        return [...$outdated, ...$this->obsolete($files)];
    }

    /**
     * @param list<File> $files
     *
     * @return list<string>
     */
    private function obsolete(array $files): array
    {
        $current = array_map(static fn (File $file): string => $file->path, $files);

        return array_values(array_filter(array_diff($this->manifest(), $current), fn (string $path): bool => is_file($this->directory.'/'.$path)));
    }

    /**
     * The order of constructor parameters and enum cases the last run ended with, by file.
     *
     * @return array<string, list<string|int>>
     */
    public function order(): array
    {
        $path = $this->directory.'/'.self::MANIFEST;
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        if (!\is_array($manifest)) {
            throw new ConfigurationException(\sprintf('"%s" is not valid JSON.', $path));
        }

        // up to version 0.1 it was only a list of the files
        $manifest = array_is_list($manifest) ? array_fill_keys(array_filter($manifest, \is_string(...)), []) : $manifest;

        $order = [];
        foreach ($manifest as $file => $names) {
            if (str_ends_with((string) $file, '.php') && !str_contains((string) $file, '..')) {
                $order[(string) $file] = array_values(array_filter((array) $names, static fn (mixed $name): bool => \is_string($name) || \is_int($name)));
            }
        }

        return $order;
    }

    /**
     * @return list<string> paths of the files the last run generated
     */
    private function manifest(): array
    {
        return array_keys($this->order());
    }

    /**
     * @param list<File> $files
     */
    private function encode(array $files): string
    {
        $lines = [];
        foreach ($files as $file) {
            $names = array_map(self::json(...), $file->order);
            $lines[$file->path] = \sprintf('    %s: [%s]', self::json($file->path), implode(', ', $names));
        }
        ksort($lines);

        return "{\n".implode(",\n", $lines)."\n}\n";
    }

    private static function json(string|int $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    private function put(string $path, string $content): void
    {
        $path = $this->directory.'/'.$path;
        if (!is_dir(\dirname($path)) && !mkdir(\dirname($path), 0777, true) && !is_dir(\dirname($path))) {
            throw new \RuntimeException(\sprintf('Cannot create the directory "%s".', \dirname($path)));
        }

        if (false === file_put_contents($path, $content)) {
            throw new \RuntimeException(\sprintf('Cannot write "%s".', $path));
        }
    }
}
