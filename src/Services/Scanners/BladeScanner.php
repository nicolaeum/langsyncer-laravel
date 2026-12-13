<?php

namespace Headwires\TranslatorClient\Services\Scanners;

use Headwires\TranslatorClient\Contracts\FileScanner;
use Headwires\TranslatorClient\DTOs\ScanCandidate;

class BladeScanner implements FileScanner
{
    /**
     * Translation function patterns that indicate already-translated text.
     */
    private const TRANSLATION_PATTERNS = [
        '@lang',
        'trans',
        '__',
        '@choice',
        'trans_choice',
    ];

    /**
     * Attribute names that should be translated.
     */
    private const TRANSLATABLE_ATTRIBUTES = [
        'placeholder',
        'title',
        'alt',
        'aria-label',
        'aria-description',
        'label',
    ];

    /**
     * Attributes whose value is never text (names are lowercase; a trailing *
     * matches any suffix). Any other attribute, including unknown component
     * props such as Flux's heading or badge, is still scanned.
     */
    private const NON_TEXT_ATTRIBUTES = [
        // Identity, styling and behaviour
        'class', 'id', 'name', 'type', 'value', 'style', 'key', 'slot', 'role', 'lang', 'dir', 'tabindex',
        'wire:*', 'x-*', 'data-*',
        // Links, forms and media
        'href', 'src', 'srcset', 'sizes', 'for', 'method', 'action', 'enctype', 'rel', 'target',
        'form', 'formaction', 'accept', 'autocomplete', 'inputmode', 'pattern', 'min', 'max',
        'step', 'minlength', 'maxlength', 'rows', 'cols', 'colspan', 'rowspan', 'scope',
        'loading', 'decoding', 'crossorigin', 'integrity', 'media', 'charset', 'http-equiv',
        'property', 'download', 'referrerpolicy',
        // Boolean attributes written with a value
        'required', 'disabled', 'readonly', 'checked', 'selected', 'multiple', 'autofocus', 'hidden',
        // ARIA state and references (aria-label and aria-description are text)
        'aria-hidden', 'aria-controls', 'aria-labelledby', 'aria-describedby', 'aria-current',
        'aria-expanded', 'aria-pressed', 'aria-selected', 'aria-checked', 'aria-haspopup',
        'aria-live', 'aria-modal', 'aria-orientation', 'aria-owns', 'aria-busy', 'aria-atomic',
        'aria-disabled', 'aria-invalid', 'aria-required', 'aria-level', 'aria-posinset', 'aria-setsize',
        // Component props that set appearance (Flux and similar)
        'variant', 'size', 'color', 'align', 'position', 'side', 'gap', 'level', 'kbd', 'as',
        'icon', 'icon:*', 'icon-*', 'inset', 'mode', 'collapsible', 'route',
        // SVG
        'width', 'height', 'viewbox', 'd', 'fill', 'fill-*', 'stroke', 'stroke-*', 'xmlns', 'xmlns:*',
        'points', 'transform', 'clip-path', 'clip-rule', 'cx', 'cy', 'r', 'rx', 'ry',
        'x', 'y', 'x1', 'x2', 'y1', 'y2', 'opacity', 'version', 'preserveaspectratio',
        'gradientunits', 'offset', 'stop-color', 'stop-opacity', 'text-anchor', 'dominant-baseline',
    ];

    /**
     * An HTML event handler attribute (onclick, onmouseover...), whose value
     * is JavaScript.
     */
    private const EVENT_HANDLER = 'on(?:click|dblclick|change|submit|input|key(?:up|down|press)|focus(?:in|out)?|blur|mouse\w+|pointer\w+|touch\w+|drag\w*|drop|load|error|wheel|scroll|resize|contextmenu|paste|copy|cut|reset|select|animation\w+|transition\w+|toggle|invalid|play|pause|ended|beforeunload)';

    /**
     * A Blade directive: an @ that does not follow a word character (as in
     * an email address) or another @ (an escaped @@), and whose name is not
     * followed by a dot (as in @example.com).
     */
    private const DIRECTIVE = '(?<![\w@])@\w+(?![\w.]*\.\w)';

    /**
     * A directive with its arguments, if any (quotes and nested parentheses
     * inside the arguments are respected).
     */
    private const DIRECTIVE_CALL = self::DIRECTIVE.'(?:[ \t]*(\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?1))*\)))?';

