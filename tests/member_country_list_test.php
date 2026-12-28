<?php
/**
 * A site can give the member directory its own country list through iarf_member_country_data. A list answered at
 * priority 1 replaces the Network's entries, and the country filter of the member query then matches the site's codes
 * and names.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['country_list_filters'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ): bool {
	$GLOBALS['country_list_filters'][ $tag ][ $priority ][] = $callback;
	return true;
}

// The callbacks of a tag run in priority order, as WordPress runs them.
function apply_filters( $tag, $value, ...$args ) {
	$by_priority = $GLOBALS['country_list_filters'][ $tag ] ?? [];
	ksort( $by_priority );
	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}

function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
// An administrator asks, so that the approval and visibility exclusions stay out of the answer.
function get_current_user_id() { return 1; }
function current_user_can( $capability ) { return 'manage_options' === $capability; }
function iarf_get_xprofile_field_id( $names ) { return in_array( 'Country', (array) $names, true ) ? 7 : 0; }

final class Country_List_Request {
	public function __construct( private array $params ) {}
	public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}

$assertions = 0;
function country_list_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$service = IARF_Member_Query_Privacy_Service::instance();

// The site's list, keyed by ISO code. NL carries the site's own name and XK is a code that the Network's table lacks.
add_filter( 'iarf_member_country_data', static function ( array $data ): array {
	return array_replace( $data, [
		'NL' => [ 'name' => 'The Netherlands', 'dial_code' => '+31' ],
		'UA' => [ 'name' => 'Ukraine', 'dial_code' => '+380' ],
		'XK' => [ 'name' => 'Kosovo', 'dial_code' => '+383' ],
	] );
}, 1 );

$found = $service->filter_member_query_args( [], new Country_List_Request( [
	'countries' => [ 'nl', 'XK', 'kosovo', 'the netherlands', 'Netherlands', 'Ukraine' ],
] ) );
country_list_assert(
	( $found['xprofile_query'][0] ?? null ) === [
		'field'   => 7,
		// "Netherlands" is not expanded: the site's name replaced the Network's for NL.
		'value'   => [ 'nl', 'The Netherlands', 'XK', 'Kosovo', 'kosovo', 'the netherlands', 'NL', 'Netherlands', 'Ukraine', 'UA' ],
		'compare' => 'IN',
	],
	'the country filter matches the codes and names of the site\'s list'
);

$by_profile = $service->filter_member_query_args( [], new Country_List_Request( [
	'profile_fields' => [ 'country' => 'The Netherlands' ],
] ) );
country_list_assert(
	( $by_profile['xprofile_query'][0] ?? null ) === [ 'field' => 7, 'value' => [ 'The Netherlands', 'NL' ], 'compare' => 'IN' ],
	'the country profile filter reads the same list'
);

echo "Member country list test passed ({$assertions} assertions).\n";
