<?php

namespace Hertel\JsonSchemaToPhp\Model;

use Hertel\JsonSchemaToPhp\Ast\ReferenceType;
use Hertel\JsonSchemaToPhp\Ast\UnionType;

final class Model
{
    /**
     * @param array<string, Definition> $definitions by key
     * @param list<string>              $revisions   from the oldest to the newest
     */
    public function __construct(
        public readonly array $definitions,
        public readonly array $revisions = [],
    ) {
    }

    public function get(string $key): Definition
    {
        return $this->definitions[$key];
    }

    /**
     * The object definitions a union consists of, looking through the unions it contains.
     *
     * @return list<Definition>
     */
    public function objectsOf(UnionType $union): array
    {
        $objects = [];
        foreach ($union->members as $member) {
            if (!$member instanceof ReferenceType) {
                continue;
            }

            $definition = $this->get($member->key);
            if ($definition->type instanceof UnionType) {
                $objects += array_column($this->objectsOf($definition->type), null, 'key');
            } elseif (Kind::Object === $definition->kind) {
                $objects[$definition->key] = $definition;
            }
        }

        return array_values($objects);
    }

    /**
     * The interfaces of the unions a definition is a member of.
     *
     * @return list<Definition>
     */
    public function unionsOf(Definition $definition): array
    {
        $unions = [];
        foreach ($this->definitions as $union) {
            foreach ($union->type instanceof UnionType ? $union->type->members : [] as $member) {
                if ($member instanceof ReferenceType && $member->key === $definition->key) {
                    $unions[] = $union;
                }
            }
        }

        return $unions;
    }
}
