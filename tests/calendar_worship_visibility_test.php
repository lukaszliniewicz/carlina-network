<?php
/**
 * The worship calendar, its filters and its forms show only when a catalogue supplies worship. Without one, the
 * worship preset renders nothing, the occurrence panel is not printed, no worship links are read, and the flag the
 * settings carry is empty. With a catalogue the same flag is '1' and every screen is as before.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['visibility_filters'] = array();

function __( string $text, string $domain = '' ): string {
	return $text;
}

function apply_filters( string $tag, $value, ...$args ) {
	foreach ( $GLOBALS['visibility_filters'][ $tag ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function do_action( $tag, ...$args ) {
	return null;
}

function get_option( $key, $default = false ) {
	return $default;
}

$root     = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
$calendar = $root . '/inc/modules/events/calendar';
require_once $calendar . '/includes/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$assertions = 0;
function visibility_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// 1. Nothing supplies a catalogue: the flag is empty and the worship preset is hidden, the other presets are not.
visibility_assert( false === IARF_Cal_Worship_Catalogue::available(), 'without a catalogue worship is not available' );
visibility_assert( '' === IARF_Cal_Worship_Catalogue::frontend_flag(), 'without a catalogue the flag is empty' );
visibility_assert( true === IARF_Cal_Worship_Catalogue::hides_preset( 'worship' ), 'without a catalogue the worship preset is hidden' );
visibility_assert( false === IARF_Cal_Worship_Catalogue::hides_preset( 'general' ), 'the general preset is not hidden' );
visibility_assert( false === IARF_Cal_Worship_Catalogue::hides_preset( '' ), 'the default preset is not hidden' );
visibility_assert( false === IARF_Cal_Worship_Catalogue::hides_preset( null ), 'a missing preset is not hidden' );

// 2. Something supplies a catalogue: the flag is '1' and the worship preset shows as before.
$GLOBALS['visibility_filters']['iarf_cal_worship_source'][] = static fn( $value ) => new Worship_Source_Stand_In();
visibility_assert( true === IARF_Cal_Worship_Catalogue::available(), 'a supplied catalogue makes worship available' );
visibility_assert( '1' === IARF_Cal_Worship_Catalogue::frontend_flag(), 'with a catalogue the flag is 1' );
visibility_assert( false === IARF_Cal_Worship_Catalogue::hides_preset( 'worship' ), 'with a catalogue the worship preset is shown' );

// 3. The calendar's settings and the app's settings carry the flag.
$bootstrap = (string) file_get_contents( $calendar . '/iarf-cal.php' );
$start     = strpos( $bootstrap, 'function iarf_cal_get_frontend_script_data(' );
$end       = strpos( $bootstrap, "\nfunction ", (int) $start + 10 );
$script    = substr( $bootstrap, (int) $start, false === $end ? null : $end - (int) $start );
visibility_assert( str_contains( $script, "'worship_available' => IARF_Cal_Worship_Catalogue::frontend_flag()," ), 'the calendar settings carry the worship flag' );
$network = (string) file_get_contents( $root . '/iarf-network.php' );
visibility_assert( str_contains( $network, "'worship_available' => class_exists( 'IARF_Cal_Worship_Catalogue' ) ? IARF_Cal_Worship_Catalogue::frontend_flag() : ''," ), 'the app settings carry the worship flag' );

// 4. The shortcode returns before it prints anything for a hidden worship preset, and reads no worship links without a catalogue.
$display   = (string) file_get_contents( $calendar . '/includes/class-iarf-cal-display.php' );
$resolve   = strpos( $display, "\$atts['preset'] = \$this->resolve_public_preset(" );
$hidden    = strpos( $display, 'IARF_Cal_Worship_Catalogue::hides_preset($atts[\'preset\'])' );
$buffer    = strpos( $display, 'ob_start();', (int) $resolve );
visibility_assert( false !== $resolve && false !== $hidden && $resolve < $hidden && $hidden < $buffer, 'the hidden worship preset returns before the shortcode prints' );
visibility_assert( str_contains( $display, "IARF_Cal_Worship_Query') && IARF_Cal_Worship_Catalogue::available()) {" ), 'the event page reads worship links only with a catalogue' );
$search = (string) file_get_contents( $calendar . '/includes/class-iarf-cal-network-search-provider.php' );
visibility_assert( 1 === preg_match( '/if \( IARF_Cal_Worship_Catalogue::available\(\) \) \{\s*IARF_Cal_Worship_Query::preload_links/', $search ), 'the search provider preloads worship links only with a catalogue' );

// 5. The occurrence panel is printed only inside the catalogue check, and the event form's guard covers both uses of it.
$template = (string) file_get_contents( $calendar . '/includes/templates/event-form.php' );
$check    = strpos( $template, '<?php if (IARF_Cal_Worship_Catalogue::available()) : ?>' );
$panel    = strpos( $template, 'id="iarf-cal-worship-occurrence-panel"' );
$endif    = strpos( $template, '<?php endif; ?>', (int) $panel );
$form     = strpos( $template, '<form id="iarf-cal-event-form"' );
visibility_assert( false !== $check && false !== $panel && $check < $panel && $panel < $endif && $endif < $form, 'the occurrence panel is printed only with a catalogue' );
$series = strpos( $template, 'IARF_Cal_Worship_Series_Storage::is_available()' );
visibility_assert( false !== $series && str_contains( $template, 'class_exists(\'IARF_Cal_REST_Worship_Series_Preview_Controller\')' ), 'the series entry stays behind its own checks' );
$event_form = (string) file_get_contents( $calendar . '/src/js/modules/event-form.js' );
visibility_assert( substr_count( $event_form, 'occurrencePanel.hidden = true;' ) === substr_count( $event_form, 'if ( occurrencePanel ) {' ), 'every use of the occurrence panel in the event form is guarded' );

echo "Calendar worship visibility test passed ({$assertions} assertions).\n";
