<?php
/**
 * Audience storage helpers: writes, month keys and clean-up.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database operations shared by the recorder and clean-up hooks.
 */
final class IARF_Audience_Store {
	/** Month keys already read in this request, keyed by month. */
	private static $month_keys = array();

	/**
	 * Forget month keys cached in this request.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$month_keys = array();
	}

	/**
	 * Remove markers and keys of months before the current site month.
	 *
	 * @return void
	 */
	public static function prune() {
		if ( ! IARF_Audience_Schema::ready() ) {
			return;
		}
		global $wpdb;
		$today = (string) current_time( 'Y-m-d' );
		if ( strlen( $today ) < 10 ) {
			return;
		}
		$year_month = substr( $today, 0, 7 );
		$month      = $year_month . '-01';
		$markers    = IARF_Audience_Schema::markers_table();
		$options    = self::options_table();
		$pattern    = self::like_prefix( 'iarf_audience_key_' );
		$cutoff     = 'iarf_audience_key_' . str_replace( '-', '_', $year_month );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily clean-up removes the month's markers after its key is gone.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE month < %s', $markers, $month ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily clean-up removes earlier month keys.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND option_name < %s', $options, $pattern, $cutoff ) );
		self::$month_keys = array();
	}

	/**
	 * Empty all audience tables and remove every month key.
	 *
	 * @return true|WP_Error
	 */
	public static function purge() {
		if ( ! IARF_Audience_Schema::ready() ) {
			return true;
		}
		global $wpdb;
		foreach ( array( IARF_Audience_Schema::daily_table(), IARF_Audience_Schema::monthly_table(), IARF_Audience_Schema::markers_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An explicit administrator purge empties the totals.
			$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
			if ( false === $result ) {
				return new WP_Error( 'audience_purge_failed', 'Audience statistics could not be purged.', array( 'status' => 500 ) );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An explicit administrator purge removes the month keys.
		$keys_deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', self::options_table(), self::like_prefix( 'iarf_audience_key_' ) ) );
		if ( false === $keys_deleted ) {
			return new WP_Error( 'audience_purge_failed', 'Audience month keys could not be removed.', array( 'status' => 500 ) );
		}
		self::$month_keys = array();
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'iarf_audience' );
		}
		return true;
	}

	/**
	 * One multi-row upsert into the daily totals table.
	 *
	 * @param int    $course_id Course id.
	 * @param string $day       Site-local Y-m-d.
	 * @param array  $events    Accepted events.
	 * @param string $audience  member or visitor.
	 * @return int|false
	 */
	public static function write_daily( $course_id, $day, array $events, $audience ) {
		global $wpdb;
		$values = array();
		$params = array( IARF_Audience_Schema::daily_table() );
		foreach ( $events as $event ) {
			$values[] = '(%d, %s, %s, %d, %s, %s, 1)';
			array_push( $params, $course_id, $day, $event['object'], $event['id'], $event['metric'], $audience );
		}
		$sql = 'INSERT INTO %i (course_id, date, object_type, object_id, metric, audience, total) VALUES '
			. implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE total = total + VALUES(total)';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One bounded request upserts its counted events.
		return $wpdb->query( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Insert member markers and upsert people for the newly inserted ones.
	 *
	 * @param int    $course_id Course id.
	 * @param string $month     First day of the site-local month.
	 * @param array  $events    Accepted events.
	 * @param int    $user_id   Member user id.
	 * @return void
	 */
	public static function write_monthly( $course_id, $month, array $events, $user_id ) {
		$key = self::month_key( $month );
		if ( null === $key || '' === $key ) {
			return;
		}
		$specs = array();
		foreach ( $events as $event ) {
			$specs[ $event['object'] . '|' . $event['id'] . '|' . $event['metric'] ] = $event;
			if ( 'video' === $event['object'] && 'start' === $event['metric'] ) {
				$specs[ 'course|' . $course_id . '|watched' ] = array(
					'object' => 'course',
					'id'     => $course_id,
					'metric' => 'watched',
				);
			}
		}

		global $wpdb;
		$markers = IARF_Audience_Schema::markers_table();
		$new     = array();
		foreach ( $specs as $spec ) {
			$message   = $spec['object'] . '|' . $spec['id'] . '|' . $spec['metric'] . '|' . $user_id;
			$marker    = bin2hex( substr( hash_hmac( 'sha256', $message, $key, true ), 0, 16 ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A single atomic marker insert tells whether this member was already counted.
			$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (month, marker) VALUES (%s, UNHEX(%s))', $markers, $month, $marker ) );
			if ( 1 === (int) $inserted ) {
				$new[] = $spec;
			}
		}
		if ( ! $new ) {
			return;
		}

		$values = array();
		$params = array( IARF_Audience_Schema::monthly_table() );
		foreach ( $new as $spec ) {
			$values[] = '(%d, %s, %s, %d, %s, 1)';
			array_push( $params, $course_id, $month, $spec['object'], $spec['id'], $spec['metric'] );
		}
		$sql = 'INSERT INTO %i (course_id, month, object_type, object_id, metric, people) VALUES '
			. implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE people = people + VALUES(people)';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One upsert for the markers this request inserted.
		$wpdb->query( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * The month's HMAC key, created with INSERT IGNORE and read back directly.
	 *
	 * @param string $month First day of the month, Y-m-d.
	 * @return string|null
	 */
	public static function month_key( $month ) {
		if ( isset( self::$month_keys[ $month ] ) ) {
			return self::$month_keys[ $month ];
		}
		global $wpdb;
		$name  = 'iarf_audience_key_' . str_replace( '-', '_', substr( $month, 0, 7 ) );
		$table = self::options_table();
		try {
			$value = bin2hex( random_bytes( 32 ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The option is shared between concurrent first requests of a month and never autoloaded.
			$created = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $table, $name, $value ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read back the persisted key after INSERT IGNORE so concurrent requests agree.
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table, $name ) );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		if ( 1 === (int) $created ) {
			// The first member of a new month: the last month's key goes now, whatever the daily clean-up does.
			self::prune();
		}
		self::$month_keys[ $month ] = $stored;
		return $stored;
	}

	/**
	 * The options table name in the current database connection.
	 *
	 * @return string
	 */
	public static function options_table() {
		global $wpdb;
		if ( isset( $wpdb->options ) && is_string( $wpdb->options ) && '' !== $wpdb->options ) {
			return $wpdb->options;
		}
		return (string) ( $wpdb->prefix ?? '' ) . 'options';
	}

	/**
	 * Escape a LIKE prefix, using the connection's helper when present.
	 *
	 * @param string $prefix Literal prefix.
	 * @return string
	 */
	public static function like_prefix( $prefix ) {
		global $wpdb;
		if ( method_exists( $wpdb, 'esc_like' ) ) {
			return $wpdb->esc_like( $prefix ) . '%';
		}
		return addcslashes( $prefix, '_%\\' ) . '%';
	}
}
