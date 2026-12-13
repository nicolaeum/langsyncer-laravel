<?php

namespace Headwires\TranslatorClient\Services\Scanners;

use Headwires\TranslatorClient\Contracts\FileScanner;
use Headwires\TranslatorClient\DTOs\ScanCandidate;

class PhpScanner implements FileScanner
{
    /**
     * Translation function patterns that indicate already-translated text.
     */
    private const TRANSLATION_PATTERNS = [
        '__(',
        'trans(',
        'trans_choice(',
        '@lang(',
        'Lang::get(',
        'Lang::choice(',
    ];

    /**
     * Method calls that typically contain user-facing strings.
     */
    private const USER_FACING_METHODS = [
        // Flash messages
        'flash',
        'with',
        'withSuccess',
        'withError',
        'withWarning',
        'withInfo',
        // Validation
        'message',
        'messages',
        // Livewire
        'dispatch',
        'dispatchBrowserEvent',
        'emit',
        'emitUp',
        'emitTo',
        // Exceptions
        'abort',
        'throw',
        // Notifications
        'success',
        'error',
        'warning',
        'info',
        'notify',
        // Labels and titles
        'setTitle',
        'setDescription',
        'setLabel',
        'label',
        'placeholder',
        'hint',
        'helperText',
    ];

    public function getExtensions(): array
    {
        return ['php'];
    }

    public function getFileType(): string
    {
        return 'php';
    }

    public function canHandle(string $filePath): bool
    {
        // Handle .php files but not .blade.php
        return str_ends_with($filePath, '.php') && ! str_ends_with($filePath, '.blade.php');
    }

    public function scanFile(string $filePath, string $content): array
    {
        $candidates = [];
        $skipped = [];
        $lines = explode("\n", $content);

        // Detect file context
        $fileContext = $this->detectFileContext($filePath, $content);

        // Track multi-line state
        $inDocBlock = false;
        $inHeredoc = false;

        foreach ($lines as $lineNumber => $line) {
            // Track doc blocks
            if (preg_match('/\/\*\*/', $line)) {
                $inDocBlock = true;
            }
            if (preg_match('/\*\//', $line)) {
                $inDocBlock = false;

                continue;
            }

            // Skip doc blocks and single-line comments (#[...] is an attribute)
            if ($inDocBlock || preg_match('/^\s*\/\//', $line) || preg_match('/^\s*#(?!\[)/', $line)) {
                continue;
            }

            // Track heredoc/nowdoc
            if (preg_match('/<<<([\'"]?)(\w+)\1/', $line)) {
                $inHeredoc = true;
            }
            if ($inHeredoc && preg_match('/^\s*\w+;?\s*$/', $line)) {
                $inHeredoc = false;

                continue;
            }
            if ($inHeredoc) {
                continue;
            }

            // Scan string literals
            $this->scanStringLiterals($filePath, $line, $lineNumber, $content, $fileContext, $candidates, $skipped);
        }

        return [
            'candidates' => $candidates,
            'skipped' => $skipped,
        ];
    }

    /**
     * Detect the context of the PHP file.
     */
    private function detectFileContext(string $filePath, string $content): array
    {
        $context = [
            'type' => 'unknown',
            'class' => null,
            'namespace' => null,
        ];

        // Extract namespace
        if (preg_match('/namespace\s+([\w\\\\]+);/', $content, $m)) {
            $context['namespace'] = $m[1];
        }

        // Detect file type
        if (str_contains($filePath, '/Livewire/') || str_contains($content, 'extends Component')) {
            $context['type'] = 'livewire';
        } elseif (str_contains($filePath, '/Controllers/') || str_contains($content, 'extends Controller')) {
            $context['type'] = 'controller';
        } elseif (str_contains($filePath, '/Models/') || str_contains($content, 'extends Model')) {
            $context['type'] = 'model';
        } elseif (str_contains($filePath, '/Services/')) {
            $context['type'] = 'service';
        } elseif (str_contains($filePath, '/Jobs/') || str_contains($content, 'implements ShouldQueue')) {
            $context['type'] = 'job';
        } elseif (str_contains($filePath, '/Notifications/')) {
            $context['type'] = 'notification';
        } elseif (str_contains($filePath, '/Mail/')) {
            $context['type'] = 'mail';
        }

        // Extract class name
        if (preg_match('/class\s+(\w+)/', $content, $m)) {
            $context['class'] = $m[1];
        }

        return $context;
    }

