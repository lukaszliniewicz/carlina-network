<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Presence of the per-course hour-before reminder column.
 *
 * The column is created only by the WP-CLI command
 * (`wp iarf-lms reminder-schema apply --yes`), or by the fresh-install
 * schema. Writers answer with `hour_before_reminder_schema_unavailable`
 * for a true write while it is missing; a false write is a no-op because
 * it is the column default. Reads report 0 while it is missing.
 */
final class IARF_LMS_Hour_Before_Reminder_Schema {
	/** Schema version written by `wp iarf-lms reminder-schema apply --yes`. */
	const VERSION = 1;
	const VERSION_OPTION = 'iarf_lms_hour_before_reminder_schema_version';

	/** @var array<string,bool> Per-request presence cache, keyed by table prefix. */
	private static $column_ready = array();

	/**
	 * Whether the courses table provably has the hour-before column.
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
		try {
			$database->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema presence probe, cached per request.
			$found = $database->get_var( $database->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $prefix . 'iarf_lms_courses', 'hour_before_reminder' ) );
			$ready = 'hour_before_reminder' === $found && '' === (string) $database->last_error;
		} catch ( Throwable $error ) {
			$ready = false;
		}
		self::$column_ready[ $prefix ] = $ready;
		return $ready;
	}

	/** Forget cached presence (after the command adds the column, and in tests). */
	public static function reset_cache() {
		self::$column_ready = array();
	}
}
