<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Presence of the per-session header layout column.
 *
 * The column (`iarf_lms_syllabus.header_layout`, NULL = inherit the
 * course layout) is created only by the WP-CLI command
 * (`wp iarf-lms session-layout-schema apply --yes`), or by the
 * fresh-install schema. Writers answer with
 * `session_header_layout_schema_unavailable` for a non-null write while
 * it is missing; a null write is a no-op because NULL is the column
 * default. Reads report null while it is missing.
 */
final class IARF_LMS_Session_Header_Layout_Schema {
	/** Schema version written by `wp iarf-lms session-layout-schema apply --yes`. */
	const VERSION = 1;
	const VERSION_OPTION = 'iarf_lms_session_header_layout_schema_version';

	/** @var array<string,bool> Per-request presence cache, keyed by table prefix. */
	private static $column_ready = array();

	/**
	 * Whether the syllabus table provably has the header layout column.
	 * Cached for the request.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function column_ready( $database = null ) {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		if ( ! is_object( $database ) || ! isset( $database->prefix ) || ! is_string( $database->prefix ) ) {
			return false;
		}
		$prefix = $database->prefix;
		if ( array_key_exists( $prefix, self::$column_ready ) ) {
			return self::$column_ready[ $prefix ];
		}
		$ready = false;
		// This probe also runs on catalogue reads, which must not change the
		// caller's wpdb error state, so preserve it around the query.
		$previous_error = isset( $database->last_error ) ? (string) $database->last_error : '';
		try {
			$database->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema presence probe, cached per request.
			$found = $database->get_var( $database->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $prefix . 'iarf_lms_syllabus', 'header_layout' ) );
			$ready = 'header_layout' === $found && '' === (string) $database->last_error;
		} catch ( Throwable $error ) {
			$ready = false;
		}
		$database->last_error = $previous_error;
		self::$column_ready[ $prefix ] = $ready;
		return $ready;
	}

	/** Forget cached presence (after the command adds the column, and in tests). */
	public static function reset_cache() {
		self::$column_ready = array();
	}
}
