<?php

declare(strict_types=1);

namespace EdgePerf\Tests\Doubles;

/** Sends PHP's error log to a temporary file while a test runs, and reads the plugin's lines back. */
final class CapturedLog
{
    private readonly string $file;

    private readonly string $before;

    public function __construct()
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'edgeperf-log');
        $this->before = (string) ini_set('error_log', $this->file);
    }

    /** @return list<string> the lines as written, without PHP's timestamp */
    public function lines(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->file)), static fn(string $line): bool => $line !== '');

        return array_values(array_map(static fn(string $line): string => (string) preg_replace('/^\[[^\]]*\] /', '', $line), $lines));
    }

    /** @return list<mixed> the JSON object of every line */
    public function events(): array
    {
        return array_map(static fn(string $line): mixed => json_decode(substr($line, (int) strpos($line, '{')), true), $this->lines());
    }

    public function close(): void
    {
        ini_set('error_log', $this->before);
        unlink($this->file);
    }
}
