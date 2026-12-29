<?php

declare(strict_types=1);

namespace EdgePerf;

/**
 * Keeps a fault in this plugin away from the site: the page, request or cron run goes on without us, and
 * one log line says what failed. Out of memory and time limits cannot be caught this way.
 */
final class Guard
{
    /**
     * @template T
     * @template F
     * @param callable(): T $run
     * @param F $fallback
     * @return T|F
     */
    public static function run(string $where, callable $run, mixed $fallback = null): mixed
    {
        try {
            return $run();
        } catch (\Throwable $e) {
            Log::failure($where, $e);

            return $fallback;
        }
    }
}
