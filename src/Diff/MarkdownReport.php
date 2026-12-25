<?php

namespace Hertel\JsonSchemaToPhp\Diff;

/**
 * Lists changes for a pull request. Everything that comes from the schema is put into code spans.
 *
 * @internal
 */
final class MarkdownReport
{
    private const HEADINGS = [
        'breaking' => 'Breaking',
        'manual' => 'Needs a look at hand-written code',
        'additive' => 'Additive',
        'documentation' => 'Documentation only',
    ];

    /**
     * @param list<Change> $changes
     * @param string       $namespace prefix to leave out of class names
     */
    public function render(array $changes, string $namespace = ''): string
    {
        $report = '';
        foreach (Impact::cases() as $impact) {
            $ofImpact = array_filter($changes, static fn (Change $change): bool => $impact === $change->impact);
            if ([] === $ofImpact) {
                continue;
            }

            if (Impact::Documentation === $impact) {
                $subjects = array_map(fn (Change $change): string => $this->code($change->subject, $namespace), $ofImpact);
                $report .= \sprintf("<details><summary>%s (%d)</summary>\n\n%s\n\n</details>\n\n", self::HEADINGS[$impact->value], \count($ofImpact), implode(', ', $subjects));
                continue;
            }

            $report .= \sprintf("### %s (%d)\n\n", self::HEADINGS[$impact->value], \count($ofImpact));
            foreach ($ofImpact as $change) {
                $report .= \sprintf("* %s: %s\n", $this->code($change->subject, $namespace), $this->shorten($change->message, $namespace));
            }
            $report .= "\n";
        }

        return '' === $report ? "No changes.\n" : $report;
    }

    private function code(string $text, string $namespace): string
    {
        return '`'.preg_replace('/[`\s]+/', ' ', $this->shorten($text, $namespace)).'`';
    }

    private function shorten(string $text, string $namespace): string
    {
        return '' === $namespace ? $text : str_replace($namespace.'\\', '', $text);
    }
}
