<?php
/**
 * The real wording of times in mail, for tests that load a notification handler without WordPress.
 * A test sets a member's zone in $GLOBALS['mail_reader_zones'][ $user_id ]; everybody else has none.
 * Require it after the test's own stand-ins.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! function_exists( 'iarf_canonical_iana_timezone' ) ) {
	function iarf_canonical_iana_timezone( $zone ) {
		return in_array( $zone, timezone_identifiers_list(), true ) ? $zone : '';
	}
}
if ( ! function_exists( 'iarf_member_message_timezone' ) ) {
	function iarf_member_message_timezone( int $user_id ): array {
		$zone = $GLOBALS['mail_reader_zones'][ $user_id ] ?? '';
		return '' === $zone ? [ 'zone' => 'UTC', 'source' => 'utc' ] : [ 'zone' => $zone, 'source' => 'calendar' ];
	}
}
if ( ! function_exists( '_x' ) ) {
	function _x( $text, $context, $domain = '' ) {
		return $text;
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
	}
}
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
