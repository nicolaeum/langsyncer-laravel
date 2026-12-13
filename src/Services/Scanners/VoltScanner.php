<?php

namespace Headwires\TranslatorClient\Services\Scanners;

use Headwires\TranslatorClient\Contracts\FileScanner;

/**
 * Scanner for single-file components: Volt components and Livewire 4
 * components (resources/views/.../⚡name.blade.php).
 *
 * Both open with a <?php ... ?> block holding the component class, followed
 * by the Blade template. The PHP block is scanned with the PHP rules and
 * the template with the Blade rules.
 */
class VoltScanner implements FileScanner
{
    private BladeScanner $bladeScanner;

    private PhpScanner $phpScanner;

    public function __construct()
    {
        $this->bladeScanner = new BladeScanner;
        $this->phpScanner = new PhpScanner;
    }

    public function getExtensions(): array
    {
        return ['blade.php'];
    }

    public function getFileType(): string
    {
        return 'volt';
    }

    public function canHandle(string $filePath): bool
    {
        if (! str_ends_with($filePath, '.blade.php') || ! is_file($filePath)) {
            return false;
        }

        return $this->startsWithPhp((string) file_get_contents($filePath));
    }

    public function scanFile(string $filePath, string $content): array
    {
        $sections = $this->splitSections($content);

        $php = $this->phpScanner->scanFile($filePath, $sections['php']);
        $blade = $this->bladeScanner->scanFile($filePath, $sections['blade']);

        // Both sections keep the file's line numbers, so nothing is shifted.
        // PHP candidates keep the type the PHP scanner gave them, so the PHP
        // rules apply to them on LangSyncer as well.
        foreach ($blade['candidates'] as $candidate) {
            $candidate->fileType = 'volt';
        }

        return [
            'candidates' => array_merge($php['candidates'], $blade['candidates']),
            'skipped' => array_merge($php['skipped'], $blade['skipped']),
        ];
    }

    /**
     * Whether the file opens with a PHP block (a byte order mark and
     * whitespace before it are allowed).
     */
    private function startsWithPhp(string $content): bool
    {
        return (bool) preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?php\b/', $content);
    }

    /**
     * Split the file at the tag that closes the opening PHP block. The PHP
     * section is the file up to that tag; the Blade section is the rest,
     * padded with the line breaks and spaces it replaces, so line numbers and
     * offsets in either section are the file's.
     *
     * @return array{php: string, blade: string}
     */
    private function splitSections(string $content): array
    {
        if (! $this->startsWithPhp($content)) {
            return ['php' => '', 'blade' => $content];
        }

        $end = strlen($content);
        $position = 0;

        foreach (token_get_all($content) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $position += strlen($text);

            if (is_array($token) && $token[0] === T_CLOSE_TAG) {
                $end = $position;

                break;
            }
        }

        $php = substr($content, 0, $end);
        $lastLine = strrchr("\n".$php, "\n");

        return [
            'php' => $php,
            'blade' => str_repeat("\n", substr_count($php, "\n"))
                .str_repeat(' ', strlen($lastLine) - 1)
                .substr($content, $end),
        ];
    }
}
