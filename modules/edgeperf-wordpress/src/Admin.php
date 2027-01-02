<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Log;
use EdgePerf\Profile\BeaconReport;
use EdgePerf\Settings;
use EdgePerf\Texts;

/** Settings → Edge Performance: feature switches, what has been learned, and a reset. */
final class Admin
{
    private const PAGE = 'edgeperf';

    private const SHOWN_PAGES = 50;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OptionStore $profile,
        private readonly CachePlugins $cache,
        private readonly \Closure $effective,
    ) {}

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_options_page('Edge Performance', 'Edge Performance', 'manage_options', self::PAGE, [$this, 'render']);
        });
        add_action('admin_init', [$this, 'suggestPrivacyText']);
        add_action('admin_post_edgeperf_save', [$this, 'save']);
        add_action('admin_post_edgeperf_reset', [$this, 'reset']);
    }

    /** Settings → Privacy → Policy Guide. Says what beacon.js, Profile and TransientBudget do: change it with them. */
    public function suggestPrivacyText(): void
    {
        wp_add_privacy_policy_content('Yoolab Edge Performance for YOOtheme Pro', '<p class="privacy-policy-tutorial">'
            . esc_html__('The plugin stores nothing that identifies a visitor: no cookie, no IP address, no browser name. It does use the browser\'s session storage and send a measurement to this site, so you may want to mention it. With "Learn from visits" off, neither happens.', 'edgeperf')
            . '</p><p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'edgeperf') . ' </strong>'
            . esc_html__('To show pages faster, this site measures how a page is displayed: which image is the largest, how tall the header is and how wide the fonts are. Your browser sends this to our own site, with the address of the page (without anything after a question mark) and whether the window is narrow or wide. It is stored without anything that identifies you and is used only to prepare the pages. Your browser notes which pages it has measured, so that it does not measure them twice, and forgets it when you close the tab.', 'edgeperf')
            . '</p>');
    }

    public function save(): void
    {
        $this->authorize('edgeperf_save');
        $posted = $_POST['edgeperf'] ?? [];
        $values = [];
        foreach (SettingsStore::KEYS as $key) {
            $values[$key] = is_array($posted) && isset($posted[$key]);
        }
        $this->settings->save($values);
        Log::event('settings.saved', $values);
        $this->cache->purgeAll(true);
        $this->back('saved');
    }

    public function reset(): void
    {
        $this->authorize('edgeperf_reset');
        delete_option(OptionStore::OPTION);
        Log::event('profile.reset', []);
        $this->cache->purgeAll(true);
        $this->back('reset');
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        /** @var Settings $s */
        $s = ($this->effective)();
        $p = $this->profile->load();
        $texts = self::texts();
        // Escaped, for the page.
        $t = static fn(string $english, string|int|float ...$values): string => esc_html($texts->get($english, ...$values));
        $switches = [
            'defer' => [$s->defer, $texts->get('Defer UIkit and theme scripts'), $texts->get('Pages render before UIkit runs; the layout is pre-initialised on the server so nothing jumps. Pages using a sticky header offset wait until the offset has been measured.')],
            'lcp' => [$s->lcp, $texts->get('Prioritise the largest image'), $texts->get('The measured LCP image loads first and eagerly; images below it load lazily.')],
            'beacon' => [$s->beacon, $texts->get('Learn from visits'), $texts->get('A small inline script measures the LCP image, header offset and font metrics, once per page and session, and reports them anonymously.')],
            'font_fallback' => [$s->fontFallback, $texts->get('Size-matched fallback fonts'), $texts->get('While web fonts load, text uses Arial scaled to the same size, so the swap moves nothing. Serves a copy of theme.css from uploads/edgeperf.')],
            'font_preload' => [$s->fontPreload, $texts->get('Preload fonts'), $texts->get('Helps some sites and slows others (it competes with the LCP image). Measure before enabling.')],
            'hold_paint' => [$s->holdPaint, $texts->get('Wait for the first section'), $texts->get('The browser paints only once the first section has fully arrived, so galleries do not resize while loading. The first paint comes slightly later, more so on slow connections. Measure before enabling.')],
            'hold_slideshow' => [$s->holdSlideshow, $texts->get('Slideshow waits for its first image'), $texts->get('In a slideshow at the top of the page, the other slides and the autoplay wait until the first image has loaded, so it appears sooner. Clicking, dragging or using the keyboard ends the wait.')],
        ];
        $flag = $_GET['edgeperf'] ?? '';
        $notice = ['saved' => $texts->get('Settings saved.'), 'reset' => $texts->get('Learned data cleared; pages will be measured again.')][is_string($flag) ? $flag : ''] ?? null;
        $plugins = CachePlugins::detected();

        echo '<div class="wrap"><h1>Edge Performance</h1>';
        if ($notice !== null) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notice) . '</p></div>';
        }
        if (has_filter('edgeperf_settings')) {
            echo '<div class="notice notice-info"><p>' . $t('The edgeperf_settings filter is active: the switches below show the effective values, and the filter wins over what you save here.') . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="edgeperf_save">';
        wp_nonce_field('edgeperf_save');
        echo '<table class="form-table" role="presentation">';
        foreach ($switches as $key => [$on, $label, $help]) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label><input type="checkbox" name="edgeperf[' . esc_attr($key) . ']" value="1"'
                . ($on ? ' checked' : '') . '> ' . $t('Enabled') . '</label><p class="description">' . esc_html($help) . '</p></td></tr>';
        }
        echo '</table>';
        submit_button($texts->get('Save changes'));
        echo '</form>';

        echo '<h2>' . $t('Page cache') . '</h2><p>';
        echo $plugins === []
            ? $t('No supported cache plugin detected (LiteSpeed Cache, FlyingPress, WP Rocket). Pages are optimised as they are served.')
            : $t('Detected: %s. Cached pages are purged when what was learned for them changes, and when you save or reset here.', implode(', ', $plugins));
        echo '</p>';
        if (in_array('FlyingPress', $plugins, true)) {
            echo '<p>' . $t('FlyingPress: add the keyword "edgeperf" to Delay JavaScript exclusions, and the LCP image file names below to lazy-load exclusions (FlyingPress offers no API for either).') . '</p>';
        }

        echo '<h2>' . $t('Learned') . '</h2><table class="widefat striped" style="max-width:60em"><tbody>';
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offset = $p->offset($vc);
            echo '<tr><td>' . ($vc === 'm' ? $t('Header offset, mobile') : $t('Header offset, desktop')) . '</td><td>' . ($offset === null ? $t('not measured') : esc_html($offset . ' px')) . '</td></tr>';
        }
        foreach ($p->fonts() as $f) {
            echo '<tr><td>' . $t('Font %s', $f['family'] . ' ' . $f['weight'] . ' ' . $f['style']) . '</td><td>'
                . $t('size %.1f%%, ascent %.1f%%, descent %.1f%%', $f['size'], $f['ascent'], $f['descent']) . '</td></tr>';
        }
        echo '</tbody></table>';

        $pages = $p->pages();
        echo '<h3>' . $t('Pages (%d)', count($pages)) . '</h3>';
        if ($pages !== []) {
            echo '<table class="widefat striped" style="max-width:60em"><thead><tr><th>' . $t('Page path') . '</th><th>' . $t('LCP image, mobile')
                . '</th><th>' . $t('LCP image, desktop') . '</th><th>' . $t('Measured') . '</th></tr></thead><tbody>';
            foreach (array_slice($pages, 0, self::SHOWN_PAGES, true) as $path => $entries) {
                $measured = max([0, ...array_column($entries, 't')]);
                echo '<tr><td>' . esc_html((string) $path) . '</td><td>' . esc_html(self::image($entries['m'] ?? null, $texts)) . '</td><td>'
                    . esc_html(self::image($entries['d'] ?? null, $texts)) . '</td><td>' . esc_html(gmdate('Y-m-d', $measured)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js($texts->get('Clear everything learned? Pages fall back to safe defaults until measured again.')) . '\')">'
            . '<input type="hidden" name="action" value="edgeperf_reset">';
        wp_nonce_field('edgeperf_reset');
        submit_button($texts->get('Reset learned data'), 'secondary');
        echo '</form></div>';
    }

    private static function texts(): Texts
    {
        return new Texts(get_user_locale());
    }

    private function authorize(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html(self::texts()->get('Forbidden')), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private function back(string $notice): never
    {
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE . '&edgeperf=' . $notice));
        exit;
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
