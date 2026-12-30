<?php

declare(strict_types=1);

namespace EdgePerf;

/** The inline measurement script: static code, with the endpoint and the open measurements as data attributes. */
final class Beacon
{
    /** @param list<string> $needs e.g. ['lcp:m', 'off:d'] */
    public static function tag(string $endpoint, array $needs, string $nonce = ''): string
    {
        return '<script id="edgeperf-beacon"' . Html::nonce($nonce) . Html::KEEP_SCRIPT . ' data-endpoint="' . htmlspecialchars($endpoint, ENT_QUOTES)
            . '" data-needs="' . htmlspecialchars(implode(' ', $needs), ENT_QUOTES) . '">' . InlineScript::code('beacon') . "</script>\n";
    }
}
