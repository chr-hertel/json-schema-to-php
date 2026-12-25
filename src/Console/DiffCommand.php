<?php

namespace Hertel\JsonSchemaToPhp\Console;

use Hertel\JsonSchemaToPhp\Compiler;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Diff\Change;
use Hertel\JsonSchemaToPhp\Diff\ChangeDetector;
use Hertel\JsonSchemaToPhp\Diff\Impact;
use Hertel\JsonSchemaToPhp\Diff\MarkdownReport;
use Hertel\JsonSchemaToPhp\Exception\ExceptionInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class DiffCommand extends Command
{
    public function __construct()
    {
        parent::__construct('diff');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Lists as Markdown what a changed schema means for the generated classes')
            ->addArgument('old', InputArgument::REQUIRED, 'The schema file before the change, or the directory with its revisions')
            ->addArgument('new', InputArgument::REQUIRED, 'The schema file after the change, or the directory with its revisions')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'PHP file that returns a '.Config::class)
            ->addOption('fail-on-breaking', null, InputOption::VALUE_NONE, 'Exit with a status other than 0 if there are breaking changes')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = (new SymfonyStyle($input, $output))->getErrorStyle();
        $configFile = $input->getOption('config');
        $old = $input->getArgument('old');
        $new = $input->getArgument('new');
        \assert(\is_string($old) && \is_string($new));

        try {
            $config = \is_string($configFile) ? SchemaFiles::config($configFile) : new Config('App');
            $compiler = new Compiler($config);
            $detector = new ChangeDetector($config);
            [$old, $new] = [SchemaFiles::resolve([$old]), SchemaFiles::resolve([$new])];

            $changes = [
                ...$detector->compareRevisions($old, $new),
                ...$detector->compare($compiler->model($old), $compiler->model($new)),
            ];
            if (\is_array($old) && \is_array($new)) {
                $revision = array_key_last($new);
                $changes = [...$changes, ...$detector->compareNewest($compiler->model($old[array_key_last($old)]), $compiler->model($new[$revision]), (string) $revision, $changes)];
            }

            $documents = [$compiler->merge($old), $compiler->merge($new)];
            $changes = [...$changes, ...$detector->compareOverridden(...$documents), ...$detector->compareUnmanaged(...$documents)];
        } catch (ExceptionInterface $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $output->write((new MarkdownReport())->render($changes, $config->namespace), false, OutputInterface::OUTPUT_RAW);

        $breaking = array_filter($changes, static fn (Change $change): bool => Impact::Breaking === $change->impact);

        return $input->getOption('fail-on-breaking') && [] !== $breaking ? self::FAILURE : self::SUCCESS;
    }
}
