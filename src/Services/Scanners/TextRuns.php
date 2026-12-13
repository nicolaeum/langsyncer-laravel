<?php

namespace Headwires\TranslatorClient\Services\Scanners;

/**
 * Finds the visible text of a Blade template as whole sentences: text that
 * runs across lines, inline elements (<strong>, <em>, <a>, <code>, <br>...)
 * and echoes is one run, so "Drop your <strong>whole</strong> directory"
 * is one candidate and not three fragments. A run ends at a block element,
 * a component, a directive, a translated echo or a masked piece of code.
 */
class TextRuns
{
    /**
     * Elements that sit inside a sentence.
     */
    private const INLINE = [
        'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'dfn', 'em', 'i', 'kbd', 'mark', 'q', 's',
        'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr',
    ];

    /**
     * Inline elements without a closing tag.
     */
    private const VOID = ['br', 'wbr'];

    /**
     * Inline elements whose content is code, not text.
     */
    private const CODE = ['code', 'kbd', 'samp', 'var'];

    private const DIRECTIVE = '(?<![\w@])@\w+(?![\w.]*\.\w)(?:[ \t]*(?<arguments>\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?&arguments))*\)))?';

    /**
     * The runs of a template.
     *
     * @param  string  $content  the file as it is
     * @param  string  $template  the same file with code and comments blanked
     * @return array<int, array{start: int, end: int, text: string, html: bool}>
     */
    public static function find(string $content, string $template): array
    {
        $runs = [];

        foreach (self::sequences(self::tokens($content, $template)) as $sequence) {
            foreach (self::process($sequence) as $run) {
                $runs[] = self::describe($content, $run);
            }
        }

        return array_values(array_filter($runs));
    }

