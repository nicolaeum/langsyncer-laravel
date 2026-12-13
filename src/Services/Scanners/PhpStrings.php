<?php

namespace Headwires\TranslatorClient\Services\Scanners;

/**
 * Finds the string literals in PHP code with the PHP tokenizer, and says for
 * each one where it sits: the call it is an argument of (and which
 * argument), the array key it is the value of, whether it is itself a key,
 * whether it is concatenated, and whether it is part of a constant
 * expression (an attribute, a constant, a property or parameter default),
 * where a call such as __() is not allowed.
 *
 * Comments, docblocks, heredocs and nowdocs are never returned.
 */
class PhpStrings
{
    /**
     * Tokens that can be skipped when looking at what comes before or after
     * a string.
     */
    private const IGNORABLE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /**
     * The string literals of the code, in order.
     *
     * @return array<int, array{
     *     text: string,
     *     raw: string,
     *     quote: string,
     *     position: int,
     *     length: int,
     *     line: int,
     *     call: ?string,
     *     root: ?string,
     *     argument: ?int,
     *     named: ?string,
     *     key: ?string,
     *     is_key: bool,
     *     in_index: bool,
     *     concatenated: bool,
     *     constant: bool,
     *     attribute: ?string,
     *     calls: array<int, string>,
     *     roots: array<int, ?string>,
     *     class_extends: ?string,
     *     property: ?string,
     * }>
     */
    public static function find(string $code): array
    {
        $tokens = self::tokens($code);
        $strings = [];

        // Containers that are open: calls and groupings "(", arrays and
        // index accesses "[", attributes "#[", blocks "{".
        $stack = [];
        // What the block a "{" opens is, decided by the code before it.
        $pendingBlock = null;
        $classExtends = null;
        $property = null;
        $inConst = false;
        $inCase = false;
        // The variable or property the statement assigns to ($prompt = ...,
        // $this->system .= ...) and how deep in brackets it was.
        $assign = null;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            [$id, $text, $line, $position] = $tokens[$i];

            if ($assign !== null && count($stack) < $assign[1]) {
                $assign = null;
            }

            if (($id === T_VARIABLE || $id === T_STRING) && (self::nextText($tokens, $i) === '=' || in_array(self::nextId($tokens, $i), [T_CONCAT_EQUAL, T_COALESCE_EQUAL], true))) {
                $assign = [ltrim($text, '$'), count($stack)];
            }

            switch (true) {
                case $id === T_ATTRIBUTE:
                    $stack[] = ['type' => 'attribute', 'name' => self::nameAfter($tokens, $i), 'argument' => 0, 'named' => null, 'key' => null, 'element_start' => true];

                    break;

                case $id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE || $id === T_ENUM:
                    if (self::previousId($tokens, $i) !== T_DOUBLE_COLON) {
                        $pendingBlock = 'class';
                        $classExtends = self::extendsAfter($tokens, $i) ?? $classExtends;
                    }

                    break;

                case $id === T_FUNCTION || $id === T_FN:
                    $pendingBlock = 'function';

                    break;

                case $id === T_MATCH:
                    $pendingBlock = 'match';

                    break;

                case $id === T_CONST:
                    $inConst = true;

                    break;

                case $id === T_CASE && self::innermostBlock($stack) === 'class':
                    // An enum case: its value is what is stored, not text.
                    $inCase = true;

                    break;

                case $id === T_VARIABLE && self::innermostBlock($stack) === 'class' && ! self::inParentheses($stack):
                    // A property declaration: its default is a constant expression.
                    $property = substr($text, 1);

                    break;

                case $text === ';':
                    $assign = null;
                    $inConst = false;
                    $inCase = false;
                    $property = null;
                    $pendingBlock = null;

                    break;

                case $text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES:
                    $type = $text === '{' ? ($pendingBlock ?? 'block') : 'interpolation';
                    $pendingBlock = null;
                    $stack[] = ['id' => $i, 'type' => '{', 'block' => $type, 'argument' => 0, 'named' => null, 'key' => null, 'element_start' => true];

                    break;

                case $text === '}':
                    self::pop($stack, '{');

                    break;

                case $text === '(':
                    [$call, $root] = self::callBefore($tokens, $i);
                    $declaration = $pendingBlock === 'function' && ! self::inParentheses($stack);
                    $stack[] = ['type' => '(', 'call' => $call, 'root' => $root, 'declaration' => $declaration, 'argument' => 0, 'named' => null, 'key' => null, 'element_start' => true];

                    break;

                case $text === ')':
                    self::pop($stack, '(');

                    break;

                case $text === '[':
                    $stack[] = ['id' => $i, 'type' => self::isIndexAccess($tokens, $i) ? 'index' : '[', 'argument' => 0, 'named' => null, 'key' => null, 'element_start' => true];

                    break;

                case $text === ']':
                    $top = end($stack);
                    if ($top !== false && $top['type'] === 'attribute') {
                        array_pop($stack);
                    } else {
                        self::pop($stack, '[');
                    }

                    break;

                case $text === ',':
                    if ($stack !== []) {
                        $top = &$stack[count($stack) - 1];
                        $top['argument']++;
                        $top['named'] = null;
                        $top['key'] = null;
                        $top['element_start'] = true;
                        unset($top['last_string']);
                        unset($top);
                    }

                    break;

                case $id === T_DOUBLE_ARROW:
                    // fn () => ...: an arrow function opens no block.
                    if ($pendingBlock === 'function') {
                        $pendingBlock = null;
                    }

                    if ($stack !== []) {
                        $top = &$stack[count($stack) - 1];
                        $top['key'] = $top['last_string'] ?? '';
                        unset($top);
                    }

                    break;

                case $id === T_STRING && self::nextText($tokens, $i) === ':' && self::nextId($tokens, $i) !== T_DOUBLE_COLON && $stack !== [] && end($stack)['element_start']:
                    // A named argument: text: '...'
                    $stack[count($stack) - 1]['named'] = $text;

                    break;

                case $id === T_CONSTANT_ENCAPSED_STRING || $text === '"':
                    $end = $i;
                    $raw = $text;

                    if ($text === '"') {
                        // An interpolated string: up to the closing quote.
                        // Strings inside {$...} have quotes of their own.
                        $depth = 0;

                        for ($end = $i + 1; $end < $count && ($depth > 0 || $tokens[$end][1] !== '"'); $end++) {
                            if ($tokens[$end][0] === T_CURLY_OPEN || $tokens[$end][0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                                $depth++;
                            } elseif ($tokens[$end][1] === '}' && $depth > 0) {
                                $depth--;
                            }

                            $raw .= $tokens[$end][1];
                        }
                        $raw .= '"';
                    }

                    $strings[] = self::describe($tokens, $i, $end, $raw, $stack, $inConst, $property, $classExtends) + ['enum_case' => $inCase, 'assigned_to' => $assign[0] ?? null, 'chain' => null, 'token' => $i];

                    if ($stack !== []) {
                        $stack[count($stack) - 1]['last_string'] = substr($raw, 1, -1);
                    }

                    $i = $end;

                    break;
            }

            if ($stack !== [] && ! in_array($id, self::IGNORABLE, true) && $text !== ',' && $text !== '(' && $text !== '[' && $id !== T_ATTRIBUTE && $text !== '{') {
                $stack[count($stack) - 1]['element_start'] = false;
            }
        }

        foreach ($strings as $index => $string) {
            if ($string['concatenated']) {
                $strings[$index]['chain'] = self::chain($tokens, $string['token']);
            }
        }

        return $strings;
    }

