<?php
/**
 * A calendar event's fallback description and its links to the network's own organisers come from the site's values.
 *
 * Runs over the stand-ins in tests/support: a site that sets nothing names itself from the identity option and counts no
 * organiser as its own; a site that sets its own organiser names gets those links.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin_inc . 'network-identity.php';
require_once $plugin_inc . 'site-values.php';
require_once $plugin_inc . 'modules/events/calendar/includes/class-iarf-cal-seo.php';

function calendar_site_values_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Calendar site values test failed: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['stand_in']['options']['iarf_network_identity'] = array( 'name' => 'Example Network', 'short_name' => 'Example' );

// A site that sets nothing.
$event = (object) array( 'title' => 'Evening talk', 'description' => '' );
calendar_site_values_assert(
	iarf_cal_event_seo_description( $event ) === 'Learn about “Evening talk”, an event from the Example Network.',
	'an event without a description must name the site'
);
calendar_site_values_assert(
	iarf_cal_event_seo_description( (object) array( 'title' => 'Evening talk', 'description' => '<p>Written text.</p>' ) ) === 'Written text.',
	'a written description must be kept'
);
calendar_site_values_assert( ! iarf_cal_is_own_organiser( 'IARF Youth Circle' ), 'an organiser must not be the site by default' );
calendar_site_values_assert( iarf_cal_is_own_organiser( 'Example Chapter' ), 'the site name must mark its own organisers by default' );

// A site that sets its own organisation and organiser names.
add_filter( 'iarf_network_organisation_name', static fn( $name ) => 'International Association for Religious Freedom' );
add_filter(
	'iarf_network_own_organiser_names',
	static fn( $names ) => array( 'iarf', 'international association for religious freedom' )
);
calendar_site_values_assert(
	iarf_cal_event_seo_description( $event ) === 'Learn about “Evening talk”, an event from the International Association for Religious Freedom.',
	'the organisation name must reach the fallback description'
);
calendar_site_values_assert( iarf_cal_is_own_organiser( 'IARF Youth Circle' ), 'the short name must mark its organisers' );
calendar_site_values_assert(
	iarf_cal_is_own_organiser( 'International Association for Religious Freedom Trust' ),
	'the long name must mark its organisers'
);
calendar_site_values_assert( ! iarf_cal_is_own_organiser( 'Example Chapter' ), 'another site\'s organiser must not be marked as own' );

echo "Calendar site values test passed\n";
