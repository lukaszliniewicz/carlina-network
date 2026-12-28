<?php
/**
 * The calendar reads its worship catalogue only from the source a site supplies with the iarf_cal_worship_source filter,
 * and uses that source's answers as given. Without a source, worship is unavailable and its audience check fails closed.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['worship_filters']  = array();
$GLOBALS['worship_can_view'] = true;

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_data(): array {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function __( string $text, string $domain = '' ): string {
	return $text;
}

function rest_authorization_required_code(): int {
	return 401;
}

function apply_filters( string $tag, $value, ...$args ) {
	foreach ( $GLOBALS['worship_filters'][ $tag ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function sanitize_key( $key ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$assertions = 0;
function worship_source_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// 1. Nothing supplies a catalogue: worship is unavailable, the audience check fails closed and the calendar's rules apply.
worship_source_assert( null === IARF_Cal_Worship_Catalogue::source(), 'nothing supplies a source without a filter answer' );
worship_source_assert( false === IARF_Cal_Worship_Catalogue::available(), 'worship is unavailable without a source' );
$denied = IARF_Cal_Worship_Catalogue::audience_check();
worship_source_assert( $denied instanceof WP_Error && 503 === ( $denied->get_error_data()['status'] ?? null ), 'the audience check fails closed with 503 without a source' );
worship_source_assert( '' === IARF_Cal_Worship_Catalogue::cache_version(), 'there is no cache version without a source' );
worship_source_assert( 'example' === IARF_Cal_Worship_Catalogue::normalize_region( ' Example ' ), 'the region falls back to the calendar rule' );
worship_source_assert( 'example' === IARF_Cal_Worship_Catalogue::search_text( 'Example' ), 'the search text falls back to the calendar rule' );
$GLOBALS['worship_filters']['iarf_cal_worship_source'][] = static fn( $value ) => new stdClass();
worship_source_assert( null === IARF_Cal_Worship_Catalogue::source(), 'an answer that is not a worship source supplies nothing' );
$GLOBALS['worship_filters'] = array();

// 2. A site supplies a source: its answers are used, and its refusals are kept.
$stand_in = new Worship_Source_Stand_In(
	array(
		'cache_version'         => 'stand-in-1',
		'current_user_can_view' => static fn() => $GLOBALS['worship_can_view'],
		'search_text'           => static fn( string $text ) => 'stand-in:' . $text,
	)
);
$GLOBALS['worship_filters']['iarf_cal_worship_source'][] = static fn( $value ) => $stand_in;
worship_source_assert( $stand_in === IARF_Cal_Worship_Catalogue::source(), 'a filter answer is the source' );
worship_source_assert( IARF_Cal_Worship_Catalogue::available(), 'worship is available when a site supplies it' );
worship_source_assert( 'stand-in-1' === IARF_Cal_Worship_Catalogue::cache_version(), 'the cache version comes from the supplier' );
worship_source_assert( true === IARF_Cal_Worship_Catalogue::audience_check(), 'a viewer the supplier allows passes the audience check' );
$GLOBALS['worship_can_view'] = false;
$refused = IARF_Cal_Worship_Catalogue::audience_check();
worship_source_assert( $refused instanceof WP_Error && 'iarf_cal_worship_forbidden' === $refused->get_error_code(), 'a viewer the supplier refuses gets the forbidden error' );
$GLOBALS['worship_can_view'] = true;
worship_source_assert( 'stand-in:Example' === IARF_Cal_Worship_Catalogue::search_text( 'Example' ), 'the search text comes from the supplier' );
worship_source_assert( 'example' === IARF_Cal_Worship_Catalogue::normalize_region( 'Example' ), 'a supplier with no region answer keeps the calendar rule' );

echo "Calendar worship source test passed ({$assertions} assertions).\n";