    /**
     * The concatenation a string is part of: its span, whether the string
     * is the first literal in it, and its text with the variables written
     * as {$...} ($user->name."'s Team" is "{$user->name}'s Team") and any
     * other expression as {{ ... }}, or null text when an operand cannot be
     * written so.
     *
     * @return array{start: int, end: int, first: bool, text: ?string}
     */
    private static function chain(array $tokens, int $index): array
    {
        $operands = [self::operandAt($tokens, $index, 1)];
        $first = true;

        // Operands to the left, then to the right, across "." operators.
        for ($i = $operands[0]['from'] - 1; ($dot = self::previousSignificantIndex($tokens, $i + 1)) !== null && $tokens[$dot][1] === '.';) {
            $operand = self::operandAt($tokens, $dot - 1, -1);
            array_unshift($operands, $operand);
            $first = $first && ! $operand['literal'];
            $i = $operand['from'] - 1;
        }

        for ($i = end($operands)['to']; ($dot = self::nextSignificantIndex($tokens, $i)) !== null && $tokens[$dot][1] === '.';) {
            $operand = self::operandAt($tokens, $dot + 1, 1);
            $operands[] = $operand;
            $i = $operand['to'];
        }

        $text = '';

        foreach ($operands as $operand) {
            if ($operand['literal']) {
                $text .= $operand['text'];
            } elseif (preg_match('/^\$[A-Za-z_]\w*(->\w+(\(\))?)*$/', $operand['source'])) {
                $text .= '{'.$operand['source'].'}';
            } elseif ($operand['source'] !== '' && ! preg_match('/\{\{|\}\}|\n/', $operand['source'])) {
                // Any other expression is written as an echo would be:
                // "{{ count($rows) }} rows".
                $text .= '{{ '.$operand['source'].' }}';
            } else {
                $text = null;

                break;
            }
        }

        return [
            'start' => $tokens[$operands[0]['from']][3],
            'end' => $tokens[end($operands)['to']][3] + strlen($tokens[end($operands)['to']][1]),
            'first' => $first,
            'text' => $text,
        ];
    }

