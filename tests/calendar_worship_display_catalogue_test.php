<?php
/**
 * The event-page "Worship catalogue" block must print human labels.
 *
 * Offering type, language and country codes are shown as names ("Live
 * broadcast · Dutch · Netherlands"), the region code is not printed, and two
 * links to the same host URL under the same title are printed once. A country
 * has the name the worship source gives it, else PHP's own.
 *
 * The real display class is loaded with minimal WordPress doubles; the
 * private catalogue renderer is exercised through reflection.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

if (!function_exists('__')) {
    function __($text, $domain = null)
    {
        return $text;
    }
}
if (!function_exists('_x')) {
    function _x($text, $context, $domain = null)
    {
        return $text;
    }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = null)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_html')) {
    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url)
    {
        return trim((string) $url);
    }
}
if (!function_exists('esc_url')) {
    function esc_url($url)
    {
        return htmlspecialchars(trim((string) $url), ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        return -1 === $component ? parse_url($url) : parse_url($url, $component);
    }
}
if (!function_exists('iarf_cal_event_language_choices')) {
    function iarf_cal_event_language_choices()
    {
        return array(
            'default' => 'en',
            'languages' => array(
                array('code' => 'en', 'name' => 'English'),
                array('code' => 'nl', 'name' => 'Dutch'),
                array('code' => 'de', 'name' => 'German'),
            ),
        );
    }
}
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$args)
    {
        return 'iarf_cal_worship_source' === $tag ? ($GLOBALS['worship_source'] ?? $value) : $value;
    }
}

$calendar_includes = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once $calendar_includes . '/class-iarf-cal-worship-catalogue.php';
require_once $calendar_includes . '/class-iarf-cal-display.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$GLOBALS['worship_source'] = new Worship_Source_Stand_In(array(
    'country_name' => static fn(string $code) => array('NL' => 'Netherlands', 'DE' => 'Germany', 'GB' => ' Britain ')[$code] ?? null,
));

function catalogue_display_assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Worship catalogue display failed: {$message}\n");
        exit(1);
    }
}

/**
 * Render the catalogue block for a set of public link projections.
 *
 * @param array<int,array<string,mixed>> $links Link rows.
 * @return string
 */
function catalogue_display_render(array $links): string
{
    $display = new IARF_Cal_Display();
    $method = new ReflectionMethod($display, 'render_worship_catalogue_links');
    $method->setAccessible(true);
    $event = (object) array('worship_links' => $links);
    $html = $method->invoke($display, $event);
    catalogue_display_assert(is_string($html), 'catalogue renderer must return a string');
    return $html;
}

$link = array(
    'title' => 'Sunday worship',
    'organisation_name' => 'IARF Netherlands',
    'community_name' => 'Amsterdam congregation',
    'type' => 'live_broadcast',
    'country' => 'NL',
    'region' => 'NL',
    'offering_id' => 'sunday',
    'languages' => null,
    'offering_languages' => array('nl'),
    'catalogue_url' => 'https://example.test/online-worship/#worship-community-42',
);

$html = catalogue_display_render(array($link));
catalogue_display_assert(false !== strpos($html, 'Live broadcast'), 'type code must print as its human label, got: ' . $html);
catalogue_display_assert(false !== strpos($html, 'Dutch'), 'language code must print as its language name, got: ' . $html);
catalogue_display_assert(false !== strpos($html, 'Netherlands'), 'country code must print as the country name, got: ' . $html);
catalogue_display_assert(false === strpos($html, 'Live Broadcast'), 'raw ucwords type label must not appear');
catalogue_display_assert(false === strpos($html, 'NL'), 'language, country and region codes must not appear, got: ' . $html);

// A projected country_name wins over the catalogue lookup.
$named = $link;
$named['country_name'] = 'The Netherlands';
$named['catalogue_url'] = 'https://example.test/other/';
$named['title'] = 'Other worship';
$html_named = catalogue_display_render(array($named));
catalogue_display_assert(false !== strpos($html_named, 'The Netherlands'), 'projected country_name must be used when present');

// The source's name is printed even where PHP has another one for the code.
$britain = $link;
$britain['country'] = 'gb';
$html_britain = catalogue_display_render(array($britain));
catalogue_display_assert(false !== strpos($html_britain, ' Britain') && false === strpos($html_britain, 'United Kingdom'), 'the source names the country, got: ' . $html_britain);

// PHP names a country that the source does not know, and every country when there is no source.
if (class_exists('Locale')) {
    $france = $link;
    $france['country'] = 'FR';
    catalogue_display_assert(false !== strpos(catalogue_display_render(array($france)), 'France'), 'a country the source does not know must get its usual name');
    $source = $GLOBALS['worship_source'];
    $GLOBALS['worship_source'] = null;
    catalogue_display_assert(false !== strpos(catalogue_display_render(array($britain)), 'United Kingdom'), 'without a source a country must get its usual name');
    $GLOBALS['worship_source'] = $source;
}

// Recording and live meeting labels.
$recording = $link;
$recording['type'] = 'recording';
$recording['offering_languages'] = array('de');
$recording['country'] = 'DE';
$html_recording = catalogue_display_render(array($recording));
catalogue_display_assert(false !== strpos($html_recording, 'Recording'), 'recording type label missing');
catalogue_display_assert(false !== strpos($html_recording, 'German'), 'German language name missing');
catalogue_display_assert(false !== strpos($html_recording, 'Germany'), 'Germany country name missing');

// Duplicate host URL and title print once; a different title prints again.
$duplicate = $link;
$duplicate['offering_id'] = 'sunday-copy';
$different = $link;
$different['offering_id'] = 'sunday-evening';
$different['title'] = 'Evening worship';
$different['catalogue_url'] = $link['catalogue_url'];
$html_dedupe = catalogue_display_render(array($link, $duplicate, $different));
catalogue_display_assert(2 === substr_count($html_dedupe, 'iarf-cal-worship-offering"'), 'duplicate URL and title must print once, got: ' . $html_dedupe);
catalogue_display_assert(false !== strpos($html_dedupe, 'Evening worship'), 'a different title at the same URL must still print');

// Unknown codes fall back to the stored code instead of disappearing.
$unknown = $link;
$unknown['country'] = 'ZZ';
$unknown['offering_languages'] = array('zz');
$unknown['catalogue_url'] = 'https://example.test/unknown/';
$html_unknown = catalogue_display_render(array($unknown));
catalogue_display_assert(false !== strpos($html_unknown, 'ZZ'), 'unknown country code must fall back to the code');
catalogue_display_assert(false !== strpos($html_unknown, 'ZZ'), 'unknown language code must fall back to the code');

echo "Worship catalogue display: all assertions passed\n";
