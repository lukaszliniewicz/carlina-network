<?php
/**
 * TR-32a: the workbench URL the app's settings carry.
 *
 * The filter is `iarf_network_translation_workbench_url`, arguments
 * `(string $url = '', string $language)`, $language a lowercase primary
 * subtag such as `pl`, or '' — exactly as the theme registers it (step 6):
 * home_url( '/translations/' . $language . '/' ) for a served language
 * other than English (the source language, `en` and `en-*`, always gets
 * the start page), home_url( '/translations/' ) otherwise. The Network
 * validates the answer as an absolute http(s) URL on this host, or drops
 * it to ''.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');

$GLOBALS['iarf_test_filters'] = [];
function add_filter(string $hook, $callback, int $priority = 10, int $accepted_args = 1): void {
    $GLOBALS['iarf_test_filters'][$hook][] = [$callback, $accepted_args];
}
function add_action(...$args): void {}
function apply_filters(string $hook, $value, ...$args) {
    foreach ($GLOBALS['iarf_test_filters'][$hook] ?? [] as [$callback, $accepted]) {
        $value = $callback(...array_slice(array_merge([$value], $args), 0, $accepted));
    }
    return $value;
}
function home_url(string $path = ''): string {
    return 'https://iarf.example' . $path;
}
function esc_url_raw($url): string {
    $url = is_string($url) ? trim($url) : '';
    return 1 === preg_match('#^https://#i', $url) || 1 === preg_match('#^http://#i', $url) ? $url : '';
}
function is_user_logged_in(): bool { return false; }
function get_current_user_id(): int { return 0; }
function get_user_meta(...$args) { return ''; }
function get_user_locale($user_id = 0): string { return 'en_US'; }
function determine_locale(): string { return 'en_US'; }
function load_plugin_textdomain(...$args): void {}
function plugin_basename($file): string { return basename(dirname($file)) . '/' . basename($file); }

$root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once $root . '/inc/localisation.php';

$failures = [];
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) $failures[] = $message;
};

// The theme's own answer, as step 6 registers it: English is the source
// language and never gets its own start page, served or not.
$theme = static function ($url, string $language = ''): string {
    if (is_string($url) && '' !== $url) return $url;
    $is_source = 'en' === $language || str_starts_with($language, 'en-');
    $served = ['en', 'pl'];
    return '' !== $language && !$is_source && in_array($language, $served, true)
        ? home_url('/translations/' . $language . '/')
        : home_url('/translations/');
};
add_filter('iarf_network_translation_workbench_url', $theme, 10, 2);

$assert(
    'https://iarf.example/translations/pl/' === iarf_network_translation_workbench_url('pl-PL'),
    'a Polish interface gets the workbench Polish start page',
);
$assert(
    'https://iarf.example/translations/pl/' === iarf_network_translation_workbench_url('pl'),
    'a primary subtag passes through',
);
$assert(
    'https://iarf.example/translations/' === iarf_network_translation_workbench_url('en-US'),
    'an English interface gets the workbench start page, not /translations/en/',
);
$assert(
    'https://iarf.example/translations/' === iarf_network_translation_workbench_url('xx-YY'),
    'an unserved interface language gets the workbench start page',
);
$assert(
    'https://iarf.example/translations/' === iarf_network_translation_workbench_url(''),
    'no interface language gets the workbench start page',
);

// The language argument is the lowercase primary subtag, or ''.
$seen_language = null;
$GLOBALS['iarf_test_filters']['iarf_network_translation_workbench_url'] = [
    [static function ($url, string $language = '') use (&$seen_language): string {
        $seen_language = $language;
        return 'https://iarf.example/translations/pl/';
    }, 2],
];
iarf_network_translation_workbench_url('PL-pl');
$assert('pl' === $seen_language, 'PL-pl reaches the filter as pl, got ' . var_export($seen_language, true));
iarf_network_translation_workbench_url('123');
$assert('' === $seen_language, 'a non-language locale reaches the filter as the empty string');

// Another host is dropped.
$GLOBALS['iarf_test_filters']['iarf_network_translation_workbench_url'] = [
    [static fn($url, string $language = ''): string => 'https://elsewhere.example/translations/pl/', 2],
];
$assert(
    '' === iarf_network_translation_workbench_url('pl'),
    'a workbench URL on another host is dropped to empty',
);

// A relative address, another scheme and a non-string are dropped.
foreach (['/translations/pl/', 'ftp://iarf.example/translations/pl/'] as $bad) {
    $GLOBALS['iarf_test_filters']['iarf_network_translation_workbench_url'] = [
        [static fn($url, string $language = ''): string => $bad, 2],
    ];
    $assert('' === iarf_network_translation_workbench_url('pl'), 'not an absolute http(s) URL: ' . $bad);
}
$GLOBALS['iarf_test_filters']['iarf_network_translation_workbench_url'] = [
    [static fn($url, string $language = '') => ['https://iarf.example/translations/pl/'], 2],
];
$assert('' === iarf_network_translation_workbench_url('pl'), 'a non-string filter answer is dropped');

// No filter at all: no workbench, the app's own screen is the entry.
$GLOBALS['iarf_test_filters']['iarf_network_translation_workbench_url'] = [];
$assert('' === iarf_network_translation_workbench_url('pl'), 'with no filter the workbench URL is empty');

// The settings the app receives carry it.
$main = (string) file_get_contents($root . '/iarf-network.php');
$assert(
    str_contains($main, "'translations' => [ 'workbench_url' => iarf_network_translation_workbench_url("),
    'the frontend settings carry translations.workbench_url from the helper',
);

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}
echo "Translation workbench URL test passed ({$checks} checks).\n";
