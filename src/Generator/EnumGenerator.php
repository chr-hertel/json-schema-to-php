<?php

namespace Hertel\JsonSchemaToPhp\Generator;

use Hertel\JsonSchemaToPhp\Ast\EnumType;
use Hertel\JsonSchemaToPhp\Model\Definition;

/**
 * Generates the backed enum of a definition that lists its values.
 *
 * @internal
 */
final class EnumGenerator
{
    public function __construct(
        private readonly Annotator $annotator,
    ) {
    }

    public function generate(Definition $definition, Imports $imports): string
    {
        \assert($definition->type instanceof EnumType);

        $values = $this->values($definition);

        $code = $this->annotator->describe($definition);
        $code .= \sprintf("enum %s: %s\n{\n", $definition->shortName(), \is_int($definition->type->values[0]) ? 'int' : 'string');

        foreach ($definition->traits as $trait) {
            $code .= \sprintf("    use %s;\n\n", $imports->name($trait));
        }

        $cases = [];
        $isDescribed = false;
        foreach ($values as $value) {
            $description = $this->annotator->describeCase($definition, $value);
            $isDescribed = $isDescribed || '' !== $description;
            $cases[] = ClassCode::indent($description.\sprintf("case %s = %s;\n", Naming::enumCase($value), var_export($value, true)));
        }

        return $code.implode($isDescribed ? "\n" : '', $cases)."}\n";
    }

    /**
     * @return list<string|int>
     */
    public function values(Definition $definition): array
    {
        \assert($definition->type instanceof EnumType);
        $values = $definition->type->values;

        return array_values(array_unique([...array_intersect($definition->order, $values), ...$values]));
    }
}
