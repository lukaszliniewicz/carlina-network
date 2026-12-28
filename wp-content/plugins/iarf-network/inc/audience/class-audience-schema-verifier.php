<?php
/**
 * Physical shape verification for the audience tables.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies the three audience tables, their columns and their keys.
 */
final class IARF_Audience_Schema_Verifier {
	/**
	 * Verify all three tables.
	 *
	 * @return true|WP_Error
	 */
	public static function verify() {
		foreach ( array( 'daily', 'monthly', 'markers' ) as $name ) {
			$verified = self::verify_table( $name );
			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
		}
		return true;
	}

	/**
	 * Verify one table's existence, columns and keys.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return true|WP_Error
	 */
	private static function verify_table( $name ) {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			return new WP_Error( 'audience_schema_invalid_prefix', 'Invalid audience table prefix.' );
		}
		if ( ! IARF_Audience_Schema::table_exists( $name ) ) {
			return new WP_Error( 'audience_schema_missing', 'An audience table is missing.' );
		}
		$table = IARF_Audience_Schema::table( $name );

		$wpdb->last_error = '';
		try {
			$rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		} catch ( Throwable $error ) {
			$rows = null;
		}
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ) {
			return new WP_Error( 'audience_schema_columns_unreadable', 'Audience columns could not be verified.' );
		}
		$columns = array();
		foreach ( $rows as $row ) {
			$row   = (array) $row;
			$field = (string) ( $row['Field'] ?? '' );
			if ( '' !== $field ) {
				$columns[ $field ] = $row;
			}
		}
		$expected_columns = self::expected_columns( $name );
		if ( array_diff( array_keys( $expected_columns ), array_keys( $columns ) ) ) {
			return new WP_Error( 'audience_schema_columns_missing', 'Audience columns are missing.' );
		}
		if ( array_diff( array_keys( $columns ), array_keys( $expected_columns ) ) ) {
			return new WP_Error( 'audience_schema_columns_unexpected', 'Audience columns have an unexpected shape.' );
		}
		foreach ( $expected_columns as $field => $expected ) {
			$row              = $columns[ $field ];
			$actual_type      = self::normalise_type( (string) ( $row['Type'] ?? '' ) );
			$actual_null      = strtoupper( (string) ( $row['Null'] ?? '' ) );
			$actual_default   = array_key_exists( 'Default', $row ) ? $row['Default'] : null;
			$expected_default = $expected['default'];
			$default_ok       = null === $expected_default
				? null === $actual_default
				: (string) $actual_default === $expected_default;
			$extra_ok         = array_key_exists( 'Extra', $row )
				? strtolower( trim( (string) $row['Extra'] ) ) === $expected['extra']
				: '' === $expected['extra'];
			if ( $actual_type !== $expected['type']
				|| $actual_null !== $expected['null']
				|| ! $default_ok
				|| ! $extra_ok ) {
				return new WP_Error( 'audience_schema_column_shape', 'Audience column ' . $field . ' has an unexpected shape.' );
			}
		}

		$wpdb->last_error = '';
		try {
			$index_rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		} catch ( Throwable $error ) {
			$index_rows = null;
		}
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $index_rows ) ) {
			return new WP_Error( 'audience_schema_keys_unreadable', 'Audience keys could not be verified.' );
		}
		$indexes = array();
		foreach ( $index_rows as $index_row ) {
			$index_row = (array) $index_row;
			$key_name  = (string) ( $index_row['Key_name'] ?? '' );
			if ( '' === $key_name ) {
				continue;
			}
			$indexes[ $key_name ][] = $index_row;
		}
		foreach ( self::expected_keys( $name ) as $key_name => $shape ) {
			if ( ! isset( $indexes[ $key_name ] ) ) {
				return new WP_Error( 'audience_schema_key_missing', 'The audience key ' . $key_name . ' is missing.' );
			}
			$entries = $indexes[ $key_name ];
			$has_non_unique = true;
			foreach ( $entries as $entry ) {
				if ( ! array_key_exists( 'Non_unique', $entry ) ) {
					$has_non_unique = false;
					break;
				}
			}
			if ( $has_non_unique ) {
				$expected_non_unique = $shape['unique'] ? '0' : '1';
				foreach ( $entries as $entry ) {
					if ( (string) $entry['Non_unique'] !== $expected_non_unique ) {
						return new WP_Error( 'audience_schema_key_shape', 'The audience key ' . $key_name . ' has an unexpected shape.' );
					}
				}
			}
			$has_columns = true;
			foreach ( $entries as $entry ) {
				if ( ! array_key_exists( 'Column_name', $entry ) ) {
					$has_columns = false;
					break;
				}
			}
			if ( $has_columns ) {
				usort(
					$entries,
					static function ( $left, $right ) {
						return (int) ( $left['Seq_in_index'] ?? 0 ) <=> (int) ( $right['Seq_in_index'] ?? 0 );
					}
				);
				$columns_list = array_map(
					static function ( $entry ) {
						return (string) $entry['Column_name'];
					},
					$entries
				);
				if ( $columns_list !== $shape['columns'] ) {
					return new WP_Error( 'audience_schema_key_shape', 'The audience key ' . $key_name . ' has unexpected columns.' );
				}
			}
		}
		return true;
	}

	/**
	 * Expected physical column shapes for one table.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return array<string,array{type:string,null:string,default:?string,extra:string}>
	 */
	private static function expected_columns( $name ) {
		if ( 'daily' === $name ) {
			return array(
				'course_id'   => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'date'        => array( 'type' => 'date', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'object_type' => array( 'type' => 'varchar(20)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'object_id'   => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'metric'      => array( 'type' => 'varchar(20)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'audience'    => array( 'type' => 'varchar(10)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'total'       => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			);
		}
		if ( 'monthly' === $name ) {
			return array(
				'course_id'   => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'month'       => array( 'type' => 'date', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'object_type' => array( 'type' => 'varchar(20)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'object_id'   => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'metric'      => array( 'type' => 'varchar(20)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
				'people'      => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			);
		}
		return array(
			'month'  => array( 'type' => 'date', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'marker' => array( 'type' => 'binary(16)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
		);
	}

	/**
	 * Expected key shapes for one table.
	 *
	 * @param string $name One of daily, monthly or markers.
	 * @return array<string,array{columns:string[],unique:bool}>
	 */
	private static function expected_keys( $name ) {
		if ( 'daily' === $name ) {
			return array(
				'PRIMARY'     => array( 'columns' => array( 'course_id', 'date', 'object_type', 'object_id', 'metric', 'audience' ), 'unique' => true ),
				'date_course' => array( 'columns' => array( 'date', 'course_id' ), 'unique' => false ),
			);
		}
		if ( 'monthly' === $name ) {
			return array(
				'PRIMARY'      => array( 'columns' => array( 'course_id', 'month', 'object_type', 'object_id', 'metric' ), 'unique' => true ),
				'month_course' => array( 'columns' => array( 'month', 'course_id' ), 'unique' => false ),
			);
		}
		return array(
			'PRIMARY' => array( 'columns' => array( 'month', 'marker' ), 'unique' => true ),
		);
	}

	/**
	 * Drop integer display width so equivalent MySQL spellings compare equal.
	 *
	 * @param string $type Column type.
	 * @return string
	 */
	private static function normalise_type( $type ) {
		$type = strtolower( trim( (string) $type ) );
		$type = (string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type );
		return trim( (string) preg_replace( '/\s+/', ' ', $type ) );
	}
}
