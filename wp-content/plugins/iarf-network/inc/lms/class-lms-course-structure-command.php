<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-course-structure-schema.php';

/**
 * Course-structure tables (texts in schema version 1, text translations in 2,
 * sections and unit settings in 3, progression columns in 4).
 *
 * wp iarf-lms course-structure preflight
 * wp iarf-lms course-structure apply --yes
 * wp iarf-lms course-structure verify
 *
 * Only this command creates the tables, with explicit CREATE TABLE IF NOT
 * EXISTS (never dbDelta on a web request). DDL is nontransactional; an
 * interrupted apply is safe to retry. No course, revision, snapshot or
 * notification is touched. Detached texts (whose unit is gone), settings rows
 * whose unit is gone and sections with no units are listed by verify as
 * information; nothing is swept.
 */
final class IARF_LMS_Course_Structure_Command {
	/**
	 * Expected columns: name => normalised type, or [ normalised type, nullable ].
	 *
	 * Only `iarf_lms_unit_settings.section_id` is nullable: NULL means "take the
	 * section of the unit before it". Every other column must be NOT NULL.
	 */
	private const COLUMNS = array(
		'iarf_lms_pages'         => array(
			'id'          => 'bigint unsigned',
			'course_id'   => 'bigint unsigned',
			'syllabus_id' => 'bigint unsigned',
			'title'       => 'text',
			'sort_order'  => 'int',
			'body'        => 'longtext',
			'body_hash'   => 'char(64)',
			'word_count'  => 'int unsigned',
			'outline'     => 'longtext',
			'updated_by'  => 'bigint unsigned',
			'created_at'  => 'datetime',
			'updated_at'  => 'datetime',
		),
		'iarf_lms_page_versions' => array(
			'id'            => 'bigint unsigned',
			'course_id'     => 'bigint unsigned',
			'page_id'       => 'bigint unsigned',
			'language_code' => 'varchar(35)',
			'body_hash'     => 'char(64)',
			'title'         => 'text',
			'body'          => 'longtext',
			'word_count'    => 'int unsigned',
			'outline'       => 'longtext',
			'created_at'    => 'datetime',
		),
		'iarf_lms_page_translations' => array(
			'page_id'          => 'bigint unsigned',
			'course_id'        => 'bigint unsigned',
			'language_code'    => 'varchar(35)',
			'title'            => 'text',
			'body'             => 'longtext',
			'body_hash'        => 'char(64)',
			'word_count'       => 'int unsigned',
			'outline'          => 'longtext',
			'source_body_hash' => 'char(64)',
			'status'           => 'varchar(10)',
			'updated_by'       => 'bigint unsigned',
			'updated_at'       => 'datetime',
		),
		'iarf_lms_sections'      => array(
			'id'          => 'bigint unsigned',
			'course_id'   => 'bigint unsigned',
			'title'       => 'text',
			'description' => 'text',
			'created_at'  => 'datetime',
			'updated_at'  => 'datetime',
		),
		'iarf_lms_unit_settings' => array(
			'syllabus_id' => 'bigint unsigned',
			'course_id'   => 'bigint unsigned',
			// NULL means "the section of the unit before it"; the only nullable column.
			'section_id'  => array( 'bigint unsigned', true ),
			'no_meeting'  => 'tinyint',
		),
		'iarf_lms_section_translations' => array(
			'section_id'    => 'bigint unsigned',
			'language_code' => 'varchar(35)',
			'title'         => 'text',
			'description'   => 'text',
			'status'        => 'varchar(10)',
			'updated_by'    => 'bigint unsigned',
			'updated_at'    => 'datetime',
		),
	);

