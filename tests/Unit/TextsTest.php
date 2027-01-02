<?php

declare(strict_types=1);

use EdgePerf\Texts;

const TEXT_ROOT = __DIR__ . '/../..';
const TEXT_LANGUAGES = ['pt_BR', 'es_ES', 'de_DE'];

/** @return list<string> the texts between single quotes that the pattern finds (%s stands for one), as PHP reads them */
function textsIn(string $file, string ...$patterns): array
{
    $found = [];
    foreach ($patterns as $pattern) {
        preg_match_all('/' . str_replace('%s', "'((?:[^'\\\\]|\\\\.)*+)'", $pattern) . '/', (string) file_get_contents($file), $match);
        array_push($found, ...$match[1]);
    }

    return array_map(static fn(string $text): string => str_replace(["\\'", '\\\\'], ["'", '\\'], $text), $found);
}

/** @return list<string> */
function textSources(string $folder): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TEXT_ROOT . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

/** @return list<string> every text that is shown through Texts, as written in the source */
function ownTexts(): array
{
    $texts = [];
    foreach ([...textSources('modules'), ...textSources('build')] as $file) {
        array_push($texts, ...textsIn($file, 'texts(?:\(\))?->get\(\s*%s', '\$t\(%s', 'self::text\(\$app, %s', 'const FAILED = %s'));
    }

    return array_values(array_unique($texts));
}

