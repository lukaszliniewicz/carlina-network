<?php
/**
 * The calendar's public cache holds translated text (event and series names, labels), so its key
 * carries the resolved language (TR-69): a signed-out visitor on /pl/ and one on an English page
 * asking the same question must not share an entry. The key reads determine_locale(), never the
 * `_iarf_locale` request parameter, which Network drops before dispatch.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['cache_locale']  = 'en_GB';
$GLOBALS['cache_options'] = [ 'iarf_cal_public_cache_version' => 'v-1' ];

function determine_locale() { return $GLOBALS['cache_locale']; }
function get_locale() { return 'en_GB'; }
function get_current_blog_id() { return 1; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_option( $key, $default = false ) { return $GLOBALS['cache_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['cache_options'][ $key ] = $value; return true; }
function apply_filters( $hook, $value ) { return $value; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

$failures = [];
$checks   = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $condition ) $failures[] = $message;
};

$params = [ 'start' => '2027-01-01', 'end' => '2027-02-01', 'per_page' => 500 ];

$GLOBALS['cache_locale'] = 'en_GB';
$english                 = iarf_cal_public_cache_key( 'events', $params );
$GLOBALS['cache_locale'] = 'pl_PL';
$polish                  = iarf_cal_public_cache_key( 'events', $params );
$GLOBALS['cache_locale'] = 'de_DE_formal';
$german                  = iarf_cal_public_cache_key( 'events', $params );

$assert( $english !== $polish, 'The same parameters in pl_PL and en_GB give different keys.' );
$assert( $german !== $polish && $german !== $english, 'Every resolved language has its own key.' );

$GLOBALS['cache_locale'] = 'pl_PL';
$assert( iarf_cal_public_cache_key( 'events', $params ) === $polish, 'The same language and parameters give the same key, so the cache still hits.' );
$assert( iarf_cal_public_cache_key( 'worship', $params ) !== $polish, 'The cache type still separates keys.' );
$assert( str_starts_with( $polish, 'iarf_cal_' ) && strlen( $polish ) === 41, 'The key keeps its prefix and length.' );

if ( $failures ) {
    fwrite( STDERR, "Calendar public cache locale test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Calendar public cache locale test passed ({$checks} checks).\n";
