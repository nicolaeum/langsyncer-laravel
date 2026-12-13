<?php

namespace Headwires\TranslatorClient\Services\Scanners;

/**
 * Tells string literals that are plainly code from those that may be text,
 * for literals found in PHP: PHP files, component classes, and Blade echoes
 * and directive arguments. Which of the rest are worth translating is
 * decided by LangSyncer when the scan is processed.
 */
class CodeLiteral
{
    /**
     * Whether a string literal is plainly code: no letters, a single token
     * with no spaces (identifiers, keys, class names, paths, validation
     * rules), a regular expression or an SQL fragment.
     */
    public static function isCode(string $text): bool
    {
        if (! preg_match('/\p{L}/u', $text)) {
            return true;
        }

        // A word that ends a sentence ("Cancelled.") is text, not a key;
        // a lowercase one ("data.") is the start of a key.
        if (preg_match('/^[\p{Lu}\p{Lt}\p{Lo}]\p{L}*[.!?]$/u', $text)) {
            return false;
        }

        return self::isIdentifier($text) || self::isRegex($text) || self::isSql($text);
    }

    /**
     * A single token such as "posts.index", "App\Models\Post",
     * "required|max:255" or "form.lines.*.quantity".
     */
    private static function isIdentifier(string $text): bool
    {
        return (bool) preg_match('/^[\w\\\\.:\/|#@$,*-]+$/u', $text);
    }

    /**
     * A delimited pattern ("/^\d+$/i", "#...#") or an anchored one ("^...$").
     */
    private static function isRegex(string $text): bool
    {
        return (bool) preg_match('/^([\/#~]).+\1[imsxuADUJn]*$/s', $text)
            || (bool) preg_match('/^\^.*\$$/s', $text);
    }

    /**
     * A query or a fragment of one: "SELECT ...", "LOWER(email) = ?".
     */
    private static function isSql(string $text): bool
    {
        return (bool) preg_match('/^\s*(?:SELECT|UPDATE|INSERT\s+INTO|DELETE\s+FROM)\b/', $text)
            || (bool) preg_match('/^[A-Z][A-Z_]*\(/', $text)
            || (bool) preg_match('/\s(?:=|!=|<>|<=?|>=?|LIKE|IN)\s*\(?\?/', $text);
    }
}