    /**
     * The operand of a concatenation that starts (direction 1) or ends
     * (direction -1) at a token: a string literal, or an expression up to
     * the next operator or separator outside brackets.
     *
     * @return array{from: int, to: int, literal: bool, text: ?string, source: string}
     */
    private static function operandAt(array $tokens, int $at, int $direction): array
    {
        $at = $direction === 1 ? (self::nextSignificantIndex($tokens, $at - 1) ?? $at) : (self::previousSignificantIndex($tokens, $at + 1) ?? $at);
        [$id, $text] = $tokens[$at];

        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            return ['from' => $at, 'to' => $at, 'literal' => true, 'text' => self::decode($text), 'source' => $text];
        }

        // An interpolated string: from quote to quote.
        if ($text === '"') {
            $other = $at;
            $depth = 0;

            do {
                $other += $direction;
                $t = $tokens[$other] ?? null;

                if ($t === null) {
                    break;
                }

                if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth += $direction;
                } elseif ($t[1] === '}') {
                    $depth -= $direction;
                }
            } while ($t[1] !== '"' || $depth !== 0);

            [$from, $to] = $direction === 1 ? [$at, $other] : [$other, $at];
            $source = implode('', array_map(fn (array $token): string => $token[1], array_slice($tokens, $from, $to - $from + 1)));

