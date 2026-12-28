<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Storage for login-free course share links.
 *
 * The table is created by the WP-CLI command
 * (`wp iarf-lms share-links-schema apply --yes`) on existing sites and by
 * the fresh-install path. The marker option is stamped only after the
 * physical table shape verifies.
 */
final class IARF_LMS_Share_Link_Schema {
	/** Schema version written after the table verifies. */
	const OPTION = 'iarf_lms_share_links_schema_version';
	const VERSION = '1';

	/**
	 * Fully qualified share link table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return (string) ( $wpdb->prefix ?? '' ) . 'iarf_lms_share_links';
	}

	/**
	 * Whether the schema marker proves the share link table is installed.
	 *
	 * @return bool
	 */
	public static function ready(): bool {
		return self::VERSION === (string) get_option( self::OPTION, '' );
	}

	/**
	 * CREATE TABLE statement for the share link table.
	 *
	 * @return string
	 */
	public static function table_sql(): string {
		global $wpdb;
		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		return "CREATE TABLE $table (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			course_id bigint unsigned NOT NULL,
			syllabus_id bigint unsigned NOT NULL DEFAULT 0,
			selector char(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			include_live tinyint(1) NOT NULL DEFAULT 0,
			note varchar(190) NOT NULL DEFAULT '',
			created_by bigint unsigned NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			revoked_at datetime NULL,
			revoked_by bigint unsigned NOT NULL DEFAULT 0,
			open_count int unsigned NOT NULL DEFAULT 0,
			last_opened_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY selector (selector),
			KEY course_links (course_id, revoked_at, expires_at)
		) ENGINE=InnoDB $charset_collate;";
	}

	/**
	 * Whether the share link table exists in the database.
	 *
	 * @return bool
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) return false;
		$table = self::table();
		$wpdb->last_error = '';
		try {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return false;
		}
		return $found === $table && '' === (string) ( $wpdb->last_error ?? '' );
	}

	/**
	 * Verify the table, its columns and its keys exist with the expected shape.
	 *
	 * @return true|WP_Error
	 */
	public static function verify() {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			return new WP_Error( 'share_links_schema_invalid_prefix', 'Invalid LMS table prefix.' );
		}
		if ( ! self::table_exists() ) {
			return new WP_Error( 'share_links_schema_missing', 'The share links table is missing.' );
		}
		$table = self::table();

