# JSON Schema to PHP

Generates immutable PHP classes and enums from a [JSON Schema](https://json-schema.org). It is based on the design of
[json-schema-to-typescript](https://github.com/bcherny/json-schema-to-typescript), and has the same phases: load,
validate, normalize, parse, optimize, generate.

Two things are different, because PHP needs them:

* TypeScript types are gone at runtime. The PHP classes read raw data with `fromArray()`, check it, and encode to the
  same JSON again.
* A PHP library cannot offer one set of types for each version of a schema. The generator merges all revisions of a
  schema into one set of classes that can be updated without breaking the code that uses them.

## Installation

```console
$ composer require --dev hertel/json-schema-to-php
```

The generated code has no dependencies, so you only need the package for development.

## Usage

```console
$ vendor/bin/json2php generate person.json --namespace 'App\Model' --output src/Model
```

This schema:

```json
{
    "$defs": {
        "Person": {
            "description": "Somebody.",
            "type": "object",
            "properties": {
                "name": {"type": "string"},
                "tags": {"type": "array", "items": {"type": "string"}}
            },
            "required": ["name"]
        }
    }
}
```

becomes this class:

```php
/**
 * Somebody.
 */
final class Person implements \JsonSerializable
{
    public function __construct(
        public readonly string $name,
        /**
         * @var list<string>|null
         */
        public readonly ?array $tags = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        // throws if "name" is missing, or a value has the wrong type
    }

    public function jsonSerialize(): array
    {
        // ...
    }
}
```

Commit the generated files, and let your CI fail if they are not up to date:

```console
$ vendor/bin/json2php generate person.json --namespace 'App\Model' --output src/Model --check
```

The generator writes a list of its files to `.json2php.json` in the output directory. Commit it, too:

* Only files on this list are replaced or removed, so you can keep your own classes in the same directory.
* It keeps the order of constructor parameters and enum cases. If the schema is sorted differently later, the code that
  uses your classes still works. New ones come last, but a required parameter always comes before the optional ones at
  the end. To change the order, edit the list and generate again.

What the schema has becomes in PHP:

| JSON Schema                                  | PHP                                                            |
|----------------------------------------------|----------------------------------------------------------------|
| object with `properties`                     | a final class with readonly properties                         |
| object without `properties`                  | an array, encoded as `{}` even if it is empty                  |
| `enum` of strings or integers                | a backed enum                                                  |
| `const`                                      | a constant of the class                                        |
| `anyOf`, `oneOf` of objects                  | an interface the classes implement                             |
| `allOf`                                      | one class with the properties of all parts                     |
| `array`                                      | an array, encoded as `[]` whatever its keys are                |
| `deprecated`                                 | `@deprecated`                                                  |

## Revisions of a schema

Pass a directory with one file per revision, or several files from the oldest to the newest:

```console
$ vendor/bin/json2php generate schema/ --namespace 'App\Model' --output src/Model
```

The classes then describe the values of all revisions:

* Nothing is removed. The description of a class or property says which revisions have it.
* A property is required only if every revision that has the class requires it.
* New properties come last in the constructor.

If one of the revisions can still change, name it with the `unreleased` option. Everything that only this revision has
is tagged with `@experimental`. It doesn't change what the other revisions have: a property keeps its type and stays
required. The `diff` command lists such differences.

New cases of an existing enum have no tag.

## Configuration

For more than a namespace, write a PHP file that returns a `Config` and pass it with `--config`:

```php
use Hertel\JsonSchemaToPhp\Config\ClassOptions;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Config\PropertyOptions;

return new Config(
    namespace: 'App\Model',
    classes: [
        'Resource' => new ClassOptions(
            // PHP has a pseudo type with the same name
            name: 'ResourceDefinition',
            properties: ['size' => new PropertyOptions(default: 0)],
        ),
        // an inline type, by the path to it
        'Order.address' => new ClassOptions(name: 'Address'),
    ],
    namespaces: ['*Request' => 'Request'],
    exclude: ['Internal*'],
    deprecated: ['use "Address" instead' => ['Location', 'Order.location']],
);
```

For hand-written methods, write a trait with the name of the class in the `Behavior` namespace: `App\Model\Tool` uses
`App\Model\Behavior\ToolBehavior` if it exists. If a trait has a method `validate()`, the constructor calls it. Traits that
several classes share go into the `traits` option.

Generated classes are `final`. If you only want that for some of them, list these with `final: ['*Request']`. The others
get a `@final` tag: extending them works, but static analysis reports it.

An inline object without `properties` becomes a class, too, if `classes` has an entry with its path, e.g.
`'Order.gift' => new ClassOptions(name: 'Gift', closed: true)`. Use this for objects that can get properties later.

To say more than the schema does, use `description` for a class, a property or an enum case. The text follows the one of
the schema:

```php
'Job.mode' => new ClassOptions(properties: ['auto' => new PropertyOptions(description: 'Starts when the server is idle.')]),
```

An entry that matches nothing in the schema is an error, e.g. after a definition was renamed.

The doc blocks of [`Config`](src/Config/Config.php), [`ClassOptions`](src/Config/ClassOptions.php) and
[`PropertyOptions`](src/Config/PropertyOptions.php) explain all options. If they are not enough, there are two
interfaces to write your own code against:

* `SchemaTransformerInterface` changes the definitions before the classes are generated.
* `ClassExtensionInterface` changes a class before it is written.

## What changed?

After a schema was updated, the `diff` command lists as Markdown what that means for the PHP code:

```console
$ vendor/bin/json2php diff old/ new/ --config json2php.php
```

```markdown
### Breaking (1)

* `Item::$a`: type changed from `string` to `array<string, int>`

### Needs a look at hand-written code (1)

* `Dropped`: kept, but not part of revision v2 anymore

### Additive (1)

* `Item::$c`: optional property added
```

Add `--fail-on-breaking` to use it as a check.

## Limitations

* References have to stay within the file.
* Keywords that restrict a value, like `minLength` or `pattern`, are not checked. Use the `validate` option for the ones
  you need.

## License

MIT, see [LICENSE](LICENSE).
