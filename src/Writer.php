<?php

namespace Hertel\JsonSchemaToPhp;

use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Generator\File;

/**
 * Keeps the files in a directory the same as the generated ones.
 *
 * A list of the generated files is kept next to them. Only files on this list are ever replaced or removed, so the
 * directory can also hold files of somebody else.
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
     * @return list<string> paths of the files the last run generated
     */
    private function manifest(): array
    {
        $path = $this->directory.'/'.self::MANIFEST;
        $paths = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        if (!\is_array($paths)) {
            throw new ConfigurationException(\sprintf('"%s" is not a list of files.', $path));
        }

        return array_values(array_filter($paths, static fn (mixed $path): bool => \is_string($path) && str_ends_with($path, '.php') && !str_contains($path, '..')));
    }

    /**
     * @param list<File> $files
     */
    private function encode(array $files): string
    {
        $paths = array_map(static fn (File $file): string => $file->path, $files);
        sort($paths);

        return json_encode($paths, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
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
