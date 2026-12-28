<?php
/**
 * Renders every iCalendar fixture case through the entry point of each writer. The fixture test compares the
 * result with the files beside this one; the same function recorded them.
 *
 * @return array<string,string> Fixture name => calendar text, with DTSTAMP values masked.
 */

declare(strict_types=1);

require_once __DIR__ . '/stubs.php';

date_default_timezone_set( 'UTC' );

function ics_fixture_mask( string $ics ): string {
	return (string) preg_replace( '/^DTSTAMP:\d{8}T\d{6}Z/m', 'DTSTAMP:19700101T000000Z', $ics );
}

function ics_fixture_render(): array {
	$root    = dirname( __DIR__, 3 ) . '/wp-content/plugins/iarf-network';
	$inputs  = require __DIR__ . '/inputs.php';
	$outputs = [];

	require_once $root . '/inc/plain-text.php';
	require_once $root . '/inc/modules/events/calendar/includes/traits/trait-iarf-cal-context-helpers.php';
	require_once $root . '/inc/modules/events/calendar/includes/traits/trait-iarf-cal-media-export-helpers.php';
	require_once $root . '/inc/services/class-personal-calendar-service.php';
	require_once $root . '/inc/services/class-meetings-service.php';

	$event_export = new class {
		use IARF_Cal_Context_Helpers_Trait;
		use IARF_Cal_Media_Export_Helpers_Trait;
	};
	foreach ( $inputs['event_export'] as $case => $row ) {
		$outputs[ 'event_export.' . $case ] = ics_fixture_mask( $event_export::build_ics( (object) $row ) );
	}

	$personal = new IARF_Personal_Calendar_Service();
	$to_ics   = new ReflectionMethod( IARF_Personal_Calendar_Service::class, 'calendar_to_ics' );
	foreach ( $inputs['personal_feed'] as $case => $item ) {
		$outputs[ 'personal_feed.' . $case ] = ics_fixture_mask( (string) $to_ics->invoke( $personal, [ $item ], 'Fixture calendar' ) );
	}
	$outputs['personal_feed.subscription_all'] = ics_fixture_mask(
		(string) $to_ics->invoke( $personal, array_values( $inputs['personal_feed'] ), 'Fixture feed', true )
	);

	$meetings = new IARF_Meetings_Service();
	foreach ( $inputs['meeting'] as $case => $meeting ) {
		$outputs[ 'meeting.' . $case ] = ics_fixture_mask( (string) $meetings->generate_ics_file( $meeting ) );
	}

	ksort( $outputs );
	return $outputs;
}
