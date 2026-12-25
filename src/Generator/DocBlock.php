<?php

namespace Hertel\JsonSchemaToPhp\Generator;

/**
 * @internal
 */
final class DocBlock
{
    /**
     * @param list<string> $definitions names a `{@link}` can point to
     */
    public function __construct(
        private readonly array $definitions = [],
    ) {
    }

    /**
     * @param list<string> $tags
     */
    public function render(string $text, array $tags = [], string $indent = '', bool $short = false): string
    {
        $text = $this->clean($text);
        $tags = $this->separate($tags);
        $lines = '' === $text ? [] : explode("\n", $text);

        if ([] !== $tags) {
            $lines = [...$lines, ...[] === $lines ? [] : [''], ...explode("\n", implode("\n", $tags))];
        }

        if ([] === $lines) {
            return '';
        }

        // last, on complete lines, so that nothing removed later can bring the end of the comment back
        $lines = array_map(static fn (string $line): string => str_replace('*/', '*\/', (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $line)), $lines);

        if ($short && 1 === \count($lines)) {
            return \sprintf("%s/** %s */\n", $indent, $lines[0]);
        }

        $doc = $indent."/**\n";
        foreach ($lines as $line) {
            $doc .= rtrim($indent.' * '.$line)."\n";
        }

        return $doc.$indent." */\n";
    }

    /**
     * Puts an empty line between the type and what else is said about an element.
     *
     * @param list<string> $tags
     *
     * @return list<string>
     */
    private function separate(array $tags): array
    {
        $separated = [];
        foreach ($tags as $i => $tag) {
            if (0 < $i && (str_starts_with($tags[$i - 1], '@var') || \in_array($tags[$i - 1], ['@final', '@internal'], true)) && '' !== $tag) {
                $separated[] = '';
            }
            $separated[] = $tag;
        }

        return $separated;
    }

    private function clean(string $text): string
    {
        $text = (string) preg_replace_callback('/{@link\s+([^}|\s]+)(?:\s*\|\s*|\s+)?([^}]*)}/', $this->renderLink(...), $text);
        // anything else that looks like a tag would be read as one
        $text = (string) preg_replace('/^(\s*)@/m', '$1\\@', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $text));

        $paragraphs = explode("\n\n", trim((string) preg_replace('/[ \t]+$/m', '', $text)), 2);

        // the first paragraph is the summary, which ends like a sentence
        if ('' !== $paragraphs[0] && 1 !== preg_match('/[.:!?]$/', $paragraphs[0])) {
            $paragraphs[0] .= '.';
        }

        return implode("\n\n", $paragraphs);
    }

    /**
     * @param array<string> $match
     */
    private function renderLink(array $match): string
    {
        [, $target, $label] = $match;

        // generators of JSON Schema tend to lose the separator: `{@link ElicitRequestelicitation/create}`
        if ('' === $label && !\in_array($target, $this->definitions, true)) {
            $names = array_filter($this->definitions, static fn (string $name): bool => str_starts_with($target, $name));
            usort($names, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
            $rest = substr($target, \strlen($names[0] ?? ''));
            $label = 1 === preg_match('/^[a-z`]/', $rest) ? $rest : $target;
        }

        return '`'.trim('' === $label ? $target : $label, '` ').'`';
    }
}