    public function getExtensions(): array
    {
        return ['blade.php'];
    }

    public function getFileType(): string
    {
        return 'blade';
    }

    public function canHandle(string $filePath): bool
    {
        return str_ends_with($filePath, '.blade.php');
    }

    public function scanFile(string $filePath, string $content): array
    {
        $candidates = [];
        $skipped = [];
        $lines = explode("\n", $content);

        // Code and comments are blanked out (same length, same line breaks),
        // so every offset and line number still points at the original file.
        $template = $this->maskCode($content);
        $templateLines = explode("\n", $template);
        $phpRanges = $this->phpRanges($template);
        $attributeRanges = $this->attributeRanges($content);
        $lineStart = 0;
        $textLines = explode("\n", $this->maskTags($template));

        foreach ($lines as $lineNumber => $line) {
            $templateLine = $templateLines[$lineNumber];
            $offsetOfLine = $lineStart;
            $lineStart += strlen($line) + 1;

            if (trim($templateLine) === '') {
                continue;
            }

            // Scan PHP string literals in Blade
            $inPhp = fn (int $offset): bool => $this->inRanges($offsetOfLine + $offset, $phpRanges);
            $inAttribute = fn (int $offset): bool => $this->inRanges($offsetOfLine + $offset, $attributeRanges);
            $this->scanPhpStrings($filePath, $templateLine, $lineNumber, $content, $inPhp, $inAttribute, $candidates, $skipped);

            // Scan translatable HTML attributes
            $this->scanHtmlAttributes($filePath, $templateLine, $line, $lineNumber, $candidates, $skipped);

            // Scan plain HTML text content
            $this->scanHtmlText($filePath, $textLines[$lineNumber], $line, $lineNumber, $candidates, $skipped);
        }

        return [
            'candidates' => $candidates,
            'skipped' => $skipped,
        ];
    }

    /**
     * Where the PHP in a template is: echoes and directive arguments.
     *
     * @return array<array{int, int}> start and end offsets
     */
    private function phpRanges(string $template): array
    {
        $ranges = [];

        foreach (['/\{!!.*?!!\}/s', '/\{\{.*?\}\}/s', '/'.self::DIRECTIVE_CALL.'/s'] as $pattern) {
            preg_match_all($pattern, $template, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$code, $offset]) {
                $ranges[] = [$offset, $offset + strlen($code)];
            }
        }

