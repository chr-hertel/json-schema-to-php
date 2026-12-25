<?php

namespace Hertel\JsonSchemaToPhp\Console;

use Hertel\JsonSchemaToPhp\Compiler;
use Hertel\JsonSchemaToPhp\Config\Config;
use Hertel\JsonSchemaToPhp\Exception\ExceptionInterface;
use Hertel\JsonSchemaToPhp\Writer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class GenerateCommand extends Command
{
    public function __construct()
    {
        parent::__construct('generate');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generates PHP classes from a JSON Schema')
            ->addArgument('schema', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The schema file; several files, or a directory of them, are revisions of one schema, from the oldest to the newest')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Directory the target namespace maps to')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'The target namespace')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'PHP file that returns a '.Config::class.', instead of --namespace')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing, and fail if a file is not up to date')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $directory = $input->getOption('output');
        $namespace = $input->getOption('namespace');
        $configFile = $input->getOption('config');

        if (!\is_string($directory) || \is_string($namespace) === \is_string($configFile)) {
            $io->error('Pass --output, and either --namespace or --config.');

            return self::INVALID;
        }

        /** @var non-empty-list<string> $paths */
        $paths = $input->getArgument('schema');

        try {
            $writer = new Writer(rtrim($directory, '/'));
            $config = \is_string($configFile) ? SchemaFiles::config($configFile) : new Config(trim((string) $namespace, '\\'));
            $files = (new Compiler($config))->compile(SchemaFiles::resolve($paths), $writer->order());
        } catch (ExceptionInterface $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        if ($input->getOption('check')) {
            $outdated = $writer->outdated($files);
            if ([] !== $outdated) {
                $io->error('These files are not up to date:');
                $io->listing($outdated);

                return self::FAILURE;
            }

            $io->success(\sprintf('All %d files are up to date.', \count($files)));

            return self::SUCCESS;
        }

        try {
            $writer->write($files);
        } catch (ExceptionInterface $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->success(\sprintf('Generated %d files in "%s".', \count($files), $directory));

        return self::SUCCESS;
    }
}
