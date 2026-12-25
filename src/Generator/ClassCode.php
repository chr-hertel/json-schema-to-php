<?php

namespace Hertel\JsonSchemaToPhp\Generator;

/**
 * The code of a class before it is printed, open to changes by extensions.
 */
final class ClassCode
{
    public string $docBlock = '';

    public ?string $extends = null;

    /** @var list<string> */
    public array $implements = [];

    /** @var list<string> */
    public array $traits = [];

    /** @var array<string, string|int|float|bool> */
    public array $constants = [];

    /** @var list<string> property declarations with their doc blocks, not indented */
    public array $properties = [];

    /** @var list<string> constructor parameters with their doc blocks, not indented */
    public array $parameters = [];

    /** @var array<string, string> doc types of the constructor parameters that are not promoted, by variable */
    public array $constructorParameters = [];

    /** @var list<string> statements of the constructor */
    public array $constructorBody = [];

    /** @var array<string, Method> */
    public array $methods = [];

    public function __construct(
        public readonly Imports $imports,
        private readonly string $shortName,
        public readonly bool $isFinal = true,
    ) {
    }

    public function print(DocBlock $docBlock): string
    {
        $code = $this->docBlock;
        $code .= ($this->isFinal ? 'final class ' : 'class ').$this->shortName;
        $code .= null === $this->extends ? '' : ' extends '.$this->extends;
        $code .= [] === $this->implements ? '' : ' implements '.implode(', ', $this->implements);

        $members = [];

        if ([] !== $this->traits) {
            $members[] = implode("\n", array_map(static fn (string $trait): string => 'use '.$trait.';', $this->traits));
        }

        if ([] !== $this->constants) {
            $members[] = implode("\n", array_map(static fn (string $name, mixed $value): string => \sprintf('public const %s = %s;', $name, var_export($value, true)), array_keys($this->constants), $this->constants));
        }

        array_push($members, ...$this->properties);

        if ([] !== $this->parameters) {
            $body = [] === $this->constructorBody ? "{\n}" : "{\n".self::indent(implode("\n", $this->constructorBody))."\n}";
            $width = max([0, ...array_map(\strlen(...), array_values($this->constructorParameters))]);
            $tags = array_map(static fn (string $variable, string $type): string => '@param '.str_pad($type, $width).' '.$variable, array_keys($this->constructorParameters), $this->constructorParameters);
            $members[] = $docBlock->render('', $tags)."public function __construct(\n".self::indent(implode("\n", $this->parameters))."\n) ".$body;
        }

        foreach ($this->methods as $method) {
            $members[] = $docBlock->render($method->description, $method->tags).$method->signature."\n{\n".self::indent($method->body)."\n}";
        }

        return $code."\n{\n".self::indent(implode("\n\n", $members))."\n}\n";
    }

    public static function indent(string $code): string
    {
        return (string) preg_replace('/^(?=.)/m', '    ', $code);
    }
}
