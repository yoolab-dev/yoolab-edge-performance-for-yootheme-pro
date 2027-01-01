<?php

declare(strict_types=1);

namespace EdgePerf\Joomla\Field;

use EdgePerf\Guard;
use EdgePerf\Joomla\PageCache;
use EdgePerf\Joomla\Site;
use EdgePerf\Joomla\Store;
use EdgePerf\Profile\BeaconReport;
use EdgePerf\Texts;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * Plugin options field: what visits have taught the site, and a reset. The button submits the options
 * form (which carries Joomla's CSRF token) to com_ajax via `formaction`; onAjaxEdgeperf handles it.
 */
final class LearnedField extends FormField
{
    /** @var string */
    protected $type = 'Learned';

    private const SHOWN_PAGES = 50;

    private const FAILED = 'What was learned could not be read; the PHP error log has the reason.';

    protected function getInput(): string
    {
        // This tab only informs: the switches on the other tab must stay reachable.
        return Guard::run('options', $this->table(...)) ?? '<p class="alert alert-warning">'
            . self::e(Guard::run('options text', static fn(): string => self::texts()->get(self::FAILED), self::FAILED)) . '</p>';
    }

    private function table(): string
    {
        // Joomla's container promises nothing about what it returns: checked here.
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
        if (!$db instanceof DatabaseInterface || !$factory instanceof CacheControllerFactoryInterface) {
            throw new \UnexpectedValueException('Joomla has no database or no cache controller factory');
        }
        $store = new Store($db);
        $p = (new Site($store, new PageCache($store, $factory, false)))->profile();

        $texts = self::texts();
        // Escaped, for the page.
        $t = static fn(string $english): string => self::e($texts->get($english));
        $rows = '';
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offset = $p->offset($vc);
            $rows .= self::row($vc === 'm' ? $texts->get('Header offset, mobile') : $texts->get('Header offset, desktop'), $offset === null ? $texts->get('not measured') : $offset . ' px');
        }
        foreach ($p->fonts() as $f) {
            $rows .= self::row($texts->get('Font %s', $f['family'] . ' ' . $f['weight'] . ' ' . $f['style']), $texts->get('size %.1f%%, ascent %.1f%%, descent %.1f%%', $f['size'], $f['ascent'], $f['descent']));
        }
        $pages = $p->pages();
        $list = '';
        foreach (array_slice($pages, 0, self::SHOWN_PAGES, true) as $path => $entries) {
            $list .= '<tr><td>' . self::e((string) $path) . '</td><td>' . self::e(self::image($entries['m'] ?? null, $texts)) . '</td><td>'
                . self::e(self::image($entries['d'] ?? null, $texts)) . '</td><td>' . self::e(gmdate('Y-m-d', max([0, ...array_column($entries, 't')]))) . '</td></tr>';
        }
        $action = self::e(Uri::base() . 'index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw');

        return '<table class="table" data-edgeperf-learned><tbody>' . $rows . '</tbody></table>'
            . '<h4>' . self::e($texts->get('Pages (%d)', count($pages))) . '</h4>'
            . ($list === '' ? '' : '<table class="table table-sm"><thead><tr><th scope="col">' . $t('Page path') . '</th><th scope="col">' . $t('LCP image, mobile') . '</th><th scope="col">' . $t('LCP image, desktop') . '</th><th scope="col">' . $t('Measured') . '</th></tr></thead><tbody>' . $list . '</tbody></table>')
            . '<button type="submit" class="btn btn-danger btn-sm" formaction="' . $action . '" formmethod="post" formnovalidate name="edgeperf_action" value="reset"'
            . ' onclick="' . self::e('return confirm(' . json_encode($texts->get('Clear everything learned? Pages fall back to safe defaults until measured again.'), JSON_THROW_ON_ERROR) . ')') . '">'
            . $t('Reset learned data') . '</button>';
    }

    private static function texts(): Texts
    {
        return new Texts(Factory::getApplication()->getLanguage()->getTag());
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>' . self::e($label) . '</td><td>' . self::e($value) . '</td></tr>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @param array{lcp: string, t: int}|null $entry */
    private static function image(?array $entry, Texts $texts): string
    {
        return match ($entry['lcp'] ?? null) {
            null => '—',
            '' => $texts->get('not an image'),
            default => $entry['lcp'],
        };
    }
}
