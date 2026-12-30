<?php

declare(strict_types=1);

namespace EdgePerf;

/** String-level HTML helpers. The plugin rewrites the final page, so it works on any CMS output. */
final class Html
{
    /** The theme stylesheet link (`theme.css`, `theme.1.css`, `theme.1.rtl.css`): group 1 = URL up to `.css`, group 2 = query string. */
    public const THEME_CSS_LINK = '/<link\b[^>]*\shref="([^"]*\/css\/theme(?:\.\d+)?(?:\.rtl)?\.css)(\?[^"]*)?"[^>]*>/i';

    /** A tag with the class `uk-section`, never inside scripts or comments (those are skipped whole). */
    private const SECTION = '#(?:<script\b.*?</script>|<!--.*?-->)(*SKIP)(*FAIL)|<[a-z][a-z0-9-]*\b[^>]*\sclass="(?:[^"]*\s)?uk-section(?:\s[^"]*)?"[^>]*>#is';

    /** Elements without a closing tag: they never change the nesting depth. */
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** URL path of the page's theme stylesheet, or null when the page links none. */
    public static function themeCssPath(string $html): ?string
    {
        return preg_match(self::THEME_CSS_LINK, $html, $m) ? (string) parse_url(html_entity_decode($m[1]), PHP_URL_PATH) : null;
    }

    /**
     * Marks a script as ours so cache plugins' optimisers leave it alone: LiteSpeed Cache skips
     * data-no-defer / data-no-optimize="1", Cloudflare Rocket Loader skips data-cfasync="false",
     * WP Rocket's delay JS is told to skip "data-edgeperf" (filter), FlyingPress by keyword "edgeperf".
     */
    public const KEEP_SCRIPT = ' data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false"';

    /** The attribute that lets an inline script or style run under the site's Content-Security-Policy; '' without one. */
    public static function nonce(string $nonce): string
    {
        return $nonce === '' ? '' : ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '"';
    }

    /**
     * preg_replace(_callback) that never loses the page. PCRE gives up on very long tags (from about 1 MB, an
     * image pasted into the text as base64) and returns null; Optimizer then serves the page as it was.
     *
     * @param string|\Closure(array<int|string, string>): string $with
     * @throws RewriteFailed
     */
    public static function replace(string $pattern, string|\Closure $with, string $subject, int $limit = -1): string
    {
        $out = $with instanceof \Closure
            ? preg_replace_callback($pattern, $with, $subject, $limit)
            : preg_replace($pattern, $with, $subject, $limit);

        return $out ?? throw new RewriteFailed(preg_last_error_msg());
    }

    /**
     * Makes attribute values safe to search with patterns, without changing what a browser reads.
     *
     * The transforms look for text such as ` loading="…"` in a tag. An author can write that text inside another
     * attribute (alt=' loading="'), and an edit made there moves a quote: the rest of the value then becomes
     * attributes, even onerror. So a value that contains `"`, `<` or `>`, or ends in `=`, is written again with these
     * characters as references; everything else keeps its bytes. Tags are read by the rules of the HTML standard
     * (13.2.5); scripts, styles, comments and other raw text are skipped whole.
     *
     * @throws RewriteFailed
     */
    public static function unambiguous(string $html): string
    {
        $name = '[^\s/>][^\s/>=]*+';
        $value = '"[^"]*+"|\'[^\']*+\'|[^\s"\'>][^\s>]*+|(?=>)';
        $raw = '<(script|style|textarea|title|iframe|noembed|noframes|xmp)\b.*?</\1(?=[\s/>])|<!--.*?-->';
        $tag = "<[a-z][^\\s/>]*+(?:[\\s/]++|{$name}(?:\\s*+=\\s*+(?:{$value})|(?!\\s*+=)))*+>";

        return self::replace("~(?:{$raw})(*SKIP)(*FAIL)|{$tag}~is", static fn(array $m): string => self::replace(
            "~^<[a-z][^\\s/>]*+|[\\s/]++|({$name}\\s*+=\\s*+)({$value})|{$name}~i",
            static function (array $a): string {
                $value = $a[2] ?? '';
                $text = $value !== '' && ($value[0] === '"' || $value[0] === "'") ? substr($value, 1, -1) : $value;
                if (strpbrk($text, '"<>') === false && !str_ends_with($text, '=')) {
                    return $a[0];
                }
                $text = strtr($text, ['"' => '&quot;', '<' => '&lt;', '>' => '&gt;']);

                return ($a[1] ?? '') . '"' . (str_ends_with($text, '=') ? substr($text, 0, -1) . '&#61;' : $text) . '"';
            },
            $m[0],
        ), $html);
    }

