<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Replace\Support;

use PhpParser\PrettyPrinter\Standard;

/**
 * PHP-Parser 4 falls back to a quoted string when a doc string cannot be printed safely.
 */
final class LegacyPrettyPrinter extends Standard
{
    /**
     * @param string $string
     * @param string $label
     * @param bool $atStart
     * @param bool $atEnd
     *
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     */
    protected function containsEndLabel($string, $label, $atStart = true, $atEnd = true): bool
    {
        // A trailing CR would merge with the printer's LF before the closing label.
        if ($atEnd && str_ends_with($string, "\r")) {
            return true;
        }

        // PHP 7.3+ also recognizes indented labels and labels followed by punctuation.
        $start = $atStart ? '(?:^|[\r\n])' : '[\r\n]';
        return (bool) preg_match('/' . $start . '[ \t]*' . $label . '(?![a-zA-Z0-9_\x80-\xff])/', $string);
    }
}
