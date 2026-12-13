<?php

namespace Headwires\TranslatorClient\Services;

use Headwires\TranslatorClient\Services\Scanners\PhpStrings;
use Illuminate\Support\Facades\File;

/**
 * Replaces approved texts in the source files with translation calls. Each
 * occurrence is rewritten for where it sits, so the result is always valid:
 *
 * - visible text between tags: Save → {{ __('key') }}
 * - an attribute or component prop: label="Name" → label="{{ __('key') }}"
 * - a PHP string (a class, an echo, a directive, a bound :prop):
 *   'Saved' → __('key')
 * - a JavaScript string (Alpine, event handlers):
 *   'Saved' → {{ \Illuminate\Support\Js::from(__('key')) }}
 *
 * What cannot be rewritten safely is left as it is and reported: strings in
 * PHP attributes, constants and defaults (#[Title('...')]), where a call is
 * not allowed; text inside scripts, styles and comments; and placeholders
 * whose values cannot be told from the original text.
 */
class FileRewriter
{
    /**
     * A Blade directive with its arguments (see BladeScanner).
     */
    private const DIRECTIVE_CALL = '(?<![\w@])@\w+(?![\w.]*\.\w)(?:[ \t]*(\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?1))*\)))?';

    /**
     * Event handler attributes, whose value is JavaScript.
     */
    private const EVENT_HANDLER = '/^on[a-z]+$/i';

    private const UNMATCHED_PLACEHOLDERS = 'The placeholders of the translation could not be matched with the text in the file.';

    /**
     * Apply translation changes to source files.
     *
     * @return array{files: array<string, array>, total_changes: int, success: bool, applied: array<string, int>, skipped: array<int, array>}
     */
    public function apply(array $changes): array
    {
        $results = [
            'files' => [],
            'total_changes' => 0,
            'success' => true,
            // Occurrences rewritten per review id.
            'applied' => [],
            // Locations left as they were, and why.
            'skipped' => [],
        ];

        $byFile = [];
        foreach ($changes as $change) {
            foreach ($change['locations'] ?? [] as $location) {
                $byFile[$location['file']][] = [
                    'line' => (int) $location['line'],
                    'key' => $change['key'],
                    'value' => $change['value'],
                    'final_value' => $change['final_value'] ?? $change['value'],
                    'params' => $change['params'] ?? [],
                    'review_id' => $change['id'],
                ];
            }
        }

        foreach ($byFile as $filePath => $fileChanges) {
            $absolutePath = str_starts_with($filePath, '/') ? $filePath : base_path($filePath);

            if (! File::exists($absolutePath)) {
                $results['files'][$filePath] = ['success' => false, 'error' => 'File not found', 'changes' => 0];
                $results['success'] = false;

                continue;
            }

            try {
                $content = File::get($absolutePath);
                $edits = [];

                foreach ($fileChanges as $change) {
                    [$found, $reason] = $this->editsFor($content, $absolutePath, $change);

                    if ($found === []) {
                        $results['skipped'][] = [
                            'file' => $filePath,
                            'line' => $change['line'],
                            'key' => $change['key'],
                            'review_id' => $change['review_id'],
                            'reason' => $reason,
                        ];

                        continue;
                    }

                    foreach ($found as $edit) {
                        $edits[$edit['start']] = $edit + ['review_id' => $change['review_id']];
                    }
                }

                // From the end of the file back, so earlier offsets hold.
                krsort($edits);
                $applied = 0;

                foreach ($edits as $edit) {
                    $content = substr_replace($content, $edit['replacement'], $edit['start'], $edit['length']);
                    $results['applied'][$edit['review_id']] = ($results['applied'][$edit['review_id']] ?? 0) + 1;
                    $applied++;
                }

                if ($applied > 0) {
                    File::put($absolutePath, $content);
                }

                $results['files'][$filePath] = ['success' => true, 'changes' => $applied];
                $results['total_changes'] += $applied;
            } catch (\Throwable $e) {
                $results['files'][$filePath] = ['success' => false, 'error' => $e->getMessage(), 'changes' => 0];
                $results['success'] = false;
            }
        }

        return $results;
    }

    /**
     * The replacements for one change on its line, or none and why.
     *
     * @return array{0: array<int, array{start: int, length: int, replacement: string}>, 1: ?string}
     */
    private function editsFor(string $content, string $path, array $change): array
    {
        $lineStart = $this->lineStart($content, $change['line']);

        if ($lineStart === null) {
            return [[], 'The line is not in the file any more.'];
        }

        $phpEnd = str_ends_with($path, '.blade.php') ? $this->openingPhpBlockEnd($content) : strlen($content);

        // A PHP file, or the class at the top of a single-file component.
        if ($lineStart < $phpEnd) {
            return $this->phpEdits(substr($content, 0, $phpEnd), $change);
        }

        return $this->bladeEdits($content, $lineStart, $change);
    }