		$wpdb->last_error = '';
		try {
			$rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		} catch ( Throwable $error ) {
			$rows = null;
		}
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ) {
			return new WP_Error( 'share_links_schema_columns_unreadable', 'Share link columns could not be verified.' );
		}
		$columns = array();
		foreach ( $rows as $row ) {
			$row   = (array) $row;
			$field = (string) ( $row['Field'] ?? '' );
			if ( '' !== $field ) $columns[ $field ] = $row;
		}
		$expected_columns = self::expected_columns();
		if ( array_diff( array_keys( $expected_columns ), array_keys( $columns ) ) ) {
			return new WP_Error( 'share_links_schema_columns_missing', 'Share link columns are missing.' );
		}
		if ( array_diff( array_keys( $columns ), array_keys( $expected_columns ) ) ) {
			return new WP_Error( 'share_links_schema_columns_unexpected', 'Share link columns have an unexpected shape.' );
		}
		foreach ( $expected_columns as $name => $expected ) {
			$row             = $columns[ $name ];
			$actual_type     = self::normalise_type( (string) ( $row['Type'] ?? '' ) );
			$actual_null     = strtoupper( (string) ( $row['Null'] ?? '' ) );
			$actual_default  = array_key_exists( 'Default', $row ) ? $row['Default'] : null;
			$expected_default = $expected['default'];
			$default_ok      = null === $expected_default
				? null === $actual_default
				: (string) $actual_default === $expected_default;
			$extra_ok        = array_key_exists( 'Extra', $row )
				? strtolower( trim( (string) $row['Extra'] ) ) === $expected['extra']
				: '' === $expected['extra'];
			if ( $actual_type !== $expected['type']
				|| $actual_null !== $expected['null']
				|| ! $default_ok
				|| ! $extra_ok ) {
				return new WP_Error( 'share_links_schema_column_shape', 'Share link column ' . $name . ' has an unexpected shape.' );
			}
		}

		$wpdb->last_error = '';
		try {
			$index_rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		} catch ( Throwable $error ) {
			$index_rows = null;
		}
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $index_rows ) ) {
			return new WP_Error( 'share_links_schema_keys_unreadable', 'Share link keys could not be verified.' );
		}
		$indexes = array();
		foreach ( $index_rows as $index_row ) {
			$index_row = (array) $index_row;
			$key_name  = (string) ( $index_row['Key_name'] ?? '' );
			if ( '' === $key_name ) continue;
			$indexes[ $key_name ][] = $index_row;
		}
		$expected_keys = array(
			'selector'     => array( 'columns' => array( 'selector' ), 'unique' => true ),
			'course_links' => array( 'columns' => array( 'course_id', 'revoked_at', 'expires_at' ), 'unique' => false ),
		);
		foreach ( $expected_keys as $key_name => $shape ) {
			if ( ! isset( $indexes[ $key_name ] ) ) {
				return new WP_Error( 'share_links_schema_key_missing', 'The share link key ' . $key_name . ' is missing.' );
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
						return new WP_Error( 'share_links_schema_key_shape', 'The share link key ' . $key_name . ' has an unexpected shape.' );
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
				usort( $entries, static function( $left, $right ) {
					return (int) ( $left['Seq_in_index'] ?? 0 ) <=> (int) ( $right['Seq_in_index'] ?? 0 );
				} );
				$columns_list = array_map( static function( $entry ) {
					return (string) $entry['Column_name'];
				}, $entries );
				if ( $columns_list !== $shape['columns'] ) {
					return new WP_Error( 'share_links_schema_key_shape', 'The share link key ' . $key_name . ' has unexpected columns.' );
				}
			}
		}
		return true;
	}

	/**
	 * Create the table when missing, verify it, then stamp the schema marker.
	 * An existing table is never altered or dropped.
	 *
	 * @return true|WP_Error
	 */
	public static function install() {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) {
			return new WP_Error( 'share_links_schema_invalid_prefix', 'Invalid LMS table prefix.' );
		}
		$table = self::table();
		$wpdb->last_error = '';
		try {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'share_links_schema_probe_failed', 'Could not inspect the share links table.' );
		}
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return new WP_Error( 'share_links_schema_probe_failed', 'Could not inspect the share links table.' );
		}
		if ( $found !== $table ) {
			if ( ! function_exists( 'dbDelta' ) ) {
				$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
				if ( is_file( $upgrade ) ) require_once $upgrade;
			}
			if ( ! function_exists( 'dbDelta' ) ) {
				return new WP_Error( 'share_links_schema_unavailable', 'The database schema installer is unavailable.' );
			}
			$wpdb->last_error = '';
			try {
				dbDelta( self::table_sql() );
			} catch ( Throwable $error ) {
				return new WP_Error( 'share_links_schema_create_failed', 'Could not create the share links table.' );
			}
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return new WP_Error( 'share_links_schema_create_failed', 'Could not create the share links table.' );
			}
		}
		$verified = self::verify();
		if ( is_wp_error( $verified ) ) return $verified;

		$wpdb->last_error = '';
		update_option( self::OPTION, self::VERSION, false );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! self::ready() ) {
			return new WP_Error( 'share_links_schema_marker_failed', 'Could not persist the share links schema version.' );
		}
		return true;
	}

	/**
	 * Expected physical column shapes.
	 *
	 * @return array<string,array{type:string,null:string,default:?string,extra:string}>
	 */
	private static function expected_columns(): array {
		return array(
			'id'             => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => 'auto_increment' ),
			'course_id'      => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'syllabus_id'    => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			'selector'       => array( 'type' => 'char(16)', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'include_live'   => array( 'type' => 'tinyint', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			'note'           => array( 'type' => 'varchar(190)', 'null' => 'NO', 'default' => '', 'extra' => '' ),
			'created_by'     => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'created_at'     => array( 'type' => 'datetime', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'expires_at'     => array( 'type' => 'datetime', 'null' => 'NO', 'default' => null, 'extra' => '' ),
			'revoked_at'     => array( 'type' => 'datetime', 'null' => 'YES', 'default' => null, 'extra' => '' ),
			'revoked_by'     => array( 'type' => 'bigint unsigned', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			'open_count'     => array( 'type' => 'int unsigned', 'null' => 'NO', 'default' => '0', 'extra' => '' ),
			'last_opened_at' => array( 'type' => 'datetime', 'null' => 'YES', 'default' => null, 'extra' => '' ),
		);
	}

	/**
	 * Drop integer display width so equivalent MySQL spellings compare equal.
	 *
	 * @param string $type Column type.
	 * @return string
	 */
	private static function normalise_type( string $type ): string {
		$type = strtolower( trim( $type ) );
		$type = (string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type );
		return trim( (string) preg_replace( '/\s+/', ' ', $type ) );
	}
}