    /**
     * Applies $fn to the HTML outside <script>…</script> blocks only. Plugins embed markup in JS strings
     * (WooCommerce's variation gallery holds `<img width=\"600\" …>`); rewriting it breaks the script.
     *
     * @param callable(string): string $fn
     */
    public static function outsideScripts(string $html, callable $fn): string
    {
        $parts = preg_split('#(<script\b[^>]*>.*?</script>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = $fn($part);
            }
        }

        return implode('', $parts);
    }

    /**
     * Opening tags of the builder sections in #tm-main, in page order, with their offsets.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function mainSections(string $html): array
    {
        $main = strpos($html, ' id="tm-main"');
        if ($main === false || !preg_match_all(self::SECTION, $html, $sections, PREG_OFFSET_CAPTURE, $main)) {
            return [];
        }

        return $sections[0];
    }

    /**
     * Opening tags of the direct children of the element whose opening tag ends at $from, with their
     * offsets, and the offset of that element's closing tag; null when it does not close inside $html.
     *
     * @return array{tags: list<array{0: string, 1: int}>, end: int}|null
     */
    public static function children(string $html, int $from): ?array
    {
        $depth = 0;
        $tags = [];
        $offset = $from;
        while (preg_match('/<script\b.*?<\/script>|<!--.*?-->|<(\/?)([a-z][a-z0-9-]*)\b[^>]*>/is', $html, $t, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $t[0][1] + strlen($t[0][0]);
            if (!isset($t[2])) {
                continue; // script or comment
            }
            if ($t[1][0] === '/') {
                if ($depth === 0) {
                    return ['tags' => $tags, 'end' => $t[0][1]];
                }
                $depth--;
                continue;
            }
            if ($depth === 0) {
                $tags[] = [$t[0][0], $t[0][1]];
            }
            if (!in_array(strtolower($t[2][0]), self::VOID, true) && !str_ends_with($t[0][0], '/>')) {
                $depth++;
            }
        }

        return null;
    }

    /**
     * Parses UIkit component options ("key: value; key2: value2") into a lower-cased key map.
     *
     * @return array<string, string>
     */
    public static function ukOptions(string $raw): array
    {
        $options = [];
        foreach (explode(';', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5)) as $pair) {
            if (!str_contains($pair, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $pair, 2));
            if ($key !== '') {
                $options[strtolower($key)] = $value;
            }
        }

        return $options;
    }

    /** Appends CSS declarations to a start tag's style attribute, creating it when missing. */
    public static function addStyle(string $tag, string $css): string
    {
        if (preg_match('/\sstyle="([^"]*)"/i', $tag, $m, PREG_OFFSET_CAPTURE)) {
            $current = rtrim($m[1][0], "; \t");
            $value = $current === '' ? $css : $current . ';' . $css;

            return substr_replace($tag, ' style="' . $value . '"', $m[0][1], strlen($m[0][0]));
        }

        return self::replace('/^<([a-z][a-z0-9-]*)\b/i', '<$1 style="' . $css . '"', $tag, 1);
    }

    /** Inserts $snippet right before </head> (or leaves the page unchanged without one). */
    public static function beforeHeadEnd(string $html, string $snippet): string
    {
        $at = stripos($html, '</head>');

        return $at === false ? $html : substr_replace($html, $snippet, $at, 0);
    }

    /** Inserts $snippet right before the last </body> (or leaves the page unchanged without one). */
    public static function beforeBodyEnd(string $html, string $snippet): string
    {
        $at = strripos($html, '</body>');

        return $at === false ? $html : substr_replace($html, $snippet, $at, 0);
    }
}
