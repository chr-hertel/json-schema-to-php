<?php

namespace Hertel\JsonSchemaToPhp\Tests;

/**
 * Generated code, loaded on demand.
 */
final class Classes
{
    /**
     * @param array<string, string> $files code by path
     */
    public function __construct(
        private readonly string $namespace,
        public readonly array $files,
    ) {
        spl_autoload_register(static function (string $class) use ($namespace, $files): void {
            $path = strtr(substr($class, \strlen($namespace) + 1), '\\', '/').'.php';
            if (str_starts_with($class, $namespace.'\\') && isset($files[$path])) {
                eval(substr($files[$path], \strlen('<?php')));
            }
        });
    }

    /**
     * @return class-string
     */
    public function name(string $class): string
    {
        /** @var class-string $name */
        $name = $this->namespace.'\\'.$class;

        return $name;
    }

    public function create(string $class, mixed ...$arguments): object
    {
        return new ($this->name($class))(...$arguments);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function hydrate(string $class, array $data): object
    {
        return $this->name($class)::fromArray($data);
    }

    /**
     * Decodes JSON into an object, and encodes it again.
     */
    public function roundTrip(string $class, string $json): string
    {
        return json_encode($this->hydrate($class, json_decode($json, true, flags: \JSON_THROW_ON_ERROR)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