    /**
     * @return array{0: array, 1: ?string}
     */
    private function phpEdits(string $code, array $change): array
    {
        $edits = [];
        $reason = 'The text was not found on that line.';

        foreach (PhpStrings::find($code) as $string) {
            // A whole concatenation ("{$user->name}'s Team") is replaced
            // from its first part to its last.
            $chain = $string['chain'];

            if ($chain !== null && $chain['first'] && $chain['text'] === $change['value']) {
                $string['position'] = $chain['start'];
                $string['length'] = $chain['end'] - $chain['start'];
                $string['text'] = $chain['text'];
                $string['raw'] = '"'.$chain['text'].'"';
                $string['quote'] = 'chain';
            }

            if ($string['line'] !== $change['line'] || $string['text'] !== $change['value']) {
                continue;
            }

            if ($string['constant']) {
                $reason = 'The text is in a PHP attribute, constant or default value, where __() cannot be called: translate it by hand (for a Livewire #[Title], set ->title(__(\'...\')) in render()).';

                continue;
            }

            $arguments = $this->arguments($change, match ($string['quote']) {
                '"' => 'php',
                'chain' => 'chain',
                default => 'literal',
            });

            if ($arguments === null) {
                $reason = self::UNMATCHED_PLACEHOLDERS;

                continue;
            }

            if ($this->isInterpolated($string['raw']) && $arguments === '') {
                $reason = 'The string has variables in it and the translation has no placeholders for them.';

                continue;
            }

            $edits[] = ['start' => $string['position'], 'length' => $string['length'], 'replacement' => $this->phpCall($change['key'], $arguments)];
        }

        return [$edits, $edits === [] ? $reason : null];
    }

    /**
     * @return array{0: array, 1: ?string}
     */
    private function bladeEdits(string $content, int $lineStart, array $change): array
    {
        $lineEnd = strpos($content, "\n", $lineStart);
        $lineEnd = $lineEnd === false ? strlen($content) : $lineEnd;
        $regions = $this->regions($content);
        $text = $change['value'];
        $edits = [];
        $reason = 'The text was not found on that line.';

        $html = $this->hasMarkup($text);

        foreach ($this->occurrences($content, $text, $lineStart, $lineEnd) as [$at, $end]) {
            $region = $this->regionAt($regions, $at, $end);

            // A sentence with inline markup is HTML: its translation keeps
            // the markup and is printed raw, with its echoes escaped.
            if ($html) {
                if ($region !== null || $this->isBoundedByLetters($content, $at, $end) || $this->cutsThroughCode($regions, $at, $end)) {
                    $reason = 'The text with markup is not whole on that line.';

                    continue;
                }

                $arguments = $this->arguments($change, 'html');

                if ($arguments === null) {
                    $reason = self::UNMATCHED_PLACEHOLDERS;

                    continue;
                }

                $edits[] = ['start' => $at, 'length' => $end - $at, 'replacement' => '{!! '.$this->phpCall($change['key'], $arguments).' !!}'];

                continue;
            }

            if ($region === null) {
                // Text between tags, as a whole word or phrase, that does not
                // cut through code (") }}/1k" ends inside an echo).
                if ($this->isBoundedByLetters($content, $at, $end) || $this->cutsThroughCode($regions, $at, $end)) {
                    continue;
                }

                $arguments = $this->arguments($change, 'blade');

                if ($arguments === null) {
                    $reason = self::UNMATCHED_PLACEHOLDERS;

                    continue;
                }

                $edits[] = ['start' => $at, 'length' => $end - $at, 'replacement' => '{{ '.$this->phpCall($change['key'], $arguments).' }}'];

                continue;
            }

            if ($region['type'] === 'skip') {
                $reason = 'The text is inside a script, a style or a comment.';

                continue;
            }

            if ($region['type'] === 'php' || $region['type'] === 'js') {
                $literal = $this->literalAround($content, $at, $end, $region);

                if ($literal === null || $this->cutsThroughCode($regions, $literal[0], $literal[1])) {
                    $reason = 'The text is part of a longer string in code.';

                    continue;
                }

                $quote = $content[$literal[0]];
                $arguments = $this->arguments($change, $region['type'] === 'js' ? 'blade' : ($quote === '"' ? 'php' : 'literal'));

                if ($arguments === null) {
                    $reason = self::UNMATCHED_PLACEHOLDERS;

                    continue;
                }

                if ($region['type'] === 'php') {
                    $edits[] = ['start' => $literal[0], 'length' => $literal[1] - $literal[0], 'replacement' => $this->phpCall($change['key'], $arguments)];
                } elseif ($region['quote'] === '"') {
                    $edits[] = ['start' => $literal[0], 'length' => $literal[1] - $literal[0], 'replacement' => '{{ \Illuminate\Support\Js::from('.$this->phpCall($change['key'], $arguments).') }}'];
                } else {
                    $reason = 'The text is in JavaScript inside a single-quoted attribute.';
                }

                continue;
            }

            // A plain attribute value: label="Name" or title="Legal notice - ...".
            if ($this->isBoundedByLetters($content, $at, $end)) {
                continue;
            }

            $arguments = $this->arguments($change, 'blade');

            if ($arguments === null) {
                $reason = self::UNMATCHED_PLACEHOLDERS;

                continue;
            }

            $edits[] = ['start' => $at, 'length' => $end - $at, 'replacement' => '{{ '.$this->phpCall($change['key'], $arguments).' }}'];
        }

        return [$edits, $edits === [] ? $reason : null];
    }