        return $ranges;
    }

    /**
     * Where attribute values are, quotes included, even when a value spans
     * several lines (a bound :items="[...]" array).
     *
     * @return array<array{int, int}> start and end offsets
     */
    private function attributeRanges(string $content): array
    {
        preg_match_all('/(?<=\s)[\w\-:.@]+\s*=\s*("[^"]*"|\'[^\']*\')/s', $content, $matches, PREG_OFFSET_CAPTURE);

        return array_map(fn (array $value): array => [$value[1], $value[1] + strlen($value[0])], $matches[1]);
    }

    private function inRanges(int $offset, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blank out everything in a template that is code or a comment: Blade
     * and HTML comments, <?php ?> and @php blocks, <script> and <style>
     * elements, and the JavaScript or PHP in Alpine (x-*, @event) and bound
     * (:attr) attribute values. Each blanked character becomes a space and
     * line breaks are kept.
     */
    private function maskCode(string $content): string
    {
        $patterns = [
            '/\{\{--.*?--\}\}/s',
            '/<!--.*?-->/s',
            '/<\?(?:php\b|=).*?(?:\?>|\z)/s',
            '/<(script|style)\b.*?(?:<\/\1\s*>|\z)/is',
            // Code samples: <pre>, <code>, <kbd> and <samp> show code, not text
            '/<(pre|code|kbd|samp)\b[^>]*>.*?<\/\1\s*>/is',
            // Sections and stacks of styles or scripts: @push('scripts') ... @endpush
            '/(?<![\w@])@(section|push|pushOnce|prepend|prependOnce)\s*\(\s*([\'"])[^\'"]*(?:style|script|css|js)[^\'"]*\2\s*\).*?(?:@(?:end(?:section|push|pushOnce|prepend|prependOnce)|stop|show|overwrite|append)\b|\z)/is',
            '/(?<![\w@])@php\b(?!\s*\().*?(?:@endphp\b|\z)/s',
            '/(?<![\w@])@php\s*(\((?:[^()]++|(?1))*\))/',
            // Class and style lists: @class([...]), ->class([...]), 'class' => '...'
            '/(?<![\w@])@(?:class|style)\s*(\((?:[^()]++|(?1))*\))/',
            '/->(?:class|style)\s*(\((?:[^()]++|(?1))*\))/',
            '/([\'"])(?:class|style)\1\s*=>\s*(?:\'[^\']*\'|"[^"]*")/',
        ];

        foreach ($patterns as $pattern) {
            $content = preg_replace_callback($pattern, fn (array $match): string => $this->blank($match[0]), $content) ?? $content;
        }

        $content = preg_replace_callback(
            '/(?<=\s)((?:x-|@|:)[\w\-:.]+|'.self::EVENT_HANDLER.')(\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')/s',
            fn (array $match): string => $this->maskScriptAttribute($match),
            $content
        ) ?? $content;

        return preg_replace_callback(
            '/(?<=\s)([\w\-:.]+)(\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')/s',
            fn (array $match): string => $this->maskPlainAttribute($match),
            $content
        ) ?? $content;
    }

    /**
     * Blank out the value of an attribute that never holds text. A value
     * made only of echoes loses its quotes, so the literals in the echoes
     * are read as PHP (placeholder="{{ __('...') }}" sends nothing).
     */
    private function maskPlainAttribute(array $match): string
    {
        [$attribute, $name, $equals] = $match;

        if (preg_match('/^(?:x-|@|:|'.self::EVENT_HANDLER.'$)/i', $name)) {
            return $attribute;
        }

        $quote = isset($match[4]) ? "'" : '"';
        $value = $quote === "'" ? $match[4] : $match[3];

        if ($this->isNonTextAttribute($name)) {
            return $name.$equals.$this->blank($quote.$value.$quote);
        }

        $static = $this->withoutEchoes($value);

        if ($static !== $value && ! preg_match('/\p{L}/u', $static)) {
            return $name.$equals.' '.$value.' ';
        }

        return $attribute;
    }

    private function isNonTextAttribute(string $name): bool
    {
        $name = strtolower($name);

        // wire:confirm="Delete this file?" is the dialog the user reads.
        if (preg_match('/^wire:confirm(\.|$)/', $name)) {
            return false;
        }

        foreach (self::NON_TEXT_ATTRIBUTES as $pattern) {
            if ($name === $pattern || (str_ends_with($pattern, '*') && str_starts_with($name, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blank out the value of an Alpine or bound attribute, keeping only the
     * string literals in it that read like text and are not translated yet
     * (as in :label="'Household name'"). Class and style bindings are
     * blanked whole.
     */
    private function maskScriptAttribute(array $match): string
    {
        [, $name, $equals] = $match;
        $quote = isset($match[4]) ? "'" : '"';
        $value = $quote === "'" ? $match[4] : $match[3];
        // The quotes are blanked too, so a literal kept inside is read on
        // its own and not as part of the attribute value.
        $prefix = $name.$equals.' ';

        if (preg_match('/^(?::|x-bind:)(?:class|style)$/', $name)) {
            return $prefix.$this->blank($value).' ';
        }

        $inner = $quote === '"' ? "'" : '"';
        $masked = $this->blank($value);

        if (preg_match_all('/'.$inner.'(?:[^'.$inner.'\\\\]|\\\\.)*'.$inner.'/', $value, $literals, PREG_OFFSET_CAPTURE)) {
            foreach ($literals[0] as [$literal, $offset]) {
                $text = substr($literal, 1, -1);
                $translated = preg_match('/(?:__|trans|trans_choice|Lang::get)\s*\(\s*$/', substr($value, 0, $offset));

                if (! $translated && $this->readsLikeText($text)) {
                    $masked = substr_replace($masked, $literal, $offset, strlen($literal));
                }
            }
        }

        return $prefix.$masked.' ';
    }

    /**
     * A string literal inside script reads like text when it has letters and
     * is more than one bare token (a word that ends a sentence counts).
     */
    private function readsLikeText(string $text): bool
    {
        $text = trim($this->withoutEchoes($text));

        return ! CodeLiteral::isCode($text)
            && (preg_match('/\s/', $text) || preg_match('/^[\p{Lu}\p{Lt}\p{Lo}]\p{L}*[.!?]$/u', $text));
    }

    /**
     * The text left once the Blade echoes are taken out.
     */
    private function withoutEchoes(string $value): string
    {
        return preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', '', $value);
    }

    /**
     * Blank out what is never plain text, even when split over several
     * lines: echoes, directives with their arguments, and tags. Only the
     * text between them is left.
     */
    private function maskTags(string $template): string
    {
        $patterns = [
            '/\{!!.*?!!\}/s',
            '/\{\{.*?\}\}/s',
            '/'.self::DIRECTIVE_CALL.'/s',
            '/<\/?[A-Za-z][\w:.\-]*(?>"[^"]*"|\'[^\']*\'|[^"\'>]+)*>/s',
        ];

        foreach ($patterns as $pattern) {
            $template = preg_replace_callback($pattern, fn (array $match): string => $this->blank($match[0]), $template) ?? $template;
        }

        return $template;
    }

    /**
     * Replace every character but line breaks with a space.
     */
    private function blank(string $code): string
    {
        return preg_replace('/[^\n]/', ' ', $code);
    }

    /**
     * Scan PHP string literals embedded in Blade.
     */
    private function scanPhpStrings(
        string $filePath,
        string $line,
        int $lineNumber,
        string $fullContent,
        \Closure $inPhp,
        \Closure $inAttribute,
        array &$candidates,
        array &$skipped
    ): void {
        // Match PHP string literals (single and double quoted)
        if (preg_match_all('/(["\'])(?:(?=(\\\\?))\2.)*?\1/u', $line, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$literal, $offset]) {
                $text = trim($literal, "'\"");

                if ($this->shouldSkip($text, $line, $offset)) {
                    $skipped[] = ['text' => $text, 'reason' => 'pattern_match', 'line' => $lineNumber + 1];

                    continue;
                }

                if ($this->isAlreadyTranslated($line, $offset)) {
                    $skipped[] = ['text' => $text, 'reason' => 'already_translated', 'line' => $lineNumber + 1];

                    continue;
                }

                // Quotes in the text between tags are punctuation: the
                // sentence around them is found as text.
                if (! $inPhp($offset) && ! $inAttribute($offset)) {
                    $skipped[] = ['text' => $text, 'reason' => 'quoted_text', 'line' => $lineNumber + 1];

                    continue;
                }

                // Inside an echo or a directive the literal is PHP: keys,
                // identifiers and the like are left out as in PHP files.
                if ($inPhp($offset) && CodeLiteral::isCode($text)) {
                    $skipped[] = ['text' => $text, 'reason' => 'code', 'line' => $lineNumber + 1];

                    continue;
                }

                $candidates[] = new ScanCandidate(
                    file: $filePath,
                    line: $lineNumber + 1,
                    offset: $offset,
                    text: $text,
                    context: $this->getContext($fullContent, $this->getGlobalOffset($fullContent, $lineNumber, $offset)),
                    elementType: $this->detectElementType($line, $offset),
                    fileType: 'blade',
                    metadata: [
                        'in_attribute' => $this->isInAttribute($line, $offset),
                        'quote_type' => $literal[0],
                    ]
                );
            }
        }
    }

    /**
     * Scan HTML attributes that should be translated.
     */
    private function scanHtmlAttributes(
        string $filePath,
        string $line,
        string $originalLine,
        int $lineNumber,
        array &$candidates,
        array &$skipped
    ): void {
        foreach (self::TRANSLATABLE_ATTRIBUTES as $attr) {
            $pattern = '/'.$attr.'\s*=\s*(["\'])([^"\']+)\1/i';
            if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[2] as $index => [$text, $offset]) {
                    if ($this->shouldSkip($text, $line, $offset)) {
                        $skipped[] = ['text' => $text, 'reason' => 'pattern_match', 'line' => $lineNumber + 1];

                        continue;
                    }

                    // Skip if it contains Blade/PHP syntax
                    if (preg_match('/\{\{|\{!!|\$|'.self::DIRECTIVE.'/', $text)) {
                        $skipped[] = ['text' => $text, 'reason' => 'contains_blade', 'line' => $lineNumber + 1];

                        continue;
                    }

                    $candidates[] = new ScanCandidate(
                        file: $filePath,
                        line: $lineNumber + 1,
                        offset: $offset,
                        text: $text,
                        context: $originalLine,
                        elementType: $attr.'_attr',
                        fileType: 'blade',
                        metadata: [
                            'attribute_name' => $attr,
                            'in_attribute' => true,
                        ]
                    );
                }
            }
        }
    }

    /**
     * Scan plain HTML text content.
     */
    private function scanHtmlText(
        string $filePath,
        string $textLine,
        string $line,
        int $lineNumber,
        array &$candidates,
        array &$skipped
    ): void {
        // Remove Blade/PHP constructs
        $cleaned = $this->removeBladeConstructs($textLine);

        // Remove HTML tags to get text content
        $textOnly = strip_tags($cleaned);
        $textOnly = html_entity_decode($textOnly, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $textOnly = trim($textOnly);

        // Skip if empty or too short
        if ($textOnly === '' || strlen($textOnly) < 3) {
            return;
        }

        // Skip if purely numeric
        if (is_numeric($textOnly)) {
            return;
        }

        if ($this->shouldSkip($textOnly, $line, 0)) {
            $skipped[] = ['text' => $textOnly, 'reason' => 'pattern_match', 'line' => $lineNumber + 1];

            return;
        }

        // Find position in original line
        $offset = strpos($line, $textOnly) ?: 0;

        // Text around echoes ("Convert {{ $from }} to {{ $to }}") is sent
        // whole, echoes included: LangSyncer turns them into placeholders
        // and the apply step passes the same values back.
        $withEchoes = $this->textWithEchoes($textLine, $line);

        if ($withEchoes !== null) {
            [$textOnly, $offset] = $withEchoes;
        }

        $candidates[] = new ScanCandidate(
            file: $filePath,
            line: $lineNumber + 1,
            offset: $offset,
            text: $textOnly,
            context: $line,
            elementType: $this->detectHtmlElementType($line),
            fileType: 'blade',
            metadata: [
                'is_plain_text' => true,
                'surrounding_tag' => $this->getSurroundingTag($line),
            ]
        );
    }

    /**
     * The text of a line with the echoes in it kept, when the text runs
     * around echoes and nothing else (no tags, no directives, no
     * translated echoes), with its offset; null otherwise.
     *
     * @return array{0: string, 1: int}|null
     */
    private function textWithEchoes(string $textLine, string $line): ?array
    {
        if (! preg_match('/\S(?:.*\S)?/', $textLine, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        [$text, $start] = $match[0];
        $end = $start + strlen($text);

        // Echoes right before or after the text belong to it:
        // "{{ $count }} new images".
        while (preg_match('/\{\{(?:(?!\}\}).)*\}\}[ \t]*$/', substr($line, 0, $start), $before)) {
            $start -= strlen($before[0]);
        }

        while (preg_match('/^[ \t]*\{\{.*?\}\}/', substr($line, $end), $after)) {
            $end += strlen($after[0]);
        }

        $segment = substr($line, $start, $end - $start);

        if ($segment === $text || ! str_contains($segment, '{{')) {
            return null;
        }

        $echoes = preg_match_all('/\{\{.*?\}\}/', $segment, $found) ? $found[0] : [];
        $rest = preg_replace('/\{\{.*?\}\}/', '', $segment);

        foreach ($echoes as $echo) {
            if (preg_match('/\b(__|trans|trans_choice|@lang)\s*\(|\{\{--/', $echo)) {
                return null;
            }
        }

        if (preg_match('/<|\{!!|\{\{|(?<![\w@])@\w/', $rest)) {
            return null;
        }

        return [html_entity_decode($segment, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $start];
    }

    /**
     * Leave out only what is plainly not text. Which strings are worth
     * translating is decided by LangSyncer when the scan is processed.
     */
    private function shouldSkip(string $text, string $line, int $offset): bool
    {
        return mb_strlen(trim($text)) < 2 || ! preg_match('/\p{L}/u', $text);
    }

    /**
     * Check if text is already wrapped in a translation function.
     */
    private function isAlreadyTranslated(string $line, int $offset): bool
    {
        $before = substr($line, max(0, $offset - 30), min($offset, 30));

        foreach (self::TRANSLATION_PATTERNS as $pattern) {
            if (preg_match('/'.preg_quote($pattern, '/').'\s*\(\s*$/u', $before)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect the element type based on context.
     */
    private function detectElementType(string $line, int $offset): string
    {
        $before = substr($line, max(0, $offset - 50), min($offset, 50));
        // Attribute patterns need the opening quote, which is at $offset.
        $beforeValue = substr($line, max(0, $offset - 50), min($offset, 50) + 1);

        // Check for specific element patterns
        if (preg_match('/<(h[1-6])[^>]*>$/i', $before, $m)) {
            return 'heading_'.$m[1];
        }
        if (preg_match('/<button[^>]*>$/i', $before)) {
            return 'button';
        }
        if (preg_match('/<label[^>]*>$/i', $before)) {
            return 'label';
        }
        if (preg_match('/<a[^>]*>$/i', $before)) {
            return 'link';
        }
        if (preg_match('/<p[^>]*>$/i', $before)) {
            return 'paragraph';
        }
        if (preg_match('/<span[^>]*>$/i', $before)) {
            return 'span';
        }
        if (preg_match('/<(td|th)[^>]*>$/i', $before)) {
            return 'table_cell';
        }
        if (preg_match('/<li[^>]*>$/i', $before)) {
            return 'list_item';
        }
        if (preg_match('/placeholder\s*=\s*["\']$/i', $beforeValue)) {
            return 'placeholder';
        }
        if (preg_match('/title\s*=\s*["\']$/i', $beforeValue)) {
            return 'title_attr';
        }
        if (preg_match('/alt\s*=\s*["\']$/i', $beforeValue)) {
            return 'alt_attr';
        }

        return 'string_literal';
    }

    /**
     * Detect HTML element type from tag structure.
     */
    private function detectHtmlElementType(string $line): string
    {
        if (preg_match('/<(h[1-6])\b/i', $line, $m)) {
            return 'heading_'.$m[1];
        }
        if (preg_match('/<button\b/i', $line)) {
            return 'button';
        }
        if (preg_match('/<label\b/i', $line)) {
            return 'label';
        }
        if (preg_match('/<a\b/i', $line)) {
            return 'link';
        }
        if (preg_match('/<p\b/i', $line)) {
            return 'paragraph';
        }
        if (preg_match('/<span\b/i', $line)) {
            return 'span';
        }
        if (preg_match('/<(td|th)\b/i', $line)) {
            return 'table_cell';
        }
        if (preg_match('/<li\b/i', $line)) {
            return 'list_item';
        }
        if (preg_match('/<option\b/i', $line)) {
            return 'option';
        }

        return 'html_text';
    }

    /**
     * Get surrounding tag name.
     */
    private function getSurroundingTag(string $line): ?string
    {
        if (preg_match('/<(\w+)[^>]*>/', $line, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * Check if offset is within an attribute value.
     */
    private function isInAttribute(string $line, int $offset): bool
    {
        // The offset points at the opening quote: look up to and including it.
        $before = substr($line, 0, $offset + 1);

        return (bool) preg_match('/[\w\-:.]+\s*=\s*["\']$/', $before);
    }

    /**
     * Get context around a position.
     */
    private function getContext(string $content, int $offset, int $length = 100): string
    {
        $start = max(0, $offset - $length);
        $end = min(strlen($content), $offset + $length);

        // Offsets are in bytes; cut on character boundaries so the context
        // stays valid UTF-8 (the scan is sent as JSON).
        return mb_strcut($content, $start, $end - $start, 'UTF-8');
    }

    /**
     * Calculate global offset from line number and local offset.
     */
    private function getGlobalOffset(string $content, int $lineNumber, int $localOffset): int
    {
        $lines = explode("\n", $content);
        $offset = 0;

        for ($i = 0; $i < $lineNumber; $i++) {
            $offset += strlen($lines[$i]) + 1; // +1 for newline
        }

        return $offset + $localOffset;
    }

    /**
     * Remove Blade/PHP constructs from a line.
     */
    private function removeBladeConstructs(string $line): string
    {
        // Remove raw output
        $line = preg_replace('/\{!!.*?!!\}/s', '', $line);
        // Remove escaped output
        $line = preg_replace('/\{\{.*?\}\}/s', '', $line);
        // Remove Blade directives
        $line = preg_replace('/'.self::DIRECTIVE.'(?:[ \t]*(\((?:[^()]++|(?1))*\)))?/', '', $line);
        // Remove PHP tags
        $line = preg_replace('/<\?php.*?\?>/s', '', $line);
        $line = preg_replace('/<\?=.*?\?>/s', '', $line);

        return $line;
    }
}