    /**
     * Scan string literals in a line.
     */
    private function scanStringLiterals(
        string $filePath,
        string $line,
        int $lineNumber,
        string $fullContent,
        array $fileContext,
        array &$candidates,
        array &$skipped
    ): void {
        // Match single and double quoted strings
        $pattern = '/(["\'])(?:(?!\1|\\\\).|\\\\.)*\1/';

        if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$literal, $offset]) {
                $text = substr($literal, 1, -1);  // Remove quotes
                $text = $this->unescapeString($text, $literal[0]);

                // Skip empty or too short
                if (strlen($text) < 3) {
                    continue;
                }

                // Skip if matches skip patterns (a page title can be one word)
                if ($this->shouldSkip($text) && ! $this->isPageTitle($line, $offset)) {
                    $skipped[] = ['text' => $text, 'reason' => 'pattern_match', 'line' => $lineNumber + 1];

                    continue;
                }

                // Skip if already translated
                if ($this->isAlreadyTranslated($line, $offset)) {
                    $skipped[] = ['text' => $text, 'reason' => 'already_translated', 'line' => $lineNumber + 1];

                    continue;
                }

                // Detect element type based on context
                $elementType = $this->detectElementType($line, $offset, $fileContext);

                // Skip if in non-user-facing context
                if ($elementType === 'non_translatable') {
                    $skipped[] = ['text' => $text, 'reason' => 'non_translatable_context', 'line' => $lineNumber + 1];

                    continue;
                }

                $candidates[] = new ScanCandidate(
                    file: $filePath,
                    line: $lineNumber + 1,
                    offset: $offset,
                    text: $text,
                    context: trim($line),
                    elementType: $elementType,
                    fileType: $fileContext['type'] !== 'unknown' ? $fileContext['type'] : 'php',
                    metadata: [
                        'file_context' => $fileContext,
                        'quote_type' => $literal[0],
                        'in_method' => $this->detectMethodContext($line, $offset),
                    ]
                );
            }
        }
    }

    /**
     * Leave out only what is plainly not text: strings without letters, and
     * single tokens with no spaces (identifiers, keys, class names, paths,
     * validation rules), which make up most literals in PHP code. Which of
     * the rest are worth translating is decided by LangSyncer when the scan
     * is processed.
     */
    private function shouldSkip(string $text): bool
    {
        if (! preg_match('/\p{L}/u', $text)) {
            return true;
        }

        // A word that ends a sentence ("Cancelled.") is text, not a key.
        if (preg_match('/^\p{L}+[.!?]$/u', $text)) {
            return false;
        }

        return (bool) preg_match('/^[\w\\\\.:\/|#@$,-]+$/u', $text);
    }

    /**
     * Whether the string is the title in a Livewire #[Title('...')] attribute.
     */
    private function isPageTitle(string $line, int $offset): bool
    {
        return (bool) preg_match('/#\[\s*(?:[\w\\\\]*\\\\)?Title\s*\(\s*$/', substr($line, 0, $offset));
    }

    /**
     * Check if string is already wrapped in a translation function.
     */
    private function isAlreadyTranslated(string $line, int $offset): bool
    {
        $before = substr($line, max(0, $offset - 30), min($offset, 30));

        foreach (self::TRANSLATION_PATTERNS as $pattern) {
            if (str_contains($before, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect the element type based on method context.
     */
    private function detectElementType(string $line, int $offset, array $fileContext): string
    {
        $before = substr($line, max(0, $offset - 50), min($offset, 50));

        if ($this->isPageTitle($line, $offset)) {
            return 'page_title';
        }

        // Check for user-facing method calls
        foreach (self::USER_FACING_METHODS as $method) {
            if (preg_match('/->'.preg_quote($method, '/').'\s*\(\s*$/', $before) ||
                preg_match('/'.preg_quote($method, '/').'\s*\(\s*$/', $before)) {
                return 'method_'.$method;
            }
        }

        // Check for validation messages
        if (preg_match('/[\'"]message[\'"]\s*=>\s*$/', $before)) {
            return 'validation_message';
        }

        // Check for array values that might be user-facing
        if (preg_match('/[\'"](?:label|title|description|text|content|message|error|success|warning)[\'"]\s*=>\s*$/', $before)) {
            return 'array_label';
        }

        // Check for exception messages
        if (preg_match('/throw\s+new\s+\w+Exception\s*\(\s*$/', $before) ||
            preg_match('/abort\s*\(\s*\d+\s*,\s*$/', $before)) {
            return 'exception_message';
        }

        // Check for return statements with messages
        if (preg_match('/return\s+[\'"]/', $before) && $fileContext['type'] === 'livewire') {
            return 'livewire_return';
        }

        // Generic PHP string in user-facing context
        if (in_array($fileContext['type'], ['livewire', 'controller', 'notification', 'mail'])) {
            return 'user_facing_string';
        }

        return 'non_translatable';
    }

    /**
     * Detect the method context for a string.
     */
    private function detectMethodContext(string $line, int $offset): ?string
    {
        $before = substr($line, max(0, $offset - 50), min($offset, 50));

        if (preg_match('/->(\w+)\s*\(\s*$/', $before, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Unescape string based on quote type.
     */
    private function unescapeString(string $text, string $quoteType): string
    {
        if ($quoteType === '"') {
            $text = stripcslashes($text);
        } else {
            $text = str_replace(["\\\\", "\\'"], ['\\', "'"], $text);
        }

        return $text;
    }
}