    /**
     * Where the code and the attributes of a template are, by byte offset:
     * php (echoes, directive arguments, PHP blocks, bound component props),
     * js (Alpine and event handler attributes, Alpine bound attributes),
     * attribute (plain attribute values) and skip (comments, scripts,
     * styles, code samples). Anything else is text.
     *
     * @return array<int, array{start: int, end: int, type: string, quote?: string}>
     */
    private function regions(string $content): array
    {
        $regions = [];
        $add = function (string $pattern, string $type) use ($content, &$regions): void {
            preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$match, $offset]) {
                if ($this->regionAt($regions, $offset) === null) {
                    $regions[] = ['start' => $offset, 'end' => $offset + strlen($match), 'type' => $type];
                }
            }
        };

        $add('/\{\{--.*?--\}\}|<!--.*?-->/s', 'skip');
        $add('/<(script|style|pre)\b.*?(?:<\/\1\s*>|\z)/is', 'skip');
        $add('/<\?(?:php\b|=).*?(?:\?>|\z)/s', 'php');
        $add('/(?<![\w@])@php\b(?!\s*\().*?(?:@endphp\b|\z)/s', 'php');
        $add('/\{!!.*?!!\}|\{\{.*?\}\}/s', 'php');
        $add('/'.self::DIRECTIVE_CALL.'/s', 'php');

        // Attributes inside tags.
        preg_match_all('/<([A-Za-z][\w:.\-]*)((?>"[^"]*"|\'[^\']*\'|[^"\'>]+)*)>/s', $content, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($tags as $tag) {
            if ($this->regionAt($regions, $tag[0][1]) !== null) {
                continue;
            }

            $component = str_starts_with($tag[1][0], 'x-') || str_contains($tag[1][0], ':');
            $attributesStart = $tag[2][1];

            preg_match_all('/([^\s=\/>]+)\s*=\s*("([^"]*)"|\'([^\']*)\')/s', $tag[2][0], $attributes, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

            foreach ($attributes as $attribute) {
                $name = $attribute[1][0];
                $quote = $attribute[2][0][0];
                $valueStart = $attributesStart + $attribute[2][1] + 1;
                $valueEnd = $valueStart + strlen($attribute[2][0]) - 2;

                $type = match (true) {
                    str_starts_with($name, ':') || str_starts_with($name, 'x-bind:') => $component ? 'php' : 'js',
                    str_starts_with($name, 'x-') || str_starts_with($name, '@') || preg_match(self::EVENT_HANDLER, $name) === 1 => 'js',
                    default => 'attribute',
                };

                $regions[] = ['start' => $valueStart, 'end' => $valueEnd, 'type' => $type, 'quote' => $quote];
            }

            // The rest of the tag (its name, unquoted values) is not text.
            $regions[] = ['start' => $tag[0][1], 'end' => $tag[0][1] + strlen($tag[0][0]), 'type' => 'tag'];
        }

        return $regions;
    }

    /**
     * The innermost region at an offset: attribute values come before the
     * tag that holds them, echoes in an attribute value before the value.
     */
    private function regionAt(array $regions, int $offset, ?int $end = null): ?array
    {
        $found = null;
        $end ??= $offset + 1;

        foreach ($regions as $region) {
            // The region must hold the whole text: "{{ $name }} logo" in an
            // attribute starts in an echo but is the attribute's text.
            if ($offset >= $region['start'] && $end <= $region['end']) {
                if ($found === null || ($region['end'] - $region['start']) < ($found['end'] - $found['start'])) {
                    $found = $region;
                }
            }
        }

        if ($found !== null && $found['type'] === 'tag') {
            return ['type' => 'skip'] + $found;
        }

        // An echo inside a plain attribute value is PHP.
        if ($found !== null && $found['type'] === 'attribute') {
            foreach ($regions as $region) {
                if ($region['type'] === 'php' && $offset >= $region['start'] && $end <= $region['end']) {
                    return $region;
                }
            }
        }

        return $found;
    }

    /**
     * The whole string literal the text is, quotes included, or null when
     * the text is only part of a literal.
     *
     * @return array{0: int, 1: int}|null
     */
    private function literalAround(string $content, int $start, int $end, array $region): ?array
    {
        $quote = $content[$start - 1] ?? '';

        if (($quote !== "'" && $quote !== '"') || ($content[$end] ?? '') !== $quote) {
            return null;
        }

        // The quotes of the attribute itself are not a literal.
        if (isset($region['quote']) && $quote === $region['quote'] && $start - 1 < $region['start']) {
            return null;
        }

        return [$start - 1, $end + 1];
    }

    /**
     * Where the text starts on the line, as [start, end] offsets. The text
     * is matched with any whitespace between its words (it may run over
     * several lines), and plain text also with its HTML entities (&amp;).
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function occurrences(string $content, string $text, int $lineStart, int $lineEnd): array
    {
        $entities = ['&' => '(?:&|&amp;)', '"' => '(?:"|&quot;)', "'" => "(?:'|&\\#0?39;|&apos;)", '<' => '(?:<|&lt;)', '>' => '(?:>|&gt;)', "\u{a0}" => '(?:\x{a0}|&nbsp;)'];
        $plain = ! $this->hasMarkup($text);
        $words = preg_split('/\s+/u', trim($text));
        $pattern = implode('\s+', array_map(function (string $word) use ($plain, $entities): string {
            if (! $plain) {
                return preg_quote($word, '/');
            }

            // Each character that may be written as an entity in the source
            // matches either way.
            $parts = preg_split('/([&"\'<>\x{a0}])/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE);

            return implode('', array_map(fn (string $part, int $index): string => $index % 2 === 1 ? $entities[$part] : preg_quote($part, '/'), $parts, array_keys($parts)));
        }, $words));

        // Spaces at the ends are part of a string literal ('Week ').
        $pattern = (preg_match('/^\s/u', $text) ? '\s+' : '').$pattern.(preg_match('/\s$/u', $text) ? '\s+' : '');
        $found = [];

        if (preg_match_all('/'.$pattern.'/u', $content, $matches, PREG_OFFSET_CAPTURE, $lineStart)) {
            foreach ($matches[0] as [$match, $offset]) {
                if ($offset >= $lineEnd) {
                    break;
                }

                $found[] = [$offset, $offset + strlen($match)];
            }
        }

        return $found;
    }

    private function hasMarkup(string $text): bool
    {
        return preg_match('/<\/?[A-Za-z][\w:-]*(\s[^>]*)?\/?>/', $text) === 1;
    }

    /**
     * Whether text crosses the edge of a piece of code or a tag. Whole
     * echoes inside the text are fine.
     */
    private function cutsThroughCode(array $regions, int $start, int $end): bool
    {
        foreach ($regions as $region) {
            $overlaps = $region['start'] < $end && $region['end'] > $start;
            $inside = $region['start'] >= $start && $region['end'] <= $end;
            $around = $region['start'] <= $start && $region['end'] >= $end;

            if ($overlaps && ! $around && ! ($inside && $region['type'] !== 'skip')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the occurrence is part of a longer word ("Save" in "Saved").
     */
    private function isBoundedByLetters(string $content, int $start, int $end): bool
    {
        $before = $start > 0 ? $content[$start - 1] : ' ';
        $after = $content[$end] ?? ' ';

        return ctype_alnum($before) || ctype_alnum($after);
    }

    /**
     * Where the opening <?php ... ?> block of a single-file component ends,
     * or 0 when the template does not open with one.
     */
    private function openingPhpBlockEnd(string $content): int
    {
        if (! preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?php\b/', $content)) {
            return 0;
        }

        $position = 0;

        foreach (token_get_all($content) as $token) {
            $position += strlen(is_array($token) ? $token[1] : $token);

            if (is_array($token) && $token[0] === T_CLOSE_TAG) {
                return $position;
            }
        }

        return strlen($content);
    }

    private function lineStart(string $content, int $line): ?int
    {
        $offset = 0;

        for ($i = 1; $i < $line; $i++) {
            $offset = strpos($content, "\n", $offset);

            if ($offset === false) {
                return null;
            }

            $offset++;
        }

        return $offset;
    }

    private function isInterpolated(string $raw): bool
    {
        return $raw[0] === '"' && preg_match('/(?<!\\\\)\$[A-Za-z_{]|\{\$/', $raw) === 1;
    }

    /**
     * The replacements array for the placeholders of the translation, as
     * PHP source: ['name' => $user->name, 'count' => '25'], '' when there
     * are none, or null when the original text does not line up with the
     * translation. Where the text sits says what a variable is: an echo in
     * Blade ("blade"), {$var} or $var in a double-quoted PHP string ("php"),
     * nothing in a single-quoted one ("literal").
     */
    private function arguments(array $change, string $mode): ?string
    {
        $params = $change['params'] ?? [];

        if ($params === []) {
            return '';
        }

        $final = (string) $change['final_value'];
        $parts = preg_split('/:([A-Za-z_][A-Za-z0-9_]*)/', $final, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pattern = '';
        $names = [];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $pattern .= preg_quote($part, '/');
            } else {
                // A whole echo or variable first, so two placeholders side by
                // side split where the source does.
                $pattern .= match ($mode) {
                    'blade', 'html' => '(\{\{.*?\}\}|\{!!.*?!!\}|.+?)',
                    'php' => '(\{\$[^{}]*\}|\$[A-Za-z_]\w*(?:->\w+)*|.+?)',
                    'chain' => '(\{\$[^{}]*\}|\{\{.*?\}\}|.+?)',
                    default => '(.+?)',
                };
                $names[] = strtoupper($part) === $part ? strtolower($part) : lcfirst($part);
            }
        }

        if (! preg_match('/^'.$pattern.'$/s', (string) $change['value'], $values)) {
            return null;
        }

        $pairs = [];

        foreach ($names as $index => $name) {
            if (isset($pairs[$name])) {
                continue;
            }

            // A value that is part code, part text cannot be passed on.
            $segment = trim($values[$index + 1]);

            if (in_array($mode, ['blade', 'html'], true) && (str_contains($segment, '{{') || str_contains($segment, '{!!')) && ! preg_match('/^\{!!(?:(?!!!\}).)*!!\}$/s', $segment) && ! preg_match('/^\{\{(?:(?!\}\}).)*\}\}$/s', $segment)) {
                return null;
            }

            $value = $this->argumentValue($values[$index + 1], $mode);

            if ($value === null) {
                return null;
            }

            $pairs[$name] = var_export($name, true).' => '.$value;
        }

        return '['.implode(', ', $pairs).']';
    }

    /**
     * What a placeholder is replaced with: the expression it was in the
     * source ({$user->name}, {{ $count }}, $name), or the literal text.
     */
    private function argumentValue(string $segment, string $mode): ?string
    {
        $segment = trim($segment);
        $expression = null;

        if (in_array($mode, ['blade', 'html'], true) && preg_match('/^\{\{\s*(.+?)\s*\}\}$/s', $segment, $match)) {
            // Printed raw with the translation, so escaped as {{ }} did.
            $expression = $mode === 'html' ? 'e('.$match[1].')' : $match[1];
        } elseif (preg_match('/^\{!!\s*(.+?)\s*!!\}$/s', $segment, $match)) {
            if ($mode !== 'html') {
                // A raw value would be escaped by {{ }}: not the same output.
                return null;
            }

            $expression = $match[1];
        } elseif ($mode === 'chain' && (preg_match('/^\{\{\s*(.+?)\s*\}\}$/s', $segment, $match) || preg_match('/^\{(\$.+)\}$/s', $segment, $match))) {
            $expression = $match[1];
        } elseif ($mode === 'php' && (preg_match('/^\{(\$.+)\}$/s', $segment, $match) || preg_match('/^(\$[A-Za-z_]\w*(->\w+)*)$/', $segment, $match))) {
            $expression = $match[1];
        }

        if ($expression === null) {
            return var_export($segment, true);
        }

        // Only an expression that parses on its own is passed on.
        try {
            token_get_all('<?php '.$expression.';', TOKEN_PARSE);
        } catch (\ParseError) {
            return null;
        }

        return $expression;
    }

    private function phpCall(string $key, string $arguments): string
    {
        return '__('.var_export($key, true).($arguments === '' ? '' : ', '.$arguments).')';
    }
}
