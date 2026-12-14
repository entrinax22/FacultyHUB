<?php

namespace App\Services;

use Smalot\PdfParser\Document;

/**
 * Repairs the layout of imported text. Code gets the line breaks and
 * indentation of the PDF page; wrapped sentences are joined again. Only
 * whitespace changes.
 */
class PdfCodeLayout
{
    /** @return list<array{x: float, text: string}> */
    public function lines(Document $document): array
    {
        $lines = [];

        foreach ($document->getPages() as $page) {
            $y = null;

            foreach ($page->getDataTm() as [$matrix, $text]) {
                if (trim($text) === '') {
                    continue;
                }

                if ($y === null || abs((float) $matrix[5] - $y) > 1) {
                    $y = (float) $matrix[5];
                    $lines[] = ['x' => (float) $matrix[4], 'text' => $text];
                } else {
                    $lines[array_key_last($lines)]['text'] .= $text;
                }
            }
        }

        // Page numbers would split a block that continues on the next page.
        return array_values(array_filter(
            $lines,
            fn ($line) => preg_match('/^\s*\d+\s*\/\s*\d+\s*$/', $line['text']) !== 1
        ));
    }

    /**
     * The code as a fenced block with its original layout, or the text
     * unchanged when it is not code from the PDF or is already laid out.
     *
     * @param  list<array{x: float, text: string}>  $lines
     */
    public function restore(string $text, array $lines): string
    {
        $needle = $this->squash(str_replace('```', '', $text));

        if ($needle === '') {
            return $text;
        }

        $layouts = [];

        foreach ($this->find($needle, $lines) as $block) {
            if (count($block) >= 2 && $this->looksLikeCodeBlock($block, $lines)) {
                $code = $this->indent($block);
                $layouts[implode("\n", $code)] = $code;
            }
        }

        // The same words with different indentation cannot be told apart.
        if (count($layouts) !== 1) {
            return $text;
        }

        $code = reset($layouts);

        // Keep correct code as it is, including its blank lines.
        $current = array_values(array_filter(
            array_map('rtrim', explode("\n", str_replace(['```', "\r"], '', $text))),
            fn ($line) => $line !== ''
        ));

        return $current === $code ? $text : "```\n".implode("\n", $code)."\n```";
    }

    /** Restores the fenced blocks of a question and joins its sentences. */
    public function repairQuestion(string $text, array $lines): string
    {
        $parts = preg_split('/(```.*?```)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            $parts[$index] = $index % 2 === 1
                ? $this->restore($part, $lines)
                : $this->unwrap($part);
        }

        return implode('', $parts);
    }

    /**
     * Joins lines that were only broken by the page width. A break stays
     * after a finished sentence, before a list item and around code.
     */
    public function unwrap(string $text): string
    {
        if (str_contains($text, '```')) {
            return $text;
        }

        $code = '/^(\s{2,}\S|\s*[\w.\[\]]+\s*[+\-*\/]?=\s|\s*[\w.]+\(.*\)\s*$|\s*(def|class)\s.*:|\s*(from\s+[\w.]+\s+)?import\s+\w+\s*$)|[;{}]\s*$/';
        $listItem = '/^\s*([-•*]\s|\(?(\d+|[A-Za-z]|[IVX]+)[.)]\s)/u';
        $lines = preg_split('/\r?\n/', $text);
        $joined = array_shift($lines);
        $previous = $joined;

        foreach ($lines as $line) {
            $keep = trim($previous) === '' || trim($line) === ''
                || preg_match('/[.?!]["\')]*\s*$/', $previous) === 1
                // A colon mid-sentence ("writes if x > 1:") is a wrap.
                || preg_match('/:\s*$/', $previous) === 1 && preg_match('/^\s*\p{Ll}/u', $line) !== 1
                || preg_match($listItem, $line) === 1
                || preg_match($code, $previous) === 1
                || preg_match($code, $line) === 1;

            $joined = $keep ? $joined."\n".$line : rtrim($joined).' '.ltrim($line);
            $previous = $line;
        }

        return $joined;
    }

    /**
     * Each distinct left position is one indentation level.
     *
     * @return list<string>
     */
    private function indent(array $block): array
    {
        $levels = array_values(array_unique(array_map(fn ($line) => (int) round($line['x']), $block)));
        sort($levels);

        return array_map(
            fn ($line) => str_repeat('    ', (int) array_search((int) round($line['x']), $levels, true)).trim($line['text']),
            $block
        );
    }

    /**
     * Every run of whole lines that spells the needle, ignoring whitespace.
     * Code cannot open deeper than its later lines, so a run that does is
     * the inside of a larger block (under "try:", for example).
     */
    private function find(string $needle, array $lines): array
    {
        $squashed = array_map(fn ($line) => $this->squash($line['text']), $lines);
        $matches = [];

        foreach ($squashed as $start => $first) {
            $joined = '';

            for ($end = $start; $end < count($lines); $end++) {
                $joined .= $squashed[$end];

                if ($joined === $needle) {
                    $block = array_slice($lines, $start, $end - $start + 1);

                    if (round($block[0]['x']) <= min(array_map(fn ($line) => round($line['x']), $block))) {
                        $matches[] = $block;
                    }

                    break;
                }

                if (! str_starts_with($needle, $joined)) {
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * Wrapped sentences also span lines, so a block must be indented or set
     * in from the page margin, and mostly contain code punctuation.
     */
    private function looksLikeCodeBlock(array $block, array $lines): bool
    {
        $margins = array_count_values(array_map(fn ($line) => (int) round($line['x']), $lines));
        arsort($margins);
        $margin = array_key_first($margins);

        $positions = array_map(fn ($line) => (int) round($line['x']), $block);
        $coded = array_filter($block, fn ($line) => preg_match('/[()\[\]{}=:;+*#]|^\s*(def|class|return|pass|import|from)\b/', $line['text']) === 1);

        return (max($positions) > min($positions) || min($positions) > $margin)
            && count($coded) * 2 >= count($block);
    }

    private function squash(string $text): string
    {
        return preg_replace('/\s+/u', '', $text) ?? '';
    }
}
