<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Replace\Support;

use PhpParser\Parser\Php8;

/**
 * PHP treats a lone CR as a line break in doc strings. PHP-Parser 5.x only
 * checks indentation at the start of the string and after LF (including CRLF).
 */
final class HeredocParser extends Php8
{
    /**
     * @param array<string, mixed> $attributes
     */
    protected function stripIndentation(
        string $string,
        int $indentLen,
        string $indentChar,
        bool $newlineAtStart,
        bool $newlineAtEnd,
        array $attributes
    ): string {
        if ($indentLen === 0) {
            return $string;
        }

        // Split before escape processing so a literal \r escape stays part of the line.
        $parts = preg_split('/\r(?!\n)/', $string) ?: [$string];
        $last = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $parts[$index] = parent::stripIndentation(
                $part,
                $indentLen,
                $indentChar,
                $index > 0 || $newlineAtStart,
                $index < $last || $newlineAtEnd,
                $attributes
            );
        }

        // Removing the final blank line's indentation can join a content CR to
        // the closing LF. Give the parser a separate CRLF to discard instead.
        if ($newlineAtEnd && $last > 0 && $parts[$last] === "\n") {
            $parts[$last] = "\r\n";
        }

        return implode("\r", $parts);
    }
}
