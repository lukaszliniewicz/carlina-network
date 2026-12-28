<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Presence of the optional course-structure tables (texts in P2; text
 * translations in P5; sections and unit settings in P7; progression columns
 * in P10).
 *
 * The tables are created only by the WP-CLI command, never on a web request.
 * Writers answer 503 while they are missing; publication, backfill and course
 * deletion treat them as optional, so a site without the migration behaves as
 * before. Each generation has its own probe: a version-1 site keeps serving
 * texts while its translation routes answer 503, and a version-2 site keeps
 * serving texts and translations while its section routes answer 503.
 *
 * The section tables are deliberately not part of what `pages_ready()` means
 * for the lifecycle transaction: that flag is "the text tables" and the course
 * deletion service and publication builder rely on the distinction.
 */
final class IARF_LMS_Course_Structure_Schema {
	/** Schema version written by `wp iarf-lms course-structure apply --yes`. */
	const VERSION = 4;
	const VERSION_OPTION = 'iarf_lms_course_structure_schema_version';

	/** Table suffixes of version 1 (texts). */
	const PAGE_TABLES = array( 'iarf_lms_pages', 'iarf_lms_page_versions' );

	/** Table suffixes of version 2 (text translations). */
	const TRANSLATION_TABLES = array( 'iarf_lms_page_translations' );

	/** Table suffixes of version 3 (sections, unit settings, heading translations). */
	const SECTION_TABLES = array( 'iarf_lms_sections', 'iarf_lms_unit_settings', 'iarf_lms_section_translations' );

	/** @var array<string,bool> Per-request presence cache, keyed by table prefix. */
	private static $pages_ready = array();

	/** @var array<string,bool> Per-request presence cache, keyed by table prefix. */
	private static $translations_ready = array();

	/** @var array<string,bool> Per-request presence cache, keyed by table prefix. */
	private static $sections_ready = array();

	/** @var array<string,bool> Per-request column cache, keyed by prefix|table|column. */
	private static $columns_ready = array();

	/**
	 * Whether both text tables exist. Cached for the request.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function pages_ready( $database = null ) {
		return self::tables_ready( self::PAGE_TABLES, self::$pages_ready, $database );
	}

	/**
	 * Whether the text-translation table exists. Cached for the request.
	 *
	 * Version 1 sites keep `pages_ready()` true and answer translation routes
	 * with 503 `page_translations_unavailable` until the migration is applied.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function translations_ready( $database = null ) {
		return self::tables_ready( self::TRANSLATION_TABLES, self::$translations_ready, $database );
	}

	/**
	 * Whether all three section tables exist. Cached for the request.
	 *
	 * Version 1 and 2 sites keep `pages_ready()` and `translations_ready()` as
	 * they were and answer the section routes with 503 until the migration runs.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function sections_ready( $database = null ) {
		return self::tables_ready( self::SECTION_TABLES, self::$sections_ready, $database );
	}

	/**
	 * Whether the courses table carries the progression mode column (P10).
	 * Cached for the request; a version 3 site answers false.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function units_open_ready( $database = null ) {
		return self::column_ready( 'iarf_lms_courses', 'units_open', $database );
	}

	/**
	 * Whether unit settings carry the release-date column (P10).
	 * Cached for the request; a version 3 site answers false.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function available_at_ready( $database = null ) {
		return self::column_ready( 'iarf_lms_unit_settings', 'available_at', $database );
	}

	/**
	 * Whether both progression columns exist (P10). Cached for the request.
	 *
	 * @param object|null $database WordPress database connection; the global one when null.
	 * @return bool
	 */
	public static function progression_ready( $database = null ) {
		return self::units_open_ready( $database ) && self::available_at_ready( $database );
	}

	/**
	 * @param string      $suffix   Table suffix.
	 * @param string      $column   Column name.
	 * @param object|null $database Database connection.
	 * @return bool
	 */
	private static function column_ready( $suffix, $column, $database ) {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		if ( ! is_object( $database ) || ! isset( $database->prefix ) || ! is_string( $database->prefix ) ) {
			return false;
		}
		$prefix = $database->prefix;
		$key    = $prefix . '|' . $suffix . '|' . $column;
		if ( array_key_exists( $key, self::$columns_ready ) ) {
			return self::$columns_ready[ $key ];
		}
		$table  = $prefix . $suffix;
		$ready  = false;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Schema presence probe, cached per request; suffix and column are fixed literals.
			$found = $database->get_var( $database->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) );
			$ready = $column === $found && '' === (string) ( $database->last_error ?? '' );
		} catch ( Throwable $error ) {
			$ready = false;
		}
		self::$columns_ready[ $key ] = $ready;
		return $ready;
	}

	/**
	 * @param string[]          $suffixes Table suffixes.
	 * @param array<string,bool> $cache   Per-prefix cache, by reference through the caller.
	 * @param object|null       $database Database connection.
	 * @return bool
	 */
	private static function tables_ready( array $suffixes, array &$cache, $database ) {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		if ( ! is_object( $database ) || ! isset( $database->prefix ) || ! is_string( $database->prefix ) ) {
			return false;
		}
		$prefix = $database->prefix;
		if ( array_key_exists( $prefix, $cache ) ) {
			return $cache[ $prefix ];
		}
		$ready = true;
		foreach ( $suffixes as $suffix ) {
			$table = $prefix . $suffix;
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema presence probe, cached per request.
				$found = $database->get_var( $database->prepare( 'SHOW TABLES LIKE %s', $table ) );
			} catch ( Throwable $error ) {
				$found = null;
			}
			if ( $found !== $table ) {
				$ready = false;
				break;
			}
		}
		$cache[ $prefix ] = $ready;
		return $ready;
	}

	/** Forget cached presence (after the command creates tables, and in tests). */
	public static function reset_cache() {
		self::$pages_ready        = array();
		self::$translations_ready = array();
		self::$sections_ready     = array();
		self::$columns_ready      = array();
	}
}
