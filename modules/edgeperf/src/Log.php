<?php

declare(strict_types=1);

namespace EdgePerf;

/** One structured line per event. Callers pass no request data (no IP, no user agent, no URL query). */
final class Log
{
    /** @param array<string, mixed> $fields */
    public static function event(string $event, array $fields): void
    {
        // A field that cannot be encoded must not cost the whole line.
        error_log('edgeperf ' . json_encode(['event' => $event] + $fields, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public static function failure(string $where, \Throwable $e): void
    {
        self::event('failed', [
            'level' => 'error',
            'where' => $where,
            'error' => $e::class,
            'message' => substr($e->getMessage(), 0, 300),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
        ]);
    }
}