            return ['from' => $from, 'to' => $to, 'literal' => true, 'text' => stripcslashes(substr($source, 1, -1)), 'source' => $source];
        }

        $depth = 0;
        $i = $at;

        for ($next = $at; isset($tokens[$next]); $next += $direction) {
            $t = $tokens[$next][1];

            if (in_array($t, $direction === 1 ? ['(', '['] : [')', ']'], true)) {
                $depth++;
            } elseif (in_array($t, $direction === 1 ? [')', ']'] : ['(', '['], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && (in_array($t, ['.', ',', ';', '?', ':', '=', '{', '}'], true) || in_array($tokens[$next][0], [T_DOUBLE_ARROW, T_RETURN, T_ECHO, T_COALESCE, T_CONCAT_EQUAL, T_OPEN_TAG, T_BOOLEAN_AND, T_BOOLEAN_OR, T_IS_EQUAL, T_IS_IDENTICAL], true))) {
                break;
            }

            if (! in_array($tokens[$next][0], self::IGNORABLE, true)) {
                $i = $next;
            }
        }

        [$from, $to] = $direction === 1 ? [$at, $i] : [$i, $at];
        $source = trim(implode('', array_map(fn (array $token): string => $token[1], array_slice($tokens, $from, $to - $from + 1))));

        return ['from' => $from, 'to' => $to, 'literal' => false, 'text' => null, 'source' => $source];
    }

    private static function decode(string $literal): string
    {
        $inner = substr($literal, 1, -1);

        return $literal[0] === '"' ? stripcslashes($inner) : str_replace(['\\\\', "\\'"], ['\\', "'"], $inner);
    }

    private static function nextSignificantIndex(array $tokens, int $i): ?int
    {
        for ($j = $i + 1, $count = count($tokens); $j < $count; $j++) {
            if (! in_array($tokens[$j][0], self::IGNORABLE, true)) {
                return $j;
            }
        }

        return null;
    }

    /**
     * What is known about the string between tokens $start and $end.
     */
    private static function describe(array $tokens, int $start, int $end, string $raw, array $stack, bool $inConst, ?string $property, ?string $classExtends): array
    {
        $quote = $raw[0];
        $inner = substr($raw, 1, -1);
        $top = end($stack) ?: null;
        $call = null;
        $root = null;
        $argument = null;
        $named = null;
        $key = null;
        $attribute = null;
        $calls = [];
        $roots = [];

        foreach (array_reverse($stack) as $container) {
            if ($container['type'] === '(' && $container['call'] !== null) {
                $calls[] = $container['call'];
                $roots[] = $container['root'];
            }
            if ($container['type'] === 'attribute') {
                $attribute ??= $container['name'];
            }
        }

        // The call the string is a direct argument of, or an element of an
        // array that is (['status' => '...'] passed to a call).
        if ($top !== null && $top['type'] === '(') {
            $call = $top['call'];
            $root = $top['root'];
            $argument = $top['argument'];
            $named = $top['named'];
        } elseif ($top !== null && $top['type'] === 'attribute') {
            $call = $top['name'];
            $argument = $top['argument'];
            $named = $top['named'];
        }

        if ($top !== null && in_array($top['type'], ['[', '{'], true) && ($top['type'] === '[' || ($top['block'] ?? null) === 'match')) {
            $key = $top['key'];
        }

        $next = self::nextSignificant($tokens, $end);
        $previous = self::previousSignificant($tokens, $start);

        $constant = $inConst
            || $property !== null
            || $attribute !== null
            || self::inDeclaration($stack)
            || (($top['block'] ?? null) === 'class');

        return [
            'text' => $quote === '"' ? stripcslashes($inner) : str_replace(['\\\\', "\\'"], ['\\', "'"], $inner),
            'raw' => $raw,
            'quote' => $quote,
            'position' => $tokens[$start][3],
            'length' => strlen($raw),
            'line' => $tokens[$start][2],
            'call' => $call,
            'root' => $root,
            'argument' => $argument,
            'named' => $named,
            'key' => $key,
            'is_key' => $next !== null && ($next[0] === T_DOUBLE_ARROW),
            'in_index' => $top !== null && $top['type'] === 'index',
            'concatenated' => ($next !== null && $next[1] === '.') || ($previous !== null && $previous[1] === '.'),
            'constant' => $constant,
            'attribute' => $attribute,
            'calls' => $calls,
            'roots' => $roots,
            'class_extends' => $classExtends,
            // The array or match the string is a key or a value of.
            'container' => $top !== null && in_array($top['type'], ['[', '{'], true) ? ($top['id'] ?? null) : null,
            'property' => $property,
        ];
    }

    /**
     * The tokens of the code as [id, text, line, byte position]. Code that
     * does not open with a PHP tag (an echo from a template) is read as
     * PHP all the same, with positions relative to the code given.
     */
    private static function tokens(string $code): array
    {
        $prefix = preg_match('/^\s*<\?(?:php|=)/', $code) ? '' : '<?php ';
        $tokens = [];
        $position = -strlen($prefix);
        $line = 1;

        foreach (token_get_all($prefix.$code) as $token) {
            [$id, $text] = is_array($token) ? [$token[0], $token[1]] : [null, $token];
            $tokens[] = [$id, $text, $line, $position];
            $position += strlen($text);
            $line += substr_count($text, "\n");
        }

        return $prefix === '' ? $tokens : array_slice($tokens, 1);
    }

    /**
     * The name of the function, method, class or attribute a "(" belongs to,
     * and what the call chain starts with: Log for Log::info(), $this for
     * $this->components->info(), logger for logger()->info().
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function callBefore(array $tokens, int $i): array
    {
        $before = self::previousSignificantIndex($tokens, $i);

        if ($before === null) {
            return [null, null];
        }

        [$id, $text] = $tokens[$before];

        if ($id === T_VARIABLE) {
            return [$text, $text];
        }

        if (! in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_EXIT, T_ISSET, T_EMPTY, T_LIST, T_ARRAY, T_STATIC], true)) {
            return [null, null];
        }

        $name = ltrim($text, '\\');
        $operator = self::previousSignificantIndex($tokens, $before);

        if ($operator !== null && $tokens[$operator][0] === T_NEW) {
            return ['new '.$name, $name];
        }

        if ($operator !== null && $tokens[$operator][0] === T_FUNCTION) {
            return ['function '.$name, null];
        }

        if ($operator !== null && in_array($tokens[$operator][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            $root = self::chainRoot($tokens, $operator);
            $static = $tokens[$operator][0] === T_DOUBLE_COLON;

            return [$static ? self::lastSegment($root ?? '').'::'.$name : '->'.$name, $root];
        }

        return [$name, $name];
    }

    /**
     * The first element of a call chain ending right before the operator at
     * $i: walks back over ->name, ::name, (...) and [...].
     */
    private static function chainRoot(array $tokens, int $i): ?string
    {
        $root = null;

        while ($i !== null && $i >= 0) {
            $before = self::previousSignificantIndex($tokens, $i);

            if ($before === null) {
                return $root;
            }

            [$id, $text] = $tokens[$before];

            if ($text === ')' || $text === ']') {
                $before = self::matchingOpen($tokens, $before);

                if ($before === null) {
                    return $root;
                }

                $name = self::previousSignificantIndex($tokens, $before);

                if ($name === null || ! in_array($tokens[$name][0], [T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    // (new Foo)->bar(): the root is what is in the parentheses.
                    $first = self::nextSignificant($tokens, $before);

                    return $first !== null && $first[0] === T_NEW ? 'new' : $root;
                }

                $before = $name;
                [$id, $text] = $tokens[$before];
            }

            if (! in_array($id, [T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC], true)) {
                return $root;
            }

            $root = ltrim($text, '\\');
            $operator = self::previousSignificantIndex($tokens, $before);

            if ($operator === null || ! in_array($tokens[$operator][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                return $root;
            }

            $i = $operator;
        }

        return $root;
    }

    private static function matchingOpen(array $tokens, int $close): ?int
    {
        $pairs = [')' => '(', ']' => '['];
        $open = $pairs[$tokens[$close][1]];
        $depth = 0;

        for ($i = $close; $i >= 0; $i--) {
            $text = $tokens[$i][1];

            if ($text === $tokens[$close][1]) {
                $depth++;
            } elseif ($text === $open || ($open === '[' && $tokens[$i][0] === T_ATTRIBUTE)) {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * A "[" that reads an element ($a['key'], foo()['key']) rather than
     * opening an array.
     */
    private static function isIndexAccess(array $tokens, int $i): bool
    {
        $before = self::previousSignificantIndex($tokens, $i);

        if ($before === null) {
            return false;
        }

        [$id, $text] = $tokens[$before];

        return $id === T_VARIABLE || $id === T_STRING && self::previousId($tokens, $before) === T_OBJECT_OPERATOR
            || $text === ')' || $text === ']' || $text === '}';
    }

    /**
     * The name of the attribute right after "#[".
     */
    private static function nameAfter(array $tokens, int $i): ?string
    {
        $next = self::nextSignificant($tokens, $i);

        return $next !== null && in_array($next[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            ? self::lastSegment($next[1])
            : null;
    }

    /**
     * The parent class in "class Foo extends Bar", if any.
     */
    private static function extendsAfter(array $tokens, int $i): ?string
    {
        for ($j = $i + 1, $count = count($tokens); $j < $count && $tokens[$j][1] !== '{'; $j++) {
            if ($tokens[$j][0] === T_EXTENDS) {
                $next = self::nextSignificant($tokens, $j);

                return $next !== null ? self::lastSegment($next[1]) : null;
            }
        }

        return null;
    }

    private static function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);

        return end($parts);
    }

    private static function pop(array &$stack, string $type): void
    {
        // Unbalanced code (a template fragment) must not empty the stack
        // of an unrelated container.
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $open = $stack[$i]['type'];

            if ($open === $type || ($type === '[' && $open === 'index')) {
                array_splice($stack, $i);

                return;
            }
        }
    }

    private static function innermostBlock(array $stack): ?string
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['type'] === '{') {
                return $stack[$i]['block'];
            }
        }

        return null;
    }

    private static function inParentheses(array $stack): bool
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['type'] === '{') {
                return false;
            }
            if ($stack[$i]['type'] === '(') {
                return true;
            }
        }

        return false;
    }

    /**
     * Inside the parameter list of a function declaration (a default value).
     */
    private static function inDeclaration(array $stack): bool
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['type'] === '{') {
                return false;
            }
            if ($stack[$i]['type'] === '(' && $stack[$i]['declaration']) {
                return true;
            }
        }

        return false;
    }

    private static function previousSignificantIndex(array $tokens, int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (! in_array($tokens[$j][0], self::IGNORABLE, true)) {
                return $j;
            }
        }

        return null;
    }

    private static function previousSignificant(array $tokens, int $i): ?array
    {
        $j = self::previousSignificantIndex($tokens, $i);

        return $j === null ? null : $tokens[$j];
    }

    private static function nextSignificant(array $tokens, int $i): ?array
    {
        for ($j = $i + 1, $count = count($tokens); $j < $count; $j++) {
            if (! in_array($tokens[$j][0], self::IGNORABLE, true)) {
                return $tokens[$j];
            }
        }

        return null;
    }

    private static function previousId(array $tokens, int $i): ?int
    {
        return self::previousSignificant($tokens, $i)[0] ?? null;
    }

    private static function nextId(array $tokens, int $i): ?int
    {
        return self::nextSignificant($tokens, $i)[0] ?? null;
    }

    private static function nextText(array $tokens, int $i): ?string
    {
        return self::nextSignificant($tokens, $i)[1] ?? null;
    }
}
