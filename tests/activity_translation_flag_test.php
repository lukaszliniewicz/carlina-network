<?php
/**
 * The app's activity_translation_enabled flag follows the translation store's
 * own status: the switch on and the schema at the version this release
 * installs. From 1.1.819 to 1.1.840 the flag demanded schema version 1 while
 * the store was at 2, so the app never asked for a translated post.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');

$GLOBALS['iarf_test_options'] = [];
function get_option(string $name, $default = false) { return $GLOBALS['iarf_test_options'][$name] ?? $default; }
function add_filter(...$args): void {}
function add_action(...$args): void {}
function apply_filters(string $hook, $value, ...$args) { return $value; }
function load_plugin_textdomain(...$args): void {}
function plugin_basename($file): string { return basename(dirname($file)) . '/' . basename($file); }

$root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once $root . '/inc/localisation.php';
require_once $root . '/inc/localization/class-activity-translation-schema.php';

$failures = 0;
$check = static function (bool $ok, string $what) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) $failures++;
};
$set = static function ($enabled, $version): void {
    $GLOBALS['iarf_test_options'] = ['iarf_activity_translations_enabled' => $enabled, 'iarf_activity_translations_schema_version' => $version];
};

$current = (string) IARF_Activity_Translation_Schema::VERSION;
$set('1', $current);
$check(true === iarf_network_activity_translation_enabled(), "on at the installed schema version ($current)");
$check(2 <= IARF_Activity_Translation_Schema::VERSION, 'the store is past version 1, where the old flag stopped');
$set('1', '1');
$check(false === iarf_network_activity_translation_enabled(), 'off at an older schema version');
$set('', $current);
$check(false === iarf_network_activity_translation_enabled(), 'off when the switch is off');
$set('1', '0');
$check(false === iarf_network_activity_translation_enabled(), 'off before the store is installed');

$source = (string) file_get_contents($root . '/iarf-network.php');
$check(1 === preg_match("/'activity_translation_enabled'\\s*=>\\s*iarf_network_activity_translation_enabled\\(\\)/", $source), 'the app settings use the helper');

if ($failures > 0) { echo "\n$failures activity translation flag checks failed.\n"; exit(1); }
echo "\nActivity translation flag checks passed.\n";
