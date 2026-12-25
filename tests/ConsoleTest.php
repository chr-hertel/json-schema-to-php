<?php

namespace Hertel\JsonSchemaToPhp\Tests;

use Hertel\JsonSchemaToPhp\Console\DiffCommand;
use Hertel\JsonSchemaToPhp\Console\GenerateCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

final class ConsoleTest extends CompilerTestCase
{
    private const ITEM = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];

    public function testGenerateWritesChecksAndCleansUp(): void
    {
        $output = $this->path('src');
        mkdir($output);
        file_put_contents($output.'/Mine.php', '<?php // hand-written');
        $input = ['schema' => [$this->schema(['Item' => self::ITEM, 'Other' => self::ITEM])], '--namespace' => 'Acme', '--output' => $output];
        $tester = new CommandTester(new GenerateCommand());

        $this->assertSame(1, $tester->execute([...$input, '--check' => true]));
        $this->assertFileDoesNotExist($output.'/Item.php');

        $this->assertSame(0, $tester->execute($input));
        $this->assertFileExists($output.'/Item.php');
        $this->assertFileExists($output.'/Other.php');
        $this->assertSame(0, $tester->execute([...$input, '--check' => true]));

        $this->schema(['Item' => self::ITEM]);
        $this->assertSame(1, $tester->execute([...$input, '--check' => true]));
        $this->assertStringContainsString('Other.php', $tester->getDisplay());

        $this->assertSame(0, $tester->execute($input));
        $this->assertFileDoesNotExist($output.'/Other.php');
        $this->assertFileExists($output.'/Mine.php');
    }

    public function testGenerateReportsErrors(): void
    {
        file_put_contents($this->path('broken.json'), '{');
        $tester = new CommandTester(new GenerateCommand());

        $this->assertSame(1, $tester->execute(['schema' => [$this->path('broken.json')], '--namespace' => 'Acme', '--output' => $this->path('src')]));
        $this->assertStringContainsString('is not', $tester->getDisplay());
    }

    public function testGenerateLeavesFilesOfOthersAlone(): void
    {
        $output = $this->path('src');
        $schema = $this->schema(['Item' => self::ITEM]);
        $tester = new CommandTester(new GenerateCommand());

        $this->assertSame(0, $tester->execute(['schema' => [$schema], '--namespace' => 'Acme\\Sub', '--output' => $output.'/Sub']));
        $this->assertSame(0, $tester->execute(['schema' => [$schema], '--namespace' => 'Acme', '--output' => $output]));
        $this->assertFileExists($output.'/Sub/Item.php');

        file_put_contents($output.'/Other.php', '<?php // hand-written');
        $schema = $this->schema(['Item' => self::ITEM, 'Other' => self::ITEM]);
        $this->assertSame(1, $tester->execute(['schema' => [$schema], '--namespace' => 'Acme', '--output' => $output]));
        $this->assertStringEqualsFile($output.'/Other.php', '<?php // hand-written');
    }

    public function testOrderStaysWhenTheSchemaIsSortedDifferently(): void
    {
        $string = ['type' => 'string'];
        $item = static fn (array $names): array => ['Item' => ['type' => 'object', 'properties' => array_fill_keys($names, $string)], 'Mode' => ['type' => 'string', 'enum' => $names]];
        $tester = new CommandTester(new GenerateCommand());
        $run = fn (array $names): int => $tester->execute(['schema' => [$this->schema($item($names))], '--namespace' => 'Acme', '--output' => $this->path('src')]);

        $this->assertSame(0, $run(['name', 'address']));
        $this->assertSame(0, $run(['address', 'city', 'name']));

        $this->assertMatchesRegularExpression('/\$name.*\$address.*\$city/s', (string) preg_replace('/^.*__construct/s', '', (string) file_get_contents($this->path('src/Item.php'))));
        $this->assertMatchesRegularExpression('/Name.*Address.*City/s', (string) file_get_contents($this->path('src/Mode.php')));
        $this->assertStringContainsString('"Item.php": ["name", "address", "city"]', (string) file_get_contents($this->path('src/.json2php.json')));
    }

    public function testListOfFilesFromVersion01(): void
    {
        $tester = new CommandTester(new GenerateCommand());
        mkdir($this->path('src'));
        file_put_contents($this->path('src/.json2php.json'), '["Gone.php"]');
        file_put_contents($this->path('src/Gone.php'), '');

        $this->assertSame(0, $tester->execute(['schema' => [$this->schema(['Item' => ['type' => 'object', 'properties' => ['a' => []]]])], '--namespace' => 'Acme', '--output' => $this->path('src')]));
        $this->assertFileDoesNotExist($this->path('src/Gone.php'));
    }

    public function testEntriesOfTheConfigHaveToMatch(): void
    {
        $string = ['type' => 'string'];
        $schema = $this->schema(['Item' => ['type' => 'object', 'properties' => ['a' => $string, 'b' => $string]]]);
        file_put_contents($this->path('config.php'), <<<'PHP'
            <?php
            use Hertel\JsonSchemaToPhp\Config\{ClassOptions, Config, PropertyOptions};
            return new Config('Acme', exclude: ['Gone', 'Ite*'], classes: ['Item' => new ClassOptions(properties: ['typo' => new PropertyOptions()]), 'Lost' => new ClassOptions()]);
            PHP);
        $tester = new CommandTester(new GenerateCommand());

        $this->assertSame(1, $tester->execute(['schema' => [$schema], '--config' => $this->path('config.php'), '--output' => $this->path('src')]));
        $this->assertStringContainsString('exclude: "Gone"', $tester->getDisplay());
        $this->assertStringContainsString('classes: "Lost"', $tester->getDisplay());
        $this->assertStringNotContainsString('Ite*', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    #[DataProvider('provideBreaks')]
    public function testDiffFindsBreaks(array $old, array $new, string $message): void
    {
        $tester = new CommandTester(new DiffCommand());

        $this->assertSame(1, $tester->execute(['old' => $this->schema(['Item' => $old], 'old'), 'new' => $this->schema(['Item' => $new], 'new'), '--fail-on-breaking' => true]));
        $this->assertStringContainsString($message, $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function provideBreaks(): iterable
    {
        $string = ['type' => 'string'];
        $object = static fn (array $a, array $more = []): array => ['type' => 'object', 'properties' => ['a' => $a], ...$more];

        yield 'type of an enum' => [['enum' => [1, 2]], ['enum' => ['1', '2']], 'type of the values changed'];
        yield 'constant of another type' => [$object(['const' => 1], ['required' => ['a']]), $object(['const' => '1'], ['required' => ['a']]), 'constant value changed'];
        yield 'additional properties' => [$object($string, ['additionalProperties' => $string]), $object($string), 'does not keep additional properties anymore'];
        yield 'widened type' => [$object($string), $object(['type' => ['string', 'integer']]), 'type widened'];
        yield 'optional property' => [$object($string, ['required' => ['a']]), $object($string), 'became optional'];
    }

    public function testDiffShowsDeprecationsAndReleases(): void
    {
        mkdir($this->path('old'));
        mkdir($this->path('new'));
        $fresh = ['Item' => self::ITEM, 'Fresh' => self::ITEM];
        $deprecated = ['Item' => [...self::ITEM, 'deprecated' => true], 'Fresh' => self::ITEM];
        foreach (['old/v1' => ['Item' => self::ITEM], 'old/draft' => $fresh, 'new/v1' => ['Item' => self::ITEM], 'new/v2' => $deprecated, 'new/draft' => $deprecated] as $path => $definitions) {
            $this->schema($definitions, $path);
        }
        file_put_contents($this->path('config.php'), '<?php return new Hertel\JsonSchemaToPhp\Config\Config("Acme", unreleased: "draft");');

        $tester = new CommandTester(new DiffCommand());
        $tester->execute(['old' => $this->path('old'), 'new' => $this->path('new'), '--config' => $this->path('config.php')]);

        $this->assertStringContainsString('`Item`: deprecated', $tester->getDisplay());
        $this->assertStringContainsString('`Fresh`: released, so it is not experimental anymore', $tester->getDisplay());
        $this->assertStringNotContainsString('Fresh::$a', $tester->getDisplay());
    }

    public function testDiffShowsWhatTheMergeHides(): void
    {
        $level = static fn (string ...$values): array => ['Level' => ['enum' => $values]];
        mkdir($this->path('old'));
        mkdir($this->path('new'));
        foreach (['old/v1' => $level('a', 'b', 'c'), 'old/v2' => $level('a', 'b', 'c'), 'new/v1' => $level('a', 'b', 'c'), 'new/v2' => $level('a', 'b')] as $path => $definitions) {
            $this->schema($definitions, $path);
        }

        $tester = new CommandTester(new DiffCommand());
        $tester->execute(['old' => $this->path('old'), 'new' => $this->path('new')]);

        $this->assertStringContainsString('only in revision v2: case removed', $tester->getDisplay());
    }

    public function testDiff(): void
    {
        $string = ['type' => 'string'];
        mkdir($this->path('old'));
        mkdir($this->path('new'));
        $old = [
            'Item' => ['type' => 'object', 'description' => 'An item.', 'properties' => ['a' => $string, 'b' => $string], 'required' => ['a']],
            'Dropped' => self::ITEM,
            'Described' => self::ITEM,
            'Level' => ['enum' => ['low', 'mid']],
        ];
        $new = [
            'Item' => ['type' => 'object', 'description' => 'An item.', 'properties' => ['a' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']], 'b' => $string, 'c' => $string], 'required' => ['a']],
            'Described' => [...self::ITEM, 'description' => 'New words, @somebody.'],
            'Level' => ['enum' => ['low', 'mid', 'high']],
            'Added' => self::ITEM,
        ];
        foreach (['old/v1' => $old, 'old/v2' => $old, 'new/v1' => $old, 'new/v2' => $new] as $revision => $definitions) {
            $this->schema($definitions, $revision);
        }

        $tester = new CommandTester(new DiffCommand());

        $this->assertSame(1, $tester->execute(['old' => $this->path('old'), 'new' => $this->path('new'), '--fail-on-breaking' => true]));
        $this->assertSame(<<<'EOF'
            ### Breaking (1)

            * `Item::$a`: type changed from `string` to `array<string, int>`

            ### Needs a look at hand-written code (1)

            * `Dropped`: kept, but not part of revision v2 anymore

            ### Additive (3)

            * `Item::$c`: optional property added
            * `Level::High`: case added
            * `Added`: class added

            <details><summary>Documentation only (1)</summary>

            `Described`

            </details>


            EOF, $tester->getDisplay());

        $this->assertSame(0, $tester->execute(['old' => $this->path('old'), 'new' => $this->path('old')]));
        $this->assertSame("No changes.\n", $tester->getDisplay());
    }
}