	/** Expected keys: name => [ unique, columns ]. */
	private const KEYS = array(
		'iarf_lms_pages'         => array(
			'PRIMARY'    => array( true, array( 'id' ) ),
			'unit_order' => array( false, array( 'course_id', 'syllabus_id', 'sort_order', 'id' ) ),
		),
		'iarf_lms_page_versions' => array(
			'PRIMARY'            => array( true, array( 'id' ) ),
			'page_language_hash' => array( true, array( 'page_id', 'language_code', 'body_hash' ) ),
			'course'             => array( false, array( 'course_id' ) ),
		),
		'iarf_lms_page_translations' => array(
			'PRIMARY'         => array( true, array( 'page_id', 'language_code' ) ),
			'course_language' => array( false, array( 'course_id', 'language_code' ) ),
		),
		'iarf_lms_sections'      => array(
			'PRIMARY' => array( true, array( 'id' ) ),
			'course'  => array( false, array( 'course_id' ) ),
		),
		'iarf_lms_unit_settings' => array(
			'PRIMARY'        => array( true, array( 'syllabus_id' ) ),
			'course_section' => array( false, array( 'course_id', 'section_id' ) ),
		),
		'iarf_lms_section_translations' => array(
			'PRIMARY' => array( true, array( 'section_id', 'language_code' ) ),
		),
	);

