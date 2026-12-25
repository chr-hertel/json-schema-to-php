<?php

namespace Hertel\JsonSchemaToPhp\Tests\Fixtures;

trait PersonBehavior
{
    public function count(): int
    {
        return \strlen($this->name);
    }

    private static function trimName(string $name): string
    {
        return trim($name);
    }

    private function validate(): void
    {
        if ('' === $this->name) {
            throw new \LogicException('A person has a name.');
        }
    }
}
