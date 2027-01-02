<?php

declare(strict_types=1);

namespace EdgePerf;

/**
 * Our own texts in the administrator's language: one JSON file per language in languages/, keyed by the English text, for the
 * WordPress settings screen and Joomla's options. A text without a translation stays English. Nothing here is escaped: that
 * is up to the caller. Only for the administration: a visitor's page never reads a language file.
 */
final class Texts
{
    /** @var array<array-key, string> */
    private readonly array $strings;

    /** @param string $locale `pt_BR` (WordPress) or `pt-BR` (Joomla) */
    public function __construct(string $locale)
    {
        $file = self::file($locale);
        $data = $file === null ? null : json_decode((string) file_get_contents($file), true);
        $this->strings = is_array($data) ? array_filter($data, is_string(...)) : [];
    }

    /** The exact language, else another region of it (pt_PT uses pt_BR), else null: English. */
    public static function file(string $locale): ?string
    {
        if (preg_match('/^([a-z]{2,3})(?:[_-][A-Za-z]+)*$/D', $locale, $match) !== 1) {
            return null;
        }

        $folder = dirname(__DIR__) . '/languages/';
        $exact = $folder . str_replace('-', '_', $locale) . '.json';

        return is_file($exact) ? $exact : (glob("{$folder}{$match[1]}_*.json") ?: [null])[0];
    }

    /** $values fill the placeholders (sprintf) after the translation. */
    public function get(string $english, string|int|float ...$values): string
    {
        $text = $this->strings[$english] ?? $english;

        return $values === [] ? $text : sprintf($text, ...$values);
    }
}