    /**
     * The template as tokens: text, echo, open, close, void or break.
     *
     * @return array<int, array{type: string, start: int, end: int, name?: string}>
     */
    private static function tokens(string $content, string $template): array
    {
        $pattern = '/(?<echo>\{!!.*?!!\}|\{\{.*?\}\})|(?<directive>'.self::DIRECTIVE.')|(?<tag><(?<slash>\/?)(?<name>[A-Za-z][\w:.\-]*)(?<attributes>(?>"[^"]*"|\'[^\']*\'|\{\{.*?\}\}|\{!!.*?!!\}|@\w+(?:[ \t]*(?&arguments))?|[-=]>|[^"\'>{@\-=]+|[{@\-=])*)>)/s';
        preg_match_all($pattern, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $tokens = [];
        $position = 0;

        foreach ($matches as $match) {
            [$whole, $start] = $match[0];

            if ($start > $position) {
                array_push($tokens, ...self::textTokens($content, $template, $position, $start));
            }

            $end = $start + strlen($whole);
            $position = $end;

            if (($match['echo'][0] ?? '') !== '') {
                // An echo; a translated one ends the sentence.
                $translated = preg_match('/\b(__|trans|trans_choice|Lang::get)\s*\(|@lang/', $whole) === 1;
                $tokens[] = ['type' => $translated ? 'break' : 'echo', 'start' => $start, 'end' => $end];

                continue;
            }

            if (($match['tag'][0] ?? '') !== '') {
                $name = strtolower($match['name'][0]);
                $closing = $match['slash'][0] === '/';
                $attributes = $match['attributes'][0];

                // An inline element with behaviour (Alpine, Livewire, bound
                // attributes) is not part of a sentence to translate.
                $plain = ! preg_match('/(?:^|\s)(?:x-|@|:|wire:)/', $attributes);

                if (in_array($name, self::INLINE, true) && $plain) {
                    $tokens[] = [
                        'type' => in_array($name, self::VOID, true) ? 'void' : ($closing ? 'close' : 'open'),
                        'start' => $start,
                        'end' => $end,
                        'name' => $name,
                    ];

                    continue;
                }
            }

            $tokens[] = ['type' => 'break', 'start' => $start, 'end' => $end];
        }

        if ($position < strlen($template)) {
            array_push($tokens, ...self::textTokens($content, $template, $position, strlen($template)));
        }

        return $tokens;
    }

    /**
     * Text between tags, split where code was blanked out of the template
     * (a comment, a script, an Alpine value), which ends a sentence.
     */
    private static function textTokens(string $content, string $template, int $start, int $end): array
    {
        $tokens = [];
        $from = $start;
        $masked = false;

        for ($i = $start; $i < $end; $i++) {
            $isMasked = $template[$i] !== $content[$i];

            if ($isMasked !== $masked) {
                if ($i > $from) {
                    $tokens[] = self::textToken($content, $masked, $from, $i);
                }
                $from = $i;
                $masked = $isMasked;
            }
        }

        if ($end > $from) {
            $tokens[] = self::textToken($content, $masked, $from, $end);
        }

        return $tokens;
    }

    private static function textToken(string $content, bool $masked, int $start, int $end): array
    {
        $blank = trim(substr($content, $start, $end - $start)) === '';

        // Blank masked code (indentation inside a comment) is whitespace.
        return ['type' => $masked && ! $blank ? 'break' : 'text', 'start' => $start, 'end' => $end, 'blank' => $blank, 'text' => substr($content, $start, $end - $start)];
    }

    /**
     * The sequences of tokens between breaks.
     */
    private static function sequences(array $tokens): array
    {
        $sequences = [[]];

        foreach ($tokens as $token) {
            if ($token['type'] === 'break') {
                $sequences[] = [];
            } else {
                $sequences[count($sequences) - 1][] = $token;
            }
        }

        return array_filter($sequences);
    }

    /**
     * Trim a sequence to its text, split it where its inline elements do
     * not balance, and drop an element that wraps all of it.
     *
     * @return array<int, array<int, array>>
     */
    private static function process(array $sequence): array
    {
        $sequence = self::trim($sequence);

        if ($sequence === []) {
            return [];
        }

        // Elements that open and do not close in the run (or the other way
        // round) end the sentence there.
        $stack = [];
        $unbalanced = [];

        foreach ($sequence as $index => $token) {
            if ($token['type'] === 'open') {
                $stack[] = $index;
            } elseif ($token['type'] === 'close') {
                if ($stack !== [] && $sequence[end($stack)]['name'] === $token['name']) {
                    array_pop($stack);
                } else {
                    $unbalanced[] = $index;
                }
            }
        }

        $unbalanced = array_merge($unbalanced, $stack);

        if ($unbalanced !== []) {
            $parts = [[]];

            foreach ($sequence as $index => $token) {
                if (in_array($index, $unbalanced, true)) {
                    $parts[] = [];
                } else {
                    $parts[count($parts) - 1][] = $token;
                }
            }

            return array_merge(...array_map(fn (array $part): array => self::process($part), array_filter($parts)));
        }

        // <strong>Note</strong>: the element around the whole text is not
        // part of it.
        while (count($sequence) >= 2 && $sequence[0]['type'] === 'open' && self::matchingClose($sequence, 0) === count($sequence) - 1) {
            // <code>php artisan migrate</code> on its own is a code sample.
            if (in_array($sequence[0]['name'], self::CODE, true)) {
                return [];
            }

            $sequence = self::trim(array_slice($sequence, 1, -1));
        }

        if ($sequence === []) {
            return [];
        }

        // Elements side by side with no text between them are separate
        // labels (<span>Name</span><span>Type</span>, an icon and a menu
        // label, a breadcrumb), not one sentence; an empty element (an
        // icon, a placeholder for a number) ends the text too.
        $children = self::topLevelChildren($sequence);

        if ($children !== null) {
            return array_merge(...array_map(fn (array $child): array => self::process($child), $children));
        }

        return [$sequence];
    }

    /**
     * The elements and text pieces at the top of a run, when the run must
     * be split into them: when no text sits at the top level, or when an
     * element in it is empty. Null when the run is one sentence.
     */
    private static function topLevelChildren(array $sequence): ?array
    {
        $children = [];
        $topText = false;
        $empty = false;
        $count = count($sequence);

        for ($i = 0; $i < $count; $i++) {
            $token = $sequence[$i];

            if ($token['type'] === 'open') {
                $close = self::matchingClose($sequence, $i);
                $inner = array_slice($sequence, $i + 1, $close - $i - 1);
                $empty = $empty || array_filter($inner, fn (array $t): bool => ! ($t['type'] === 'text' && $t['blank'])) === [];
                $children[] = array_slice($sequence, $i, $close - $i + 1);
                $i = $close;

                continue;
            }

            if ($token['type'] === 'text' && ! $token['blank'] && preg_match('/\p{L}/u', $token['text'] ?? '')) {
                $topText = true;
            }

            $children[] = [$token];
        }

        $elements = count(array_filter($children, fn (array $child): bool => $child[0]['type'] === 'open'));

        $pieces = count(array_filter($children, fn (array $child): bool => ! ($child[0]['type'] === 'text' && $child[0]['blank'])));

        if ($empty || (! $topText && $elements >= 1 && $pieces >= 2)) {
            return array_values(array_filter($children, fn (array $child): bool => ! ($child[0]['type'] === 'open' && count($child) <= 2 && ! array_filter($child, fn ($t) => $t['type'] === 'text' && ! $t['blank']))));
        }

        return null;
    }

    /**
     * Drop whitespace, line breaks and dangling tags at both ends.
     */
    private static function trim(array $sequence): array
    {
        $blank = fn (array $token): bool => $token['type'] === 'text' && ($token['blank'] ?? false);

        do {
            $count = count($sequence);

            while ($sequence !== [] && (($first = $sequence[0])['type'] === 'void' || $first['type'] === 'close' || $blank($first))) {
                array_shift($sequence);
            }

            while ($sequence !== [] && (($last = end($sequence))['type'] === 'void' || $last['type'] === 'open' || $blank($last))) {
                array_pop($sequence);
            }
        } while (count($sequence) !== $count);

        return array_values($sequence);
    }

    private static function matchingClose(array $sequence, int $open): ?int
    {
        $depth = 0;

        for ($i = $open, $count = count($sequence); $i < $count; $i++) {
            if ($sequence[$i]['type'] === 'open' && $sequence[$i]['name'] === $sequence[$open]['name']) {
                $depth++;
            } elseif ($sequence[$i]['type'] === 'close' && $sequence[$i]['name'] === $sequence[$open]['name']) {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * The run as a candidate: its span, its text with whitespace collapsed,
     * and whether it keeps inline HTML. A run with no letters outside code
     * elements and echoes is not text.
     */
    private static function describe(string $content, array $run): ?array
    {
        $start = $run[0]['start'];
        $end = end($run)['end'];

        // The span starts and ends on the text, not on the line breaks and
        // indentation around it.
        $span = substr($content, $start, $end - $start);
        $start += strlen($span) - strlen(ltrim($span));
        $end -= strlen($span) - strlen(rtrim($span));
        $visible = '';
        $inCode = 0;
        $html = false;

        foreach ($run as $token) {
            if ($token['type'] === 'open' || $token['type'] === 'close' || $token['type'] === 'void') {
                $html = true;

                if (in_array($token['name'], self::CODE, true)) {
                    $inCode += $token['type'] === 'open' ? 1 : -1;
                }
            } elseif ($token['type'] === 'text' && $inCode === 0) {
                $visible .= ' '.substr($content, $token['start'], $token['end'] - $token['start']);
            }
        }

        if (! preg_match('/\p{L}/u', html_entity_decode($visible, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            return null;
        }

        $text = trim(preg_replace('/\s+/u', ' ', substr($content, $start, $end - $start)));

        return [
            'start' => $start,
            'end' => $end,
            // Without markup the text is what the user reads; with it, the
            // HTML source the translation keeps.
            'text' => $html ? $text : html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'html' => $html,
        ];
    }
}
