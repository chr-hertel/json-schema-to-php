<?php

namespace Hertel\JsonSchemaToPhp\Generator;

use Hertel\JsonSchemaToPhp\Ast\Property;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Model\Definition;
use Hertel\JsonSchemaToPhp\Model\Kind;
use Hertel\JsonSchemaToPhp\Model\Model;

/**
 * Turns a model into PHP files.
 *
 * @internal
 */
final class Generator
{
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * @return list<File>
     */
    public function generate(Model $model): array
    {
        $annotator = new Annotator(new DocBlock(array_map(strval(...), array_keys($model->definitions))), $this->config, $model->revisions);
        $classes = new ClassGenerator($model, $this->config, $annotator);
        $enums = new EnumGenerator($annotator);

        $files = [];
        foreach ($model->definitions as $definition) {
            // inline types can share a class
            if (isset($files[$definition->class])) {
                continue;
            }

            $order = [];
            $imports = new Imports($definition->class);
            if (Kind::Object === $definition->kind) {
                $code = $classes->generate($definition);
                $imports = $code->imports;
                $body = $code->print($annotator->docBlock);
                $order = array_map(static fn (Property $property): string => $property->name, $classes->parameters($definition));
            } elseif (Kind::Enum === $definition->kind) {
                $body = $enums->generate($definition, $imports);
                $order = $enums->values($definition);
            } else {
                $body = $this->generateInterface($model, $definition, $imports, $annotator);
            }

            $files[$definition->class] = $this->file($definition->class, $imports, $body, $order);
        }

        /** @var class-string $support */
        $support = $this->config->namespace.'\\'.$this->config->support;
        $imports = new Imports($support);
        $body = (new SupportGenerator())->generate(substr($support, (int) strrpos($support, '\\') + 1), $imports->name($this->config->exception));
        $files[$support] = $this->file($support, $imports, $body);

        ksort($files);

        return array_values($files);
    }

    private function generateInterface(Model $model, Definition $definition, Imports $imports, Annotator $annotator): string
    {
        $parents = array_map(static fn (Definition $union): string => $imports->name($union->class), $model->unionsOf($definition));
        $parents = [...$parents, ...array_map($imports->name(...), $definition->options->interfaces)];

        return $annotator->describe($definition)
            .\sprintf("interface %s extends %s\n{\n}\n", $definition->shortName(), implode(', ', [] === $parents ? ['\JsonSerializable'] : $parents));
    }

    /**
     * @param class-string     $class
     * @param list<string|int> $order
     */
    private function file(string $class, Imports $imports, string $body, array $order = []): File
    {
        $header = '' === $this->config->fileHeader ? '' : "/*\n".(string) preg_replace('/^ \* $/m', ' *', (string) preg_replace('/^/m', ' * ', $this->config->fileHeader))."\n */\n\n";

        return new File(
            $this->config->path($class),
            "<?php\n\n".$header.'namespace '.substr($class, 0, (int) strrpos($class, '\\')).";\n\n".$imports->render().$body,
            $order,
        );
    }
}
