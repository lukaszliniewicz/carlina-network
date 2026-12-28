<?php

declare(strict_types=1);

/**
 * Calendar activity-card render contract.
 *
 * Executes the real server renderer (iarf_cal_get_activity_card_html,
 * the [iarf-cal-activity-card] shortcode behind the "posted a new event"
 * activity items) with stubbed WordPress APIs and asserts the emitted
 * card contract plus dark heading/excerpt coverage in both stylesheets
 * that can paint it: the Calendar asset (iarf-cal-activity.css, legacy
 * activity pages) and the Network compat block (frontend/src/index.css,
 * React feed canvas).
 */

$root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $root . '/' );
}

$captured_shortcodes = array();
$captured_filters = array();

function add_shortcode( $tag, $callback ) {
    global $captured_shortcodes;
    $captured_shortcodes[ $tag ] = $callback;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
    global $captured_filters;
    $captured_filters[ $hook ] = $callback;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
}

function shortcode_atts( $defaults, $atts, $shortcode = '' ) {
    $atts = is_array( $atts ) ? $atts : array();
    $merged = array();
    foreach ( (array) $defaults as $key => $default ) {
        $lower = strtolower( (string) $key );
        $merged[ $key ] = array_key_exists( $lower, $atts ) ? $atts[ $lower ] : $default;
    }
    return $merged;
}

function esc_url( $url ) {
    return str_replace( array( '"', '<', '>' ), array( '%22', '%3C', '%3E' ), (string) $url );
}

function esc_attr( $text ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html( $text ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html__( $text, $domain = null ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function __( $text, $domain = null ) {
    return (string) $text;
}

function _x( $text, $context = null, $domain = null ) {
    return (string) $text;
}

function wp_date( $format, $timestamp = null, $timezone = null ) {
    $date = new DateTimeImmutable( '@' . (int) $timestamp );
    if ( $timezone instanceof DateTimeZone ) {
        $date = $date->setTimezone( $timezone );
    }
    return $date->format( (string) $format );
}

function wp_strip_all_tags( $text ) {
    return trim( preg_replace( '/<[^>]*>/', ' ', (string) $text ) );
}

function wp_trim_words( $text, $count = 55, $more = null ) {
    $words = preg_split( '/\s+/', trim( (string) $text ) );
    if ( count( $words ) <= $count ) {
        return implode( ' ', $words );
    }
    return implode( ' ', array_slice( $words, 0, $count ) ) . ( $more ?? '&hellip;' );
}

final class IARF_Cal_Database {
    public static $event = null;

    public static function get_viewable_event( $event_id ) {
        if ( null === self::$event || (int) $event_id !== (int) self::$event->id ) {
            return null;
        }
        return self::$event;
    }
}

final class IARF_Cal_Helpers {
    public static function prepare_event_for_display( $event ) {
        return $event;
    }

    public static function get_event_url( $event ) {
        return 'https://example.invalid/events/' . (int) $event->id;
    }
}

require_once $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-buddypress.php';

$event = new stdClass();
$event->id = 7;
$event->title = 'Autumn Equinox Gathering <Celebration>';
$event->description = '<p>Join us for an <strong>evening</strong> of dialogue, music &amp; shared reflection.</p><p>All chapters welcome.</p>';
$event->start_date = '2026-10-12 17:00:00';
$event->all_day = false;
$event->event_timezone = '';
$event->location_type = 'online';
$event->country = '';
$event->image_sizes = array();
$event->image_url = '';
IARF_Cal_Database::$event = $event;

$read = static function ( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $path );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$path}.\n" );
        exit( 1 );
    }
    return $contents;
};

$html = iarf_cal_get_activity_card_html( 7 );
$missing_html = iarf_cal_get_activity_card_html( 999 );
$shortcode_html = call_user_func( $captured_shortcodes['iarf-cal-activity-card'], array( 'event_id' => 7 ) );
$shortcode_empty = call_user_func( $captured_shortcodes['iarf-cal-activity-card'], array( 'event_id' => 0 ) );

$activity_css = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/assets/css/iarf-cal-activity.css' );
$compat_css = $read( 'frontend/src/index.css' );

