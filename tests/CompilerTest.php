<?php

namespace Hertel\JsonSchemaToPhp\Tests;

use Hertel\JsonSchemaToPhp\Compiler;
use Hertel\JsonSchemaToPhp\Config\ClassOptions;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Config\PropertyOptions;
use Hertel\JsonSchemaToPhp\Exception\ConfigurationException;
use Hertel\JsonSchemaToPhp\Exception\ExceptionInterface;
use Hertel\JsonSchemaToPhp\Tests\Fixtures\Absent;
use Hertel\JsonSchemaToPhp\Tests\Fixtures\PersonBehavior;
use PHPUnit\Framework\Attributes\DataProvider;

final class CompilerTest extends CompilerTestCase
{
    private const PERSON = [
        'type' => 'object',
        'description' => 'Somebody.',
        'properties' => [
            'name' => ['type' => 'string'],
            'age' => ['type' => 'integer'],
            'height' => ['type' => 'number'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            '_meta' => ['type' => 'object', 'additionalProperties' => true],
        ],
        'required' => ['name'],
    ];

    public function testGeneratedCode(): void
    {
        $files = (new Compiler(new Config('Acme', fileHeader: 'Some license.')))->compile($this->schema(['Person' => self::PERSON]));

        $this->assertSame(['Internal/Data.php', 'Person.php'], self::sorted(array_column($files, 'path')));
        $this->assertStringEqualsFile(__DIR__.'/Fixtures/Person.php.txt', array_column($files, 'content', 'path')['Person.php']);
    }

    #[DataProvider('provideRoundTrips')]
    public function testRoundTrip(string $json): void
    {
        $this->assertSame($json, $this->load(['Person' => self::PERSON])->roundTrip('Person', $json));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRoundTrips(): iterable
    {
        yield 'only required properties' => ['{"name":"Ada"}'];
        yield 'all properties' => ['{"name":"Ada","age":36,"height":1.65,"tags":["math"],"_meta":{"a":{"b":1}}}'];
        yield 'empty list and empty map' => ['{"name":"Ada","tags":[],"_meta":{}}'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideInvalidData')]
    public function testInvalidData(array $data, string $message): void
    {
        $classes = $this->load(['Person' => self::PERSON]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $classes->hydrate('Person', $data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidData(): iterable
    {
        yield 'missing' => [[], 'Missing "name" in Person data.'];
        yield 'wrong scalar' => [['name' => 1], 'Invalid "name" in Person data; expected a string, got int.'];
        yield 'map instead of a list' => [['name' => 'Ada', 'tags' => ['a' => 'b']], 'Invalid "tags" in Person data; expected an array, got an object.'];
        yield 'wrong item' => [['name' => 'Ada', 'tags' => [1]], 'Invalid "tags[]" in Person data; expected a string, got int.'];
        yield 'list instead of a map' => [['name' => 'Ada', '_meta' => [1]], 'Invalid "_meta" in Person data; expected an object, got an array.'];
    }

    public function testListsAreEncodedAsArrayWhateverTheirKeys(): void
    {
        $person = $this->load(['Person' => self::PERSON])->create('Person', 'Ada', tags: [3 => 'a', 5 => 'b']);

        $this->assertSame('{"name":"Ada","tags":["a","b"]}', json_encode($person));
    }

    public function testListsOfObjectsAreChecked(): void
    {
        $classes = $this->load(['Team' => [
            'type' => 'object',
            'properties' => ['members' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Person']]],
            'required' => ['members'],
        ], 'Person' => self::PERSON]);

        $this->assertSame('{"members":[{"name":"Ada"}]}', $classes->roundTrip('Team', '{"members":[{"name":"Ada"}]}'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Each item of Team::$members must be an instance of');

        $classes->create('Team', ['Ada']);
    }

    public function testUnionsAreToldApartByConstants(): void
    {
        $classes = $this->load([
            'Shape' => ['anyOf' => [['$ref' => '#/$defs/Circle'], ['$ref' => '#/$defs/Square']]],
            'Circle' => ['type' => 'object', 'properties' => ['kind' => ['const' => 'circle'], 'radius' => ['type' => 'integer']], 'required' => ['kind', 'radius']],
            'Square' => ['type' => 'object', 'properties' => ['kind' => ['const' => 'square'], 'width' => ['type' => 'integer']], 'required' => ['kind', 'width']],
            'Drawing' => ['type' => 'object', 'properties' => ['shape' => ['$ref' => '#/$defs/Shape']], 'required' => ['shape']],
        ]);

        $drawing = $classes->hydrate('Drawing', ['shape' => ['kind' => 'square', 'width' => 2]]);

        $this->assertInstanceOf($classes->name('Square'), $drawing->shape);
        $this->assertInstanceOf($classes->name('Shape'), $drawing->shape);
        $this->assertSame('{"shape":{"kind":"square","width":2}}', json_encode($drawing));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('it is none of Circle, Square');

        $classes->hydrate('Drawing', ['shape' => ['kind' => 'line']]);
    }

    public function testUnionsAreToldApartByRequiredProperties(): void
    {
        $classes = $this->load([
            'Text' => ['type' => 'object', 'properties' => ['uri' => ['type' => 'string'], 'text' => ['type' => 'string']], 'required' => ['uri', 'text']],
            'Blob' => ['type' => 'object', 'properties' => ['uri' => ['type' => 'string'], 'blob' => ['type' => 'string']], 'required' => ['uri', 'blob']],
            'File' => ['type' => 'object', 'properties' => ['content' => ['anyOf' => [['$ref' => '#/$defs/Text'], ['$ref' => '#/$defs/Blob']]]], 'required' => ['content']],
        ]);

        $this->assertInstanceOf($classes->name('Blob'), $classes->hydrate('File', ['content' => ['uri' => 'a:b', 'blob' => 'eA==']])->content);
    }

    public function testUnionsNothingTellsApartAreRejected(): void
    {
        $twin = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']];

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Nothing tells "A" and "B" apart');

        $this->load(['A' => $twin, 'B' => $twin, 'C' => ['type' => 'object', 'properties' => ['x' => ['anyOf' => [['$ref' => '#/$defs/A'], ['$ref' => '#/$defs/B']]]]]]);
    }

    public function testInlineTypesBecomeClasses(): void
    {
        $classes = $this->load(['Order' => ['type' => 'object', 'properties' => [
            'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
            'state' => ['type' => 'string', 'enum' => ['open', 'in-transit']],
        ]]]);

        $order = $classes->hydrate('Order', ['address' => ['city' => 'Berlin'], 'state' => 'in-transit']);

        $this->assertInstanceOf($classes->name('OrderAddress'), $order->address);
        $this->assertSame($classes->name('OrderState')::InTransit, $order->state);
        $this->assertSame('{"address":{"city":"Berlin"},"state":"in-transit"}', json_encode($order));
    }

    public function testAllOfIsMerged(): void
    {
        $classes = $this->load([
            'Employee' => ['allOf' => [['$ref' => '#/$defs/Person'], ['type' => 'object', 'properties' => ['salary' => ['type' => 'integer']], 'required' => ['salary']]]],
            'Person' => self::PERSON,
        ]);

        $this->assertSame('{"name":"Ada","salary":1}', $classes->roundTrip('Employee', '{"name":"Ada","salary":1}'));
    }

    public function testObjectsWithoutAnyValueAreEncodedAsObject(): void
    {
        $classes = $this->load(['Capability' => ['type' => 'object', 'properties' => ['listChanged' => ['type' => 'boolean']]]]);

        $this->assertSame('{}', json_encode($classes->create('Capability')));
    }

    public function testOptionsOfProperties(): void
    {
        $classes = $this->load(['Job' => ['type' => 'object', 'properties' => [
            'mode' => ['type' => 'string', 'enum' => ['auto', 'manual']],
            'failed' => ['type' => 'boolean'],
            'user_id' => ['type' => 'integer'],
        ]]], new Config(self::uniqueNamespace(), classes: ['Job' => new ClassOptions(properties: [
            'mode' => new PropertyOptions(default: 'auto', omitDefault: true),
            'failed' => new PropertyOptions(default: false),
            'user_id' => new PropertyOptions(name: 'owner'),
        ])]));

        $this->assertSame('{"failed":false}', json_encode($classes->create('Job')));
        $this->assertSame('{"failed":true,"mode":"manual","user_id":7}', $classes->roundTrip('Job', '{"failed":true,"mode":"manual","user_id":7}'));
        $this->assertSame(7, $classes->hydrate('Job', ['user_id' => 7])->owner);
    }

    public function testClassesForObjectsWithoutProperties(): void
    {
        $classes = $this->load(['Server' => ['type' => 'object', 'properties' => [
            'logging' => ['type' => 'object', 'additionalProperties' => true],
            'other' => ['type' => 'object'],
        ]]], new Config(self::uniqueNamespace(), classes: ['Server.logging' => new ClassOptions(name: 'Logging', closed: true)]));

        $server = $classes->hydrate('Server', ['logging' => [], 'other' => []]);

        $this->assertInstanceOf($classes->name('Logging'), $server->logging);
        $this->assertSame([], $server->other);
        $this->assertSame('{"logging":{},"other":{}}', json_encode($server));
        $this->assertSame('{}', json_encode($classes->create('Server')));
    }

    public function testOrderCanPutAnOptionalParameterFirst(): void
    {
        $files = (new Compiler(new Config($namespace = self::uniqueNamespace())))->compile($this->schema(['Text' => [
            'type' => 'object',
            'properties' => ['uri' => ['type' => 'string'], 'text' => ['type' => 'string'], 'mimeType' => ['type' => 'string'], 'title' => ['type' => 'string'], 'size' => ['type' => 'integer']],
            'required' => ['uri', 'text', 'size'],
        ]]), ['Text.php' => ['uri', 'mimeType', 'text', 'gone', 'title']]);
        $classes = new Classes($namespace, array_column($files, 'content', 'path'));

        $parameters = (new \ReflectionClass($classes->name('Text')))->getConstructor()?->getParameters() ?? [];

        $this->assertSame(['uri', 'mimeType', 'text', 'size', 'title'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, $parameters));
        $this->assertTrue($parameters[1]->allowsNull());
        $this->assertFalse($parameters[1]->isOptional());
        $this->assertTrue($parameters[4]->isOptional());
    }

    public function testHandWrittenBehavior(): void
    {
        $classes = $this->load(['Person' => self::PERSON], new Config(self::uniqueNamespace(), classes: ['Person' => new ClassOptions(
            properties: ['name' => new PropertyOptions(normalize: 'trimName')],
            traits: [PersonBehavior::class],
            interfaces: [\Countable::class],
        )]));

        $person = $classes->create('Person', ' Ada ');
        $this->assertSame('Ada', $person->name);
        $this->assertCount(3, $person);

        $this->expectException(\LogicException::class);
        $classes->create('Person', '');
    }

    public function testNullIsNotTheSameAsAbsent(): void
    {
        $classes = $this->load(['Result' => ['type' => 'object', 'properties' => ['value' => []]]], new Config(self::uniqueNamespace(), absent: Absent::class.'::Value'));

        $this->assertSame('{"value":null}', $classes->roundTrip('Result', '{"value":null}'));
        $this->assertSame('{}', $classes->roundTrip('Result', '{}'));
        $this->assertFalse($classes->hydrate('Result', [])->hasValue());
        $this->assertTrue($classes->hydrate('Result', ['value' => null])->hasValue());
    }

    public function testFinalClasses(): void
    {
        $definitions = ['Cat' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]], 'CatRequest' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]];
        $classes = $this->load($definitions, new Config(self::uniqueNamespace(), final: ['*Request']));

        $cat = new \ReflectionClass($classes->name('Cat'));
        $this->assertFalse($cat->isFinal());
        $this->assertStringContainsString('@final', (string) $cat->getDocComment());

        $request = new \ReflectionClass($classes->name('CatRequest'));
        $this->assertTrue($request->isFinal());
        $this->assertStringNotContainsString('@final', (string) $request->getDocComment());
    }

    public function testInternalInterface(): void
    {
        $member = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $classes = $this->load(['Cat' => $member, 'Dog' => $member, 'Pet' => ['anyOf' => [['$ref' => '#/$defs/Cat'], ['$ref' => '#/$defs/Dog']]]], new Config(self::uniqueNamespace(), classes: ['Pet' => new ClassOptions(internal: true)]));

        $this->assertStringContainsString('@internal', (string) (new \ReflectionClass($classes->name('Pet')))->getDocComment());
        $this->assertStringNotContainsString('@internal', (string) (new \ReflectionClass($classes->name('Cat')))->getDocComment());
    }

    public function testDescriptionsFollowTheSchema(): void
    {
        $classes = $this->load(['Job' => ['type' => 'object', 'description' => 'A job.', 'properties' => [
            'mode' => ['type' => 'string', 'enum' => ['auto', 'manual'], 'description' => 'How it starts.'],
        ]]], new Config(self::uniqueNamespace(), classes: [
            'Job' => new ClassOptions(description: 'Runs once.', properties: ['mode' => new PropertyOptions(description: 'Not checked.')]),
            'Job.mode' => new ClassOptions(properties: ['auto' => new PropertyOptions(description: 'When idle.')]),
        ]));

        $job = new \ReflectionClass($classes->name('Job'));
        $this->assertMatchesRegularExpression('/A job\.\s+\*\s+\* Runs once\./', (string) $job->getDocComment());
        $this->assertMatchesRegularExpression('/How it starts\.\s+\*\s+\* Not checked\./', (string) $job->getProperty('mode')->getDocComment());

        $mode = $classes->name('JobMode');
        $this->assertStringContainsString('When idle.', (string) (new \ReflectionClassConstant($mode, 'Auto'))->getDocComment());
        $this->assertFalse((new \ReflectionClassConstant($mode, 'Manual'))->getDocComment());
    }

    public function testUnknownEnumCaseInTheConfig(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"gone"');

        $this->load(['Mode' => ['type' => 'string', 'enum' => ['auto', 'manual']]], new Config(self::uniqueNamespace(), classes: ['Mode' => new ClassOptions(properties: ['gone' => new PropertyOptions(description: 'x')])]));
    }

    public function testTraitWithTheNameOfTheClass(): void
    {
        $namespace = self::uniqueNamespace();
        eval('namespace '.$namespace.'\Behavior; trait JobBehavior { private function validate(): void { throw new \LogicException("checked"); } }');
        $classes = $this->load(['Job' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]], new Config($namespace));

        $this->expectExceptionMessage('checked');
        $classes->create('Job');
    }

    public function testNonEmptyStrings(): void
    {
        $namespace = self::uniqueNamespace();
        $files = (new Compiler(new Config($namespace, nonEmpty: ['*.id'])))->compile($this->schema(['Item' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string']], 'required' => ['id', 'text']]]));
        $classes = new Classes($namespace, array_column($files, 'content', 'path'));

        $this->assertSame('{"id":"a","text":""}', $classes->roundTrip('Item', '{"id":"a","text":""}'));

        $this->expectExceptionMessage('Invalid "id" in Item data; it must not be empty.');
        $classes->roundTrip('Item', '{"id":"","text":""}');
    }

    public function testLenientProperties(): void
    {
        $namespace = self::uniqueNamespace();
        $item = ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'count' => ['type' => 'integer'], 'part' => ['$ref' => '#/$defs/Part']]];
        $part = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']];
        $files = (new Compiler(new Config($namespace, lenient: ['*.title', 'Item.part'])))->compile($this->schema(['Item' => $item, 'Part' => $part]));
        $classes = new Classes($namespace, array_column($files, 'content', 'path'));

        $this->assertSame('{"count":1}', $classes->roundTrip('Item', '{"title":5,"part":{},"count":1}'));
        $this->assertSame('{"title":"a","part":{"id":"b"}}', $classes->roundTrip('Item', '{"title":"a","part":{"id":"b"}}'));

        $this->expectException(\InvalidArgumentException::class);
        $classes->roundTrip('Item', '{"count":"1"}');
    }

    #[DataProvider('provideHostileTexts')]
    public function testDescriptionsCannotLeaveTheComment(string $description): void
    {
        $files = (new Compiler(new Config('Acme')))->compile($this->schema(['Item' => [
            'type' => 'object',
            'description' => $description,
            'properties' => ['a' => ['type' => 'string', 'description' => $description], 'b' => ['const' => $description]],
        ]]));

        foreach ($files as $file) {
            $code = array_filter(\PhpToken::tokenize($file->content), static fn (\PhpToken $token): bool => !$token->is([\T_COMMENT, \T_DOC_COMMENT, \T_CONSTANT_ENCAPSED_STRING]));
            $this->assertStringNotContainsString('INJECTED', implode('', array_map(static fn (\PhpToken $token): string => $token->text, $code)));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHostileTexts(): iterable
    {
        yield 'end of a comment' => ["x */ echo 'INJECTED'; /*"];
        yield 'end of a comment around a carriage return' => ["x *\r/ echo 'INJECTED'; /*"];
        yield 'end of a comment around a control character' => ["x *\x08/ echo 'INJECTED'; /*"];
        yield 'end of a string' => ["x'; echo 'INJECTED'; '"];
    }

    public function testNamesNamespacesAndExclusions(): void
    {
        $empty = ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'internal' => ['type' => 'string']]];
        $classes = $this->load(['Resource' => $empty, 'ListRequest' => $empty, 'CallRequest' => $empty, 'ParseError' => $empty], new Config(
            self::uniqueNamespace(),
            classes: ['Resource' => new ClassOptions(name: 'Definition\Resource')],
            namespaces: ['*Request' => 'Request'],
            exclude: ['*Error', '*.internal'],
        ));

        $this->assertSame(['Definition/Resource.php', 'Internal/Data.php', 'Request/CallRequest.php', 'Request/ListRequest.php'], self::sorted(array_keys($classes->files)));
        $this->assertStringNotContainsString('internal;', $classes->files['Definition/Resource.php']);
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider('provideInvalidSchemas')]
    public function testInvalidSchemas(array $definition): void
    {
        $this->expectException(ExceptionInterface::class);

        $this->load(['Broken' => $definition]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidSchemas(): iterable
    {
        yield 'reference to nothing' => [['type' => 'object', 'properties' => ['a' => ['$ref' => '#/$defs/Nothing']]]];
        yield 'reference to another file' => [['type' => 'object', 'properties' => ['a' => ['$ref' => 'https://example.com/schema.json']]]];
    }

    /**
     * @param array<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return array_values($values);
    }
}
