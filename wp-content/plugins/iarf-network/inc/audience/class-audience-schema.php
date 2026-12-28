<?php
/**
 * Storage for course audience statistics.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-audience-schema-verifier.php';

/**
 * Creates and verifies the three audience totals tables.
 *
 * The schema marker is written only after all three tables, their columns and
 * their keys verify. A missing or wrong-shaped schema stays closed: nothing is
 * counted or reported until a later verified install stamps the marker.
 */
final class IARF_Audience_Schema {
	/** Schema version written after all three tables verify. */
	const OPTION  = 'iarf_audience_db_version';
	const VERSION = '1';

	/** Short install lock and failure backoff, both in the options table. */
	const LOCK_OPTION     = 'iarf_audience_install_lock';
	const BACKOFF_OPTION  = 'iarf_audience_install_retry_after';
	const LOCK_TTL        = 60;
	const BACKOFF_SECONDS = 300;

	/**
	 * Register the init hook that installs the schema when its marker differs.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
	}

	/**
	 * Fully qualified audience table name.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		$suffixes = array(
			'daily'   => 'iarf_audience_daily',
			'monthly' => 'iarf_audience_monthly',
			'markers' => 'iarf_audience_markers',
		);
		if ( ! isset( $suffixes[ $name ] ) ) {
			throw new InvalidArgumentException( 'Unknown audience table.' );
		}
		return (string) ( $wpdb->prefix ?? '' ) . $suffixes[ $name ];
	}

	/**
	 * Daily totals table name.
	 *
	 * @return string
	 */
	public static function daily_table() {
		return self::table( 'daily' );
	}

	/**
	 * Monthly people table name.
	 *
	 * @return string
	 */
	public static function monthly_table() {
		return self::table( 'monthly' );
	}

	/**
	 * Monthly marker table name.
	 *
	 * @return string
	 */
	public static function markers_table() {
		return self::table( 'markers' );
	}

	/**
	 * Whether the schema marker proves all three tables are installed.
	 * This is deliberately a single option read.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::VERSION === (string) get_option( self::OPTION, '' );
	}

	/**
	 * Install the schema on init when the marker differs, serialising requests
	 * and backing off after a failed install.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::ready() ) {
			return;
		}
		if ( (int) get_option( self::BACKOFF_OPTION, 0 ) > time() ) {
			return;
		}
		if ( ! self::acquire_lock() ) {
			return;
		}
		try {
			if ( self::ready() ) {
				return;
			}
			if ( (int) get_option( self::BACKOFF_OPTION, 0 ) > time() ) {
				return;
			}
			$result = self::install();
			if ( is_wp_error( $result ) ) {
				self::back_off();
				return;
			}
			if ( function_exists( 'delete_option' ) ) {
				delete_option( self::BACKOFF_OPTION );
			}
		} catch ( Throwable $error ) {
			self::back_off();
		} finally {
			self::release_lock();
		}
	}

	/**
	 * CREATE TABLE statement for one audience table.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return string
	 */
	public static function table_sql( $name ) {
		global $wpdb;
		$table           = self::table( $name );
		$charset_collate = $wpdb->get_charset_collate();
		if ( 'daily' === $name ) {
			return "CREATE TABLE {$table} (
				course_id bigint unsigned NOT NULL,
				date date NOT NULL,
				object_type varchar(20) NOT NULL,
				object_id bigint unsigned NOT NULL,
				metric varchar(20) NOT NULL,
				audience varchar(10) NOT NULL,
				total bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (course_id, date, object_type, object_id, metric, audience),
				KEY date_course (date, course_id)
			) ENGINE=InnoDB {$charset_collate};";
		}
		if ( 'monthly' === $name ) {
			return "CREATE TABLE {$table} (
				course_id bigint unsigned NOT NULL,
				month date NOT NULL,
				object_type varchar(20) NOT NULL,
				object_id bigint unsigned NOT NULL,
				metric varchar(20) NOT NULL,
				people bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (course_id, month, object_type, object_id, metric),
				KEY month_course (month, course_id)
			) ENGINE=InnoDB {$charset_collate};";
		}
		return "CREATE TABLE {$table} (
			month date NOT NULL,
			marker binary(16) NOT NULL,
			PRIMARY KEY  (month, marker)
		) ENGINE=InnoDB {$charset_collate};";
	}

	/**
	 * Whether one audience table exists.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return bool
	 */
	public static function table_exists( $name ) {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			return false;
		}
		$table            = self::table( $name );
		$wpdb->last_error = '';
		try {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return false;
		}
		return $found === $table && '' === (string) ( $wpdb->last_error ?? '' );
	}

	/**
	 * Verify all three tables, their columns and their keys.
	 *
	 * @return true|WP_Error
	 */
	public static function verify() {
		return IARF_Audience_Schema_Verifier::verify();
	}

	/**
	 * Create missing tables, verify all three and only then stamp the marker.
	 *
	 * @return true|WP_Error
	 */
	public static function install() {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			return new WP_Error( 'audience_schema_invalid_prefix', 'Invalid audience table prefix.' );
		}

		$missing = array();
		foreach ( array( 'daily', 'monthly', 'markers' ) as $name ) {
			if ( ! self::table_exists( $name ) ) {
				$missing[] = $name;
			}
		}
		if ( $missing ) {
			if ( ! function_exists( 'dbDelta' ) ) {
				$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
				if ( is_file( $upgrade ) ) {
					require_once $upgrade;
				}
			}
			if ( ! function_exists( 'dbDelta' ) ) {
				return new WP_Error( 'audience_schema_unavailable', 'The database schema installer is unavailable.' );
			}
			foreach ( $missing as $name ) {
				$wpdb->last_error = '';
				try {
					dbDelta( self::table_sql( $name ) );
				} catch ( Throwable $error ) {
					return new WP_Error( 'audience_schema_create_failed', 'Could not create the audience tables.' );
				}
				if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
					return new WP_Error( 'audience_schema_create_failed', 'Could not create the audience tables.' );
				}
			}
		}

		$verified = self::verify();
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$wpdb->last_error = '';
		update_option( self::OPTION, self::VERSION, false );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! self::ready() ) {
			return new WP_Error( 'audience_schema_marker_failed', 'Could not persist the audience schema version.' );
		}
		return true;
	}

	/**
	 * Acquire the short install lock.
	 *
	 * @return bool
	 */
	private static function acquire_lock() {
		if ( ! function_exists( 'add_option' ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $held > 0 && time() - $held < self::LOCK_TTL ) {
			return false;
		}
		if ( $held > 0 && function_exists( 'delete_option' ) ) {
			delete_option( self::LOCK_OPTION );
		}
		return (bool) add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Release the short install lock.
	 *
	 * @return void
	 */
	private static function release_lock() {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Record a failed install so later requests wait before trying again.
	 *
	 * @return void
	 */
	private static function back_off() {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::BACKOFF_OPTION, time() + self::BACKOFF_SECONDS, false );
		}
	}
}
