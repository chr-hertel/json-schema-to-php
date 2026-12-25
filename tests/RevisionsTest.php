<?php

namespace Hertel\JsonSchemaToPhp\Tests;

use Hertel\JsonSchemaToPhp\Compiler;
use Hertel\JsonSchemaToPhp\Config\Config;

final class RevisionsTest extends CompilerTestCase
{
    /**
     * @param array<string, array<string, mixed>> $revisions definitions by revision
     * @param array<string, string>               $renames
     */
    private function compile(array $revisions, string $namespace, array $renames = []): Classes
    {
        $paths = [];
        foreach ($revisions as $revision => $definitions) {
            $paths[$revision] = $this->schema($definitions, $revision);
        }

        $files = (new Compiler(new Config($namespace, unreleased: 'draft', renames: $renames)))->compile($paths);

        return new Classes($namespace, array_column($files, 'content', 'path'));
    }

    public function testNothingIsTakenAway(): void
    {
        $string = ['type' => 'string'];
        $classes = $this->compile([
            'v1' => [
                'Item' => ['type' => 'object', 'properties' => ['id' => $string, 'old' => $string], 'required' => ['id', 'old']],
                'Gone' => ['type' => 'object', 'properties' => ['a' => $string]],
                'Level' => ['type' => 'string', 'enum' => ['low', 'high']],
            ],
            'v2' => [
                'Item' => ['type' => 'object', 'properties' => ['added' => $string, 'id' => $string], 'required' => ['id', 'added']],
                'Level' => ['type' => 'string', 'enum' => ['low', 'max']],
            ],
            'draft' => [
                'Item' => ['type' => 'object', 'properties' => ['added' => $string, 'id' => $string, 'next' => $string], 'required' => ['id', 'added']],
                'Level' => ['type' => 'string', 'enum' => ['low', 'max']],
                'Fresh' => ['type' => 'object', 'properties' => ['a' => $string]],
            ],
        ], self::uniqueNamespace());

        $parameters = (new \ReflectionClass($classes->name('Item')))->getConstructor()?->getParameters() ?? [];
        $this->assertSame(['id' => false, 'old' => true, 'added' => true, 'next' => true], array_combine(
            array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, $parameters),
            array_map(static fn (\ReflectionParameter $parameter): bool => $parameter->isOptional(), $parameters),
        ));

        $this->assertSame(['low', 'high', 'max'], array_column($classes->name('Level')::cases(), 'value'));
        $this->assertStringContainsString('Last part of revision v1.', $classes->files['Gone.php']);
        $this->assertStringContainsString('Since revision v2.', $classes->files['Item.php']);
        $this->assertStringContainsString('@experimental', $classes->files['Item.php']);
        $this->assertStringContainsString('@experimental', $classes->files['Fresh.php']);
        $this->assertStringNotContainsString('@experimental', $classes->files['Gone.php']);
    }

    public function testUnreleasedRevisionOnlyAdds(): void
    {
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer'];
        $item = static fn (array $n, array $required): array => ['Item' => ['type' => 'object', 'properties' => ['n' => $n, 'list' => ['type' => 'array', 'items' => $n]], 'required' => $required]];

        $draft = $this->compile(['v1' => $item($string, ['n']), 'draft' => $item($integer, [])], self::uniqueNamespace());
        $this->assertStringContainsString('public readonly string $n', $draft->files['Item.php']);
        $this->assertStringContainsString('list<string>', $draft->files['Item.php']);

        $released = $this->compile(['v1' => $item($string, ['n']), 'v2' => $item($integer, ['n'])], self::uniqueNamespace());
        $this->assertStringContainsString('public readonly int $n', $released->files['Item.php']);
    }

    public function testRenamedDefinitionsAreTheSame(): void
    {
        $classes = $this->compile([
            'v1' => ['OldName' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]], 'Box' => ['type' => 'object', 'properties' => ['item' => ['$ref' => '#/$defs/OldName']]]],
            'v2' => ['Item' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]], 'Box' => ['type' => 'object', 'properties' => ['item' => ['$ref' => '#/$defs/Item']]]],
        ], self::uniqueNamespace(), ['OldName' => 'Item']);

        $this->assertArrayNotHasKey('OldName.php', $classes->files);
        $this->assertSame('{"item":{"a":"1","b":"2"}}', $classes->roundTrip('Box', '{"item":{"a":"1","b":"2"}}'));
    }
}
