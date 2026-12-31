<?php

declare(strict_types=1);

namespace EdgePerf;

/** Static JavaScript from assets/, inlined into pages: comments stripped and indentation collapsed. */
final class InlineScript
{
    /** @var array<string, string> */
    private static array $code = [];

    /** @param 'beacon'|'hold-slideshow'|'theme-labels' $name */
    public static function code(string $name): string
    {
        return self::$code[$name] ??= trim((string) preg_replace(
            ['#/\*.*?\*/#s', '#^\s*//[^\n]*\n#m', '#\n\s+#'],
            ['', '', "\n"],
            (string) file_get_contents(dirname(__DIR__) . '/assets/' . $name . '.js'),
        ));
    }
}