$css_has = static function ( string $css, string $selector, string $token ): bool {
    $pos = 0;
    while ( false !== ( $at = strpos( $css, $selector, $pos ) ) ) {
        $end = strpos( $css, '}', $at );
        if ( false !== $end && str_contains( substr( $css, $at, $end - $at ), $token ) ) {
            return true;
        }
        $pos = $at + 1;
    }
    return false;
};

$checks = array(
    'shortcode iarf-cal-activity-card is registered' =>
        isset( $captured_shortcodes['iarf-cal-activity-card'] )
        && is_callable( $captured_shortcodes['iarf-cal-activity-card'] ),
    'activity content filter renders the rich card' =>
        isset( $captured_filters['bp_get_activity_content_body'] )
        && $captured_filters['bp_get_activity_content_body'] === 'iarf_cal_render_activity_content',
    'rendered card keeps the stable hook contract' =>
        str_contains( $html, 'class="iarf-cal-bp-card"' )
        && str_contains( $html, 'iarf-cal-bp-card-title' )
        && str_contains( $html, 'iarf-cal-bp-card-desc' )
        && str_contains( $html, 'iarf-cal-bp-card-meta' )
        && str_contains( $html, 'iarf-cal-bp-card-badge' ),
    'rendered heading links the event with escaped title' =>
        str_contains( $html, '<a href="https://example.invalid/events/7">Autumn Equinox Gathering &lt;Celebration&gt;</a>' ),
    'rendered excerpt strips tags and trims words' =>
        str_contains( $html, 'evening of dialogue' ) && ! str_contains( $html, '<strong>' ),
    'rendered excerpt keeps the gap between paragraphs and escapes "&" once' =>
        str_contains( $html, 'music &amp; shared reflection. All chapters welcome.' )
        && ! str_contains( $html, '&amp;amp;' ),
    'rendered card inherits appearance scope (no own v1 island)' =>
        ! str_contains( $html, 'data-iarf-appearance' ),
    'unknown events and empty shortcodes render nothing' =>
        '' === $missing_html && '' === $shortcode_empty && $shortcode_html === $html,
    'activity stylesheet darkens the heading to the text tone' =>
        $css_has( $activity_css, '.iarf-cal-bp-card-title a', '--iarf-appearance-text' ),
    'activity stylesheet darkens the excerpt to the muted tone' =>
        $css_has( $activity_css, '.iarf-cal-bp-card-desc', '--iarf-appearance-muted' ),
    'activity stylesheet dark covers badge, meta, surface and focus' =>
        $css_has( $activity_css, '.iarf-cal-bp-card-badge', '--iarf-appearance-info-surface' )
        && $css_has( $activity_css, '.iarf-cal-bp-card-meta', '--iarf-appearance-muted' )
        && $css_has( $activity_css, '.iarf-cal-bp-card', '--iarf-appearance-surface' )
        && str_contains( $activity_css, '.iarf-cal-bp-card :focus-visible' ),
    'activity stylesheet dark stays bound-gated with an OS fallback' =>
        str_contains( $activity_css, "html[data-iarf-mode='dark']" )
        && str_contains( $activity_css, '@media (prefers-color-scheme: dark)' )
        && str_contains( $activity_css, 'html:not([data-iarf-mode])' )
        && ! preg_match( '/(^|\s)\.dark[\s,{]/', $activity_css )
        && ! str_contains( $activity_css, 'invert(' ),
    'compat block darkens the feed heading/excerpt pair' =>
        $css_has( $compat_css, '.iarf-cal-bp-card-title', '--iarf-appearance-text' )
        && $css_has( $compat_css, '.iarf-cal-bp-card-desc', '--iarf-appearance-muted' )
        && $css_has( $compat_css, '.iarf-cal-bp-card-badge', '--iarf-appearance-info-surface' ),
    'compat dark rules are bound-gated, not global' =>
        str_contains( $compat_css, "html[data-iarf-mode='dark']" ),
);

$failures = array();
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) {
        $failures[] = $name;
    }
}

if ( $failures ) {
    fwrite( STDERR, "Calendar activity-card render contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Calendar activity-card render contract passed (' . count( $checks ) . " checks).\n";
