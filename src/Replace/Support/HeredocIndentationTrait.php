<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Replace\Support;

/**
 * PHP treats a lone CR as a line break in doc strings. PHP-Parser 4.x and 5.x only
 * check indentation at the start of the string and after LF (including CRLF).
 */
trait HeredocIndentationTrait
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
        // A content CR can become adjacent to the closing LF after stripping
        // indentation or (in PHP-Parser 4) decoding escapes. Keep them separate.
        if ($newlineAtEnd && str_ends_with($string, "\n") && !str_ends_with($string, "\r\n")) {
            $string = substr($string, 0, -1) . "\r\n";
        }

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

        return implode("\r", $parts);
    }
}