/** @return array<string, string> */
function textsOf(string $locale): array
{
    return json_decode((string) file_get_contents(TEXT_ROOT . "/modules/edgeperf/languages/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> in their order: sprintf fills them by it */
function placeholders(string $text): array
{
    preg_match_all('/%(?:\.\d)?[sdf%]/', $text, $match);

    return $match[0];
}

/** @return array<string, string> the English texts of a .mo file and their translations */
function textsOfMo(string $file): array
{
    // A table of lengths and offsets for the English texts, one for the translations.
    $mo = (string) file_get_contents($file);
    $head = unpack('Vmagic/Vrevision/Vcount/Venglish/Vtexts', $mo) ?: [];
    $text = static function (int $table, int $i) use ($mo): string {
        $at = unpack('Vlength/Voffset', $mo, $table + 8 * $i) ?: ['length' => 0, 'offset' => 0];

        return substr($mo, $at['offset'], $at['length']);
    };
    $strings = [];
    for ($i = 0; $i < $head['count']; $i++) {
        $strings[$text($head['english'], $i)] = $text($head['texts'], $i);
    }

    return $strings;
}

/** @return array<string, string> a file of Joomla's */
function textsOfIni(string $tag, string $suffix): array
{
    return (array) parse_ini_file(TEXT_ROOT . "/build/joomla/language/{$tag}/plg_system_edgeperf{$suffix}", false, INI_SCANNER_RAW);
}

it('picks the language file', function (string $locale, ?string $expected) {
    $file = Texts::file($locale);

    expect($file === null ? null : basename($file))->toBe($expected);
})->with([
    ['pt_BR', 'pt_BR.json'], ['pt-BR', 'pt_BR.json'], ['pt_PT', 'pt_BR.json'], ['pt', 'pt_BR.json'],
    ['es_ES', 'es_ES.json'], ['es_MX', 'es_ES.json'], ['es-AR', 'es_ES.json'],
    ['de-DE', 'de_DE.json'], ['de_AT', 'de_DE.json'], ['de_DE_formal', 'de_DE.json'],
    ['en_US', null], ['nl_NL', null], ['', null], ['PT', null],
    ['../pt', null], ['pt/../../pt_BR', null], ["pt_BR\n", null], ["pt_BR\0", null], ['pt_*', null],
]);

it('has every text of ours in every language, with the same placeholders', function (string $locale) {
    $strings = textsOf($locale);

    expect(array_keys($strings))->toEqualCanonicalizing(ownTexts());
    foreach ($strings as $english => $text) {
        expect(trim($text))->not->toBe('', $english)->and(placeholders($text))->toBe(placeholders($english));
    }
})->with(TEXT_LANGUAGES);

it('translates, fills in the values, and leaves the rest in English', function () {
    $texts = new Texts('pt-BR');

    expect($texts->get('Enabled'))->toBe('Ativado')
        ->and($texts->get('Pages (%d)', 3))->toBe('Páginas (3)')
        ->and($texts->get('size %.1f%%, ascent %.1f%%, descent %.1f%%', 98.76, 90.0, 22.5))->toBe('tamanho 98.8%, ascendente 90.0%, descendente 22.5%')
        ->and($texts->get('Not one of ours, 100 %'))->toBe('Not one of ours, 100 %')
        ->and(new Texts('en_GB')->get('Pages (%d)', 3))->toBe('Pages (3)');
});

it('stays in English when the language file is missing or damaged', function (?string $json) {
    $folder = sys_get_temp_dir() . '/texts-' . bin2hex(random_bytes(6));
    mkdir($folder . '/src', 0o755, true);
    mkdir($folder . '/languages');
    if ($json !== null) {
        file_put_contents($folder . '/languages/pt_BR.json', $json);
    }
    // The class looks beside itself, so a copy of it under another name stands beside the damaged file.
    $name = 'Texts' . bin2hex(random_bytes(6));
    file_put_contents($folder . '/src/Texts.php', str_replace('final class Texts', 'final class ' . $name, (string) file_get_contents(TEXT_ROOT . '/modules/edgeperf/src/Texts.php')));
    require $folder . '/src/Texts.php';
    $class = 'EdgePerf\\' . $name;

    expect(new $class('pt_BR')->get('Enabled'))->toBe('Enabled')
        ->and(new $class('pt_BR')->get('Up to %s', 'here'))->toBe('Up to here');
    array_map(unlink(...), [...(glob($folder . '/*/*') ?: [])]);
    array_map(rmdir(...), [$folder . '/src', $folder . '/languages', $folder]);
})->with(['missing' => [null], 'empty' => [''], 'cut short' => ['{"Enabled": "Um'], 'no list' => ['"text"'], 'no text' => ['{"Enabled": ["x"]}']]);

it('ships every WordPress text translated, in the file WordPress reads', function (string $locale) {
    $entry = TEXT_ROOT . '/build/wordpress/edgeperf.php';
    preg_match('/^ \* Description: (.+)$/m', (string) file_get_contents($entry), $description);
    $english = [$description[1]];
    foreach ([...textSources('modules'), ...textSources('build/wordpress')] as $file) {
        array_push($english, ...textsIn($file, '\b(?:esc_html__|esc_attr__|__)\(\s*%s'));
    }
    $mo = textsOfMo(TEXT_ROOT . "/build/wordpress/languages/edgeperf-{$locale}.mo");

    // The source of the .mo, one line per text.
    preg_match_all('/^msgid (".*")\nmsgstr (".*")$/m', (string) file_get_contents(TEXT_ROOT . "/build/wordpress/languages/edgeperf-{$locale}.po"), $po);
    $texts = array_filter(array_combine(array_map(json_decode(...), $po[1]), array_map(json_decode(...), $po[2])), strlen(...), ARRAY_FILTER_USE_KEY);

    unset($mo['']); // its header
    expect(array_keys($mo))->toEqualCanonicalizing(array_values(array_unique($english)))
        ->and($mo)->toEqualCanonicalizing($texts);
    foreach ($mo as $text) {
        expect(trim($text))->not->toBe('');
    }
})->with(TEXT_LANGUAGES);

it('ships the texts Joomla reads in every language, in the words of the other files', function (string $locale, string $suffix) {
    $english = textsOfIni('en-GB', $suffix);
    $texts = textsOfIni(str_replace('_', '-', $locale), $suffix);
    $own = textsOf($locale);

    expect(array_keys($texts))->toBe(array_keys($english));
    foreach ($texts as $key => $text) {
        expect(trim($text))->not->toBe('', $key)->and(placeholders($text))->toBe(placeholders($english[$key]))
            ->and($text)->toBe($own[$english[$key]] ?? $text);
    }
})->with(TEXT_LANGUAGES)->with(['.ini', '.sys.ini']);

it('has each text of the manifest and of the installer in English', function () {
    $manifest = (string) file_get_contents(TEXT_ROOT . '/build/joomla/edgeperf.xml');
    preg_match_all('/PLG_SYSTEM_\w+/', $manifest, $shown);
    preg_match_all('/PLG_SYSTEM_\w+/', (string) file_get_contents(TEXT_ROOT . '/build/joomla/script.php'), $installer);

    expect(array_keys(textsOfIni('en-GB', '.ini')))->toEqualCanonicalizing($shown[0])
        ->and(array_keys(textsOfIni('en-GB', '.sys.ini')))->toEqualCanonicalizing([$shown[0][0], ...array_unique($installer[0])])
        ->and($manifest)->toContain('<folder>language</folder>')
        // A label written into the manifest would stay in English.
        ->and(preg_match('/(?:label|description)="(?!PLG_SYSTEM_)/', $manifest))->toBe(0);
});

it('reads a language file on the screens of the administration only', function () {
    $users = [];
    foreach ([...textSources('modules'), ...textSources('build')] as $file) {
        if (preg_match('/new Texts\(/', (string) file_get_contents($file)) === 1) {
            $users[] = basename($file);
        }
    }

    // EdgePerf.php: in the administrator's branch of onAjax(), which answers before a visitor's report is read.
    expect($users)->toEqualCanonicalizing(['Admin.php', 'LearnedField.php', 'EdgePerf.php']);
    $plugin = (string) file_get_contents(TEXT_ROOT . '/build/joomla/src/Extension/EdgePerf.php');
    $branch = (string) strstr((string) strstr($plugin, "isClient('administrator')"), 'getMethod()', true);
    expect(substr_count($branch, 'self::text('))->toBe(substr_count($plugin, 'self::text('))->toBe(2);
});