	/**
	 * Report what apply would do. Changes nothing.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function preflight( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( $report['blockers'] ) WP_CLI::error( implode( '; ', $report['blockers'] ) );
		WP_CLI::success( 'Course-structure preflight complete. No data was changed.' );
	}

	/**
	 * Check tables, engine, columns, keys and the version option.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Course-structure verification failed. Check tables, engines, columns, keys, the version option and blockers in the report.' );
		WP_CLI::success( 'Course-structure schema verified. No data was changed.' );
	}

	/**
	 * Create the missing tables and record the schema version.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Required explicit mutation authorization.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function apply( $args, $assoc_args ) {
		unset( $args );
		if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Explicit --yes is required.' );
		$result = $this->install();
		if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
		$report = $this->audit();
		$this->print_report( $report );
		WP_CLI::success( 'Course-structure schema version ' . IARF_LMS_Course_Structure_Schema::VERSION . ' applied and verified.' );
	}

	/**
	 * Create the missing tables, add the version 4 columns to tables that exist, and
	 * record the schema version. The command and the plugin's update installer share it.
	 *
	 * @return true|WP_Error
	 */
	public function install() {
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) return new WP_Error( 'course_structure_prefix', 'Invalid LMS table prefix.' );
		$lock             = 'iarf_lms_course_structure_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || self::db_failed() ) return new WP_Error( 'course_structure_lock', 'Course-structure migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			$charset = method_exists( $wpdb, 'get_charset_collate' ) ? (string) $wpdb->get_charset_collate() : '';
			foreach ( $this->create_statements( $prefix, $charset ) as $suffix => $sql ) {
				if ( ! $before['tables'][ $suffix ]['present'] ) $this->query( $sql );
			}
			IARF_LMS_Course_Structure_Schema::reset_cache();
			// Version 4 adds two columns to tables that already exist. A table
			// created above already carries its column, so only a still-missing
			// column on a present table is altered.
			$mid = $this->audit();
			foreach ( $this->progression_alters( $prefix ) as $key => $sql ) {
				if ( ! empty( $mid['progression'][ $key ]['table_present'] ) && empty( $mid['progression'][ $key ]['present'] ) ) $this->query( $sql );
			}
			IARF_LMS_Course_Structure_Schema::reset_cache();
			$after = $this->audit();
			if ( $after['blockers'] || ! $after['tables_ready'] || ! $after['progression_ready'] ) {
				throw new RuntimeException( 'Course-structure tables did not verify after CREATE TABLE. ' . implode( '; ', $after['blockers'] ) );
			}
			update_option( IARF_LMS_Course_Structure_Schema::VERSION_OPTION, IARF_LMS_Course_Structure_Schema::VERSION, false );
			IARF_LMS_Course_Structure_Schema::reset_cache();
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) return new WP_Error( 'course_structure_apply', $failure . ' Created tables may remain; correct the cause and retry.' );
		return $this->audit()['verified'] ? true : new WP_Error( 'course_structure_unverified', 'Course-structure schema did not verify after apply.' );
	}

	/**
	 * Explicit DDL for schema version 4.
	 *
	 * @param string $prefix  Validated table prefix.
	 * @param string $charset Site charset/collation clause.
	 * @return array<string,string> suffix => statement.
	 */
	public function create_statements( $prefix, $charset ) {
		$pages        = $prefix . 'iarf_lms_pages';
		$versions     = $prefix . 'iarf_lms_page_versions';
		$translations = $prefix . 'iarf_lms_page_translations';
		$sections     = $prefix . 'iarf_lms_sections';
		$settings     = $prefix . 'iarf_lms_unit_settings';
		$headings     = $prefix . 'iarf_lms_section_translations';
		return array(
			'iarf_lms_pages'         => "CREATE TABLE IF NOT EXISTS `{$pages}` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  course_id bigint unsigned NOT NULL,
  syllabus_id bigint unsigned NOT NULL,
  title text NOT NULL,
  sort_order int NOT NULL DEFAULT 0,
  body longtext NOT NULL,
  body_hash char(64) NOT NULL,
  word_count int unsigned NOT NULL DEFAULT 0,
  outline longtext NOT NULL,
  updated_by bigint unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY unit_order (course_id, syllabus_id, sort_order, id)
) ENGINE=InnoDB {$charset}",
			'iarf_lms_page_versions' => "CREATE TABLE IF NOT EXISTS `{$versions}` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  course_id bigint unsigned NOT NULL,
  page_id bigint unsigned NOT NULL,
  language_code varchar(35) NOT NULL,
  body_hash char(64) NOT NULL,
  title text NOT NULL,
  body longtext NOT NULL,
  word_count int unsigned NOT NULL DEFAULT 0,
  outline longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY page_language_hash (page_id, language_code, body_hash),
  KEY course (course_id)
) ENGINE=InnoDB {$charset}",
			'iarf_lms_page_translations' => "CREATE TABLE IF NOT EXISTS `{$translations}` (
  page_id bigint unsigned NOT NULL,
  course_id bigint unsigned NOT NULL,
  language_code varchar(35) NOT NULL,
  title text NOT NULL,
  body longtext NOT NULL,
  body_hash char(64) NOT NULL,
  word_count int unsigned NOT NULL DEFAULT 0,
  outline longtext NOT NULL,
  source_body_hash char(64) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'draft',
  updated_by bigint unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (page_id, language_code),
  KEY course_language (course_id, language_code)
) ENGINE=InnoDB {$charset}",
			'iarf_lms_sections'      => "CREATE TABLE IF NOT EXISTS `{$sections}` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  course_id bigint unsigned NOT NULL,
  title text NOT NULL,
  description text NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY course (course_id)
) ENGINE=InnoDB {$charset}",
			'iarf_lms_unit_settings' => "CREATE TABLE IF NOT EXISTS `{$settings}` (
  syllabus_id bigint unsigned NOT NULL,
  course_id bigint unsigned NOT NULL,
  section_id bigint unsigned DEFAULT NULL,
  no_meeting tinyint(1) NOT NULL DEFAULT 0,
  available_at datetime DEFAULT NULL,
  PRIMARY KEY  (syllabus_id),
  KEY course_section (course_id, section_id)
) ENGINE=InnoDB {$charset}",
			'iarf_lms_section_translations' => "CREATE TABLE IF NOT EXISTS `{$headings}` (
  section_id bigint unsigned NOT NULL,
  language_code varchar(35) NOT NULL,
  title text NOT NULL,
  description text NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'draft',
  updated_by bigint unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (section_id, language_code)
) ENGINE=InnoDB {$charset}",
		);
	}

	/**
	 * Strictly read-only audit.
	 *
	 * @return array
	 */
	public function audit() {
		global $wpdb;
		$report = array(
			'schema_version'      => IARF_LMS_Course_Structure_Schema::VERSION,
			'version_option'      => get_option( IARF_LMS_Course_Structure_Schema::VERSION_OPTION, null ),
			'tables'              => array(),
			'would_create'        => array(),
			'tables_ready'        => false,
			'translations_ready'  => false,
			'sections_ready'      => false,
			'progression'         => array(),
			'would_alter'         => array(),
			'progression_ready'   => false,
			'detached_texts'      => array(),
			'orphaned_settings'   => array(),
			'empty_sections'      => array(),
			'blockers'            => array(),
			'verified'            => false,
		);
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $wpdb->prefix ) ) {
			$report['blockers'][] = 'Invalid LMS table prefix';
			return $report;
		}
		foreach ( array( 'iarf_lms_courses', 'iarf_lms_syllabus' ) as $suffix ) {
			$table            = $wpdb->prefix . $suffix;
			$wpdb->last_error = '';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table || self::db_failed() ) {
				$report['blockers'][] = 'Missing LMS base table ' . $table;
			}
		}
		$ready = true;
		foreach ( self::COLUMNS as $suffix => $columns ) {
			$info                       = $this->audit_table( $wpdb->prefix . $suffix, $columns, self::KEYS[ $suffix ] );
			$report['tables'][ $suffix ] = $info;
			if ( ! $info['present'] ) {
				$report['would_create'][] = $wpdb->prefix . $suffix;
				$ready                    = false;
				continue;
			}
			foreach ( $info['problems'] as $problem ) $report['blockers'][] = $problem;
			$ready = $ready && ! $info['problems'];
		}
		$report['tables_ready'] = $ready && ! $report['blockers'];
		$report['translations_ready'] = IARF_LMS_Course_Structure_Schema::translations_ready();
		$report['sections_ready']     = IARF_LMS_Course_Structure_Schema::sections_ready();
		foreach ( $this->progression_columns() as $key => list( $suffix, $column, $type, $nullity, $default ) ) {
			$info = $this->audit_progression_column( $wpdb->prefix . $suffix, $column, $type, $nullity, $default );
			$report['progression'][ $key ] = $info;
			foreach ( $info['problems'] as $problem ) $report['blockers'][] = $problem;
			if ( $info['table_present'] && ! $info['present'] ) {
				$report['would_alter'][] = $wpdb->prefix . $suffix . '.' . $column;
			}
		}
		$report['progression_ready'] = ! $report['progression']['available_at']['problems']
			&& ! $report['progression']['units_open']['problems']
			&& $report['progression']['available_at']['ready']
			&& $report['progression']['units_open']['ready'];
		$report['tables_ready'] = $report['tables_ready'] && ! $report['blockers'];
		if ( null !== $report['version_option'] && ! in_array( (int) $report['version_option'], array( 1, 2, 3, 4 ), true ) ) {
			$report['blockers'][] = 'Unsupported course-structure schema version option';
		}
		if ( $report['tables_ready'] ) {
			$pages            = $wpdb->prefix . 'iarf_lms_pages';
			$syllabus         = $wpdb->prefix . 'iarf_lms_syllabus';
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffixes.
			$detached = $wpdb->get_results( "SELECT p.id, p.course_id, p.syllabus_id, p.title FROM `{$pages}` p LEFT JOIN `{$syllabus}` s ON s.id = p.syllabus_id AND s.course_id = p.course_id AND s.parent_id = 0 WHERE s.id IS NULL ORDER BY p.course_id, p.id", ARRAY_A );
			if ( self::db_failed() || ! is_array( $detached ) ) {
				$report['blockers'][] = 'Could not list detached texts';
			} else {
				$report['detached_texts'] = array_map(
					static function ( $row ) {
						return array(
							'id'          => (int) $row['id'],
							'course_id'   => (int) $row['course_id'],
							'syllabus_id' => (int) $row['syllabus_id'],
							'title'       => (string) $row['title'],
						);
					},
					$detached
				);
			}
		}
		if ( $report['tables_ready'] && $report['sections_ready'] ) {
			$settings = $wpdb->prefix . 'iarf_lms_unit_settings';
			$sections = $wpdb->prefix . 'iarf_lms_sections';
			$syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffixes.
			$orphaned = $wpdb->get_results( "SELECT u.syllabus_id, u.course_id, u.section_id FROM `{$settings}` u LEFT JOIN `{$syllabus}` s ON s.id = u.syllabus_id AND s.course_id = u.course_id AND s.parent_id = 0 WHERE s.id IS NULL ORDER BY u.course_id, u.syllabus_id", ARRAY_A );
			if ( self::db_failed() || ! is_array( $orphaned ) ) {
				$report['blockers'][] = 'Could not list settings rows whose unit is gone';
			} else {
				$report['orphaned_settings'] = array_map(
					static function ( $row ) {
						return array(
							'syllabus_id' => (int) $row['syllabus_id'],
							'course_id'   => (int) $row['course_id'],
							'section_id'  => null === $row['section_id'] ? null : (int) $row['section_id'],
						);
					},
					$orphaned
				);
			}
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffixes.
			$empty = $wpdb->get_results( "SELECT c.id, c.course_id, c.title FROM `{$sections}` c LEFT JOIN `{$settings}` u ON u.course_id = c.course_id AND u.section_id = c.id WHERE u.syllabus_id IS NULL ORDER BY c.course_id, c.id", ARRAY_A );
			if ( self::db_failed() || ! is_array( $empty ) ) {
				$report['blockers'][] = 'Could not list sections with no units';
			} else {
				$report['empty_sections'] = array_map(
					static function ( $row ) {
						return array(
							'id'        => (int) $row['id'],
							'course_id' => (int) $row['course_id'],
							'title'     => (string) $row['title'],
						);
					},
					$empty
				);
			}
		}
		$report['verified'] = $report['tables_ready'] && $report['progression_ready'] && ! $report['blockers']
			&& IARF_LMS_Course_Structure_Schema::VERSION === (int) $report['version_option'];
		return $report;
	}

	/**
	 * The two version 4 progression columns: key => [suffix, column, type, nullity, default].
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:string,4:mixed}>
	 */
	private function progression_columns() {
		return array(
			'available_at' => array( 'iarf_lms_unit_settings', 'available_at', 'datetime', 'YES', null ),
			'units_open'   => array( 'iarf_lms_courses', 'units_open', 'varchar(16)', 'NO', 'all' ),
		);
	}

	/**
	 * Idempotent ALTERs for progression columns a present table still lacks.
	 *
	 * @param string $prefix Validated table prefix.
	 * @return array<string,string> progression key => statement.
	 */
	public function progression_alters( $prefix ) {
		$alters = array();
		foreach ( $this->progression_columns() as $key => list( $suffix, $column, $type, $nullity, $default ) ) {
			$table = $prefix . $suffix;
			if ( 'available_at' === $key ) {
				$alters[ $key ] = "ALTER TABLE `{$table}` ADD COLUMN `available_at` datetime DEFAULT NULL";
			} else {
				$alters[ $key ] = "ALTER TABLE `{$table}` ADD COLUMN `units_open` varchar(16) NOT NULL DEFAULT 'all'";
			}
		}
		return $alters;
	}

	/**
	 * One progression column: a missing column on a present table is reported
	 * for apply to alter, never a blocker; a wrong shape blocks.
	 *
	 * @param string $table   Table name.
	 * @param string $column  Column name.
	 * @param string $type    Expected normalised type.
	 * @param string $nullity Expected YES or NO.
	 * @param mixed  $default Expected default value.
	 * @return array{table:string,column:string,table_present:bool,present:bool,ready:bool,problems:string[]}
	 */
	private function audit_progression_column( $table, $column, $type, $nullity, $default ) {
		global $wpdb;
		$info             = array( 'table' => $table, 'column' => $column, 'table_present' => false, 'present' => false, 'ready' => false, 'problems' => array() );
		$wpdb->last_error = '';
		$exists           = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::db_failed() ) {
			$info['problems'][] = 'Unreadable table list for ' . $table;
			$info['table_present'] = true;
			return $info;
		}
		if ( $exists !== $table ) return $info;
		$info['table_present'] = true;

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
		$rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		if ( self::db_failed() || ! is_array( $rows ) ) {
			$info['problems'][] = 'Unreadable columns for ' . $table;
			return $info;
		}
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( (string) ( $row['Field'] ?? '' ) !== $column ) continue;
			$info['present'] = true;
			$actual_type     = self::normalise_type( (string) ( $row['Type'] ?? '' ) );
			$actual_nullity  = (string) ( $row['Null'] ?? '' );
			$actual_default  = array_key_exists( 'Default', $row ) ? $row['Default'] : null;
			if ( $type !== $actual_type || $nullity !== $actual_nullity ) {
				$info['problems'][] = $table . '.' . $column . ' is ' . $actual_type . ' (' . $actual_nullity . '), expected ' . $type . ( 'YES' === $nullity ? ' NULL' : ' NOT NULL' );
			} elseif ( $actual_default !== $default ) {
				$info['problems'][] = $table . '.' . $column . ' has an unexpected default, expected ' . var_export( $default, true );
			} else {
				$info['ready'] = true;
			}
			return $info;
		}
		return $info;
	}

	/**
	 * @param string $table   Table name.
	 * @param array  $columns Expected columns.
	 * @param array  $keys    Expected keys.
	 * @return array{table:string,present:bool,engine:string|null,problems:string[]}
	 */
	private function audit_table( $table, array $columns, array $keys ) {
		global $wpdb;
		$info             = array( 'table' => $table, 'present' => false, 'engine' => null, 'problems' => array() );
		$wpdb->last_error = '';
		$exists           = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::db_failed() ) {
			$info['problems'][] = 'Unreadable table list for ' . $table;
			$info['present']    = true;
			return $info;
		}
		if ( $exists !== $table ) return $info;
		$info['present'] = true;

		$wpdb->last_error = '';
		$status           = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
		$info['engine']   = is_array( $status ) && 1 === count( $status ) ? (string) ( $status[0]['Engine'] ?? '' ) : null;
		if ( self::db_failed() || 'innodb' !== strtolower( (string) $info['engine'] ) ) {
			$info['problems'][] = $table . ' is not InnoDB';
		}

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
		$rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		if ( self::db_failed() || ! is_array( $rows ) ) {
			$info['problems'][] = 'Unreadable columns for ' . $table;
		} else {
			$found = array();
			foreach ( $rows as $row ) {
				$row                            = (array) $row;
				$found[ (string) $row['Field'] ] = array( self::normalise_type( (string) ( $row['Type'] ?? '' ) ), (string) ( $row['Null'] ?? '' ) );
			}
			foreach ( $columns as $name => $type ) {
				list( $expected_type, $nullable ) = is_array( $type ) ? $type : array( $type, false );
				$expected_nullity = $nullable ? 'YES' : 'NO';
				if ( ! isset( $found[ $name ] ) ) {
					$info['problems'][] = $table . ' lacks column ' . $name;
				} elseif ( $expected_type !== $found[ $name ][0] || $expected_nullity !== $found[ $name ][1] ) {
					$info['problems'][] = $table . '.' . $name . ' is ' . $found[ $name ][0] . ' (' . $found[ $name ][1] . '), expected ' . $expected_type . ( $nullable ? ' NULL' : ' NOT NULL' );
				}
			}
		}

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
		$index = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		if ( self::db_failed() || ! is_array( $index ) ) {
			$info['problems'][] = 'Unreadable keys for ' . $table;
		} else {
			$found = array();
			foreach ( $index as $row ) {
				$row                                 = (array) $row;
				$name                                = (string) $row['Key_name'];
				$found[ $name ]['unique']            = '0' === (string) $row['Non_unique'];
				$found[ $name ]['columns'][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
			}
			foreach ( $keys as $name => list( $unique, $key_columns ) ) {
				$actual = $found[ $name ] ?? null;
				if ( null !== $actual ) ksort( $actual['columns'] );
				if ( null === $actual || $unique !== $actual['unique'] || array_values( $actual['columns'] ) !== $key_columns ) {
					$info['problems'][] = $table . ' lacks key ' . $name . ' (' . implode( ', ', $key_columns ) . ')';
				}
			}
		}
		return $info;
	}

	/**
	 * Whether the last $wpdb call reported an error (callers clear it first).
	 *
	 * @phpstan-impure Reads $wpdb state that every query changes.
	 *
	 * @return bool
	 */
	private static function db_failed() {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Drop integer display widths (MySQL 5.7 "bigint(20) unsigned" = 8.0 "bigint unsigned").
	 *
	 * @param string $type Column type.
	 * @return string
	 */
	public static function normalise_type( $type ) {
		return strtolower( trim( (string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/i', '$1', trim( $type ) ) ) );
	}

	/**
	 * @param string $sql Fixed DDL.
	 * @return mixed
	 */
	private function query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed DDL with a validated prefix.
		$result = $wpdb->query( $sql );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only plain text database diagnostic.
		if ( false === $result || self::db_failed() ) throw new RuntimeException( 'Course-structure database operation failed: ' . $wpdb->last_error );
		return $result;
	}

	/**
	 * @param array $report Audit report.
	 */
	private function print_report( $report ) {
		WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms course-structure', 'IARF_LMS_Course_Structure_Command' );
}
