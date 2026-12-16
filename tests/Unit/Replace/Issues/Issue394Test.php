<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit\Replace\Issues;

use CoenJacobs\Mozart\Replace\Namespace\NamespaceReplacer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/coenjacobs/mozart/issues/394
 */
class Issue394Test extends TestCase
{
    #[Test]
    #[DataProvider('docStrings')]
    public function it_preserves_the_value_and_prints_a_legacy_compatible_closing_label(string $literal): void
    {
        $code = <<<'PHP'
<?php
namespace Vendor;

return (new class {
    public function query($limit)
    {
        return [LITERAL, $limit];
    }
})->query(100);
PHP;
        $code = str_replace('LITERAL', $literal, $code);

        $replacer = new NamespaceReplacer('Plugin');
        $replacer->setSearchNamespace('Vendor');
        $output = $replacer->replace($code);

        self::assertStringContainsString('namespace Plugin\Vendor;', $output);
        self::assertSame(eval(substr($code, 5)), eval(substr($output, 5)));
        // Before PHP 7.3 the label must start in column one and the comma must follow on a new line.
        if (str_contains($output, '<<<')) {
            self::assertStringContainsString("\nEOF\n", $output);
        }
    }

    public static function docStrings(): iterable
    {
        yield 'indented query with flush-left label' => [
            "<<<EOF\n        query RecentVideo {\n          recentVideos(limit: 100)\n        }\nEOF",
        ];
        yield 'tab-indented interpolation with CRLF' => [
            "<<<EOF\r\n\tlimit: \$limit\r\n\r\n\t  next\r\n\tEOF",
        ];
        yield 'literal nowdoc with a lone carriage return' => [
            "<<<'EOF'\n\$limit\rnext\nEOF",
        ];
        yield 'indented heredoc with literal and escaped carriage returns' => [
            "<<<EOF\n  \$limit\r    next\\r  value\n  EOF",
        ];
        yield 'escaped carriage return after interpolation' => [
            "<<<EOF\n\$limit\\r\nEOF",
        ];
        yield 'escape that decodes to a closing label followed by punctuation' => [
            "<<<EOF\n  \\x45OF!\nEOF",
        ];
        yield 'carriage return before an indented blank line' => [
            "<<<EOF\n  first\r  \n  EOF",
        ];
    }
}
