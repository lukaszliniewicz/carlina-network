<?php
declare(strict_types=1);

// Reuse the inert resource-writer fixture and its WordPress/domain doubles.
require_once __DIR__ . '/lms_resource_draft_writer_test.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-resource-reading-start-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';

function get_option( $name, $default = false ) {
	return $GLOBALS['resource_start_options'][ $name ] ?? $default;
}
function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( ! array_key_exists( $name, $GLOBALS['resource_start_options'] ) ) $GLOBALS['resource_start_options'][ $name ] = $value;
	return true;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['resource_start_options'][ $name ] = $value;
	$GLOBALS['resource_start_events'][] = 'option:' . $name;
	return true;
}
function dbDelta( $query ) {
	$GLOBALS['resource_start_dbdelta'][] = $query;
	return array();
}

final class Resource_Reading_Start_Installer_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $reading_starts_type = 'longtext';
	public bool $pandrator_tables_present = true;
	public array $queries = array();
	public array $events = array();

	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function prepare( $query, ...$args ) {
		return preg_replace_callback( '/%([sdi])/', static function( $match ) use ( &$args ) {
			$value = array_shift( $args );
			if ( 'd' === $match[1] ) return (string) (int) $value;
			if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}
	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
			if ( false !== strpos( $query, 'wp_iarf_lms_courses' ) ) return 'wp_iarf_lms_courses';
			if ( false !== strpos( $query, 'wp_iarf_lms_subtitle_drafts' ) ) return 'wp_iarf_lms_subtitle_drafts';
			if ( false !== strpos( $query, 'wp_iarf_lms_course_preview_grants' ) ) return 'wp_iarf_lms_course_preview_grants';
			if ( false !== strpos( $query, 'wp_iarf_lms_pandrator_bindings' ) ) return $this->pandrator_tables_present ? 'wp_iarf_lms_pandrator_bindings' : null;
			if ( false !== strpos( $query, 'wp_iarf_lms_pandrator_binding_languages' ) ) return $this->pandrator_tables_present ? 'wp_iarf_lms_pandrator_binding_languages' : null;
			foreach ( array( 'iarf_lms_pandrator_items', 'iarf_lms_pandrator_passage_cache', 'iarf_lms_pandrator_versions', 'iarf_lms_pandrator_outbox', 'iarf_lms_pandrator_imports' ) as $suffix ) {
				if ( false !== strpos( $query, 'wp_' . $suffix ) ) return $this->pandrator_tables_present ? 'wp_' . $suffix : null;
			}
			// The core tables are in this database; only their columns differ from case to case.
			foreach ( IARF_LMS_DB_Installer::table_names() as $table ) {
				if ( str_contains( $query, $table ) ) return $table;
			}
			return null;
		}
		return null;
	}
	public function get_col( $query, $column = 0 ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM `wp_iarf_lms_courses`' ) ) {
			return array( 'image_position_x', 'image_position_y', 'catalogue_image_url', 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_position_x', 'catalogue_image_position_y' );
		}
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM `wp_iarf_lms_assessment_attempts`' ) ) {
				return array( 'id', 'learner_note' );
			}
			if ( false !== strpos( $query, 'SHOW COLUMNS FROM `wp_iarf_lms_course_preview_grants`' ) ) {
			return array( 'id', 'course_id', 'user_id', 'granted_by', 'created_at', 'expires_at', 'revoked_at' );
		}
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM `wp_iarf_lms_pandrator_bindings`' ) ) {
			return array( 'id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'source_track_id', 'source_hash', 'main_track_id', 'main_source_id', 'main_library_version_id', 'main_source_hash', 'pandrator_project_id', 'translation_project_id', 'translation_project_revision', 'source_content_hash', 'bound_by', 'created_at', 'updated_at' );
		}
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM `wp_iarf_lms_pandrator_binding_languages`' ) ) {
			return array( 'id', 'binding_id', 'language_code', 'pandrator_target_language', 'branch_id', 'branch_session_id', 'last_import_json', 'created_at', 'updated_at' );
		}
		$pandrator_columns = array(
			'wp_iarf_lms_pandrator_items' => array( 'id', 'binding_id', 'language_code', 'network_language', 'branch_id', 'source_track_id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'session_id', 'source_title', 'course_title', 'session_title', 'live_mode', 'live_version_id', 'live_artifact_id', 'live_revision_id', 'live_pandrator_revision', 'live_content_hash', 'withdrawn_artifact_id', 'branch_trashed', 'source_repinned', 'source_hash', 'source_changed_flag', 'working_json', 'revision', 'created_at', 'updated_at' ),
			'wp_iarf_lms_pandrator_passage_cache' => array( 'id', 'item_id', 'branch_id', 'head_artifact_id', 'head_revision_id', 'head_revision', 'head_content_hash', 'head_composition_hash', 'head_created_at', 'head_attribution_json', 'source_artifact_id', 'source_content_hash', 'passages_json', 'read_at', 'created_at', 'updated_at' ),
			'wp_iarf_lms_pandrator_versions' => array( 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'source_track_id', 'mode', 'written_by', 'accepted_by', 'accepted_at', 'accepted_via', 'published_by', 'worker', 'machine_check_json', 'source_hash', 'head_artifact_id', 'head_revision_id', 'pandrator_revision', 'passages_json', 'english_hashes_json', 'attribution_json', 'published_at', 'replaced_at', 'created_at', 'updated_at' ),
			'wp_iarf_lms_pandrator_outbox' => array( 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'item_ref', 'entry_kind', 'intent', 'idempotency_key', 'state', 'attempts', 'next_attempt_at', 'last_error_code', 'base_head_artifact_id', 'base_head_revision', 'body_json', 'meta_json', 'request_hash', 'actor_user_id', 'written_by', 'accepted_by', 'accepted_via', 'written_as', 'via', 'worker', 'note', 'source_hash', 'revision_before', 'mode', 'check_json', 'result_json', 'error_json', 'sent_at', 'finished_at', 'created_at', 'updated_at' ),
			'wp_iarf_lms_pandrator_imports' => array( 'id', 'binding_id', 'item_id', 'language_code', 'branch_id', 'translation_project_id', 'expected_head_artifact_id', 'expected_head_revision', 'origin', 'outbox_entry_id', 'actor_user_id', 'state', 'attempts', 'next_attempt_at', 'error_code', 'last_error_code', 'error_json', 'preview_key', 'execute_key', 'operation_id', 'preview_digest', 'artifact_id', 'artifact_sha256', 'source_translation_revision', 'library_version_id', 'library_hash', 'track_id', 'content_revision', 'result_json', 'imported_at', 'created_at', 'updated_at' ),
		);
		foreach ( $pandrator_columns as $table => $columns ) {
			if ( false !== strpos( $query, 'SHOW COLUMNS FROM `' . $table . '`' ) ) return $columns;
		}
		return array();
	}
	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM' ) ) {
			if ( false !== strpos( $query, 'wp_iarf_lms_translation_invites' ) ) {
				return array(
					array( 'Field' => 'recipient_user_id', 'Type' => 'bigint(20)', 'Null' => 'YES', 'Default' => null ),
					array( 'Field' => 'access_until', 'Type' => 'datetime', 'Null' => 'YES', 'Default' => null ),
				);
			}
			if ( false !== strpos( $query, 'wp_iarf_lms_localizations' ) ) {
				return array(
					array( 'Field' => 'reviewed_via', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ),
				);
			}
			$table = false !== strpos( $query, 'wp_iarf_lms_courses' ) ? 'courses'
				: ( false !== strpos( $query, 'wp_iarf_lms_syllabus' ) ? 'syllabus' : 'attachments' );
			if ( 'attachments' === $table ) {
				$this->events[] = 'physical_verify:reading_starts';
				$GLOBALS['resource_start_events'][] = 'physical_verify:reading_starts';
			}
			$rows = array(
				'courses' => array(
					array( 'Field' => 'recording_plan', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'unspecified' ),
					array( 'Field' => 'cover_mode', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'fixed' ),
					array( 'Field' => 'header_layout', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'immersive' ),
					array( 'Field' => 'header_image_fit', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'contain' ),
				),
				'syllabus' => array(
					array( 'Field' => 'recording_plan', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'inherit' ),
					array( 'Field' => 'image_attachment_id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => '0' ),
					array( 'Field' => 'image_position_x', 'Type' => 'decimal(5,2)', 'Null' => 'NO', 'Default' => '50.00' ),
					array( 'Field' => 'image_position_y', 'Type' => 'decimal(5,2)', 'Null' => 'NO', 'Default' => '50.00' ),
					array( 'Field' => 'image_fit', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ),
					array( 'Field' => 'header_layout', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null ),
				),
				'attachments' => array(
					array( 'Field' => 'reading_starts', 'Type' => $this->reading_starts_type, 'Null' => 'YES', 'Default' => null ),
				),
			);
			return $rows[ $table ];
		}
		if ( false !== strpos( $query, 'SHOW INDEX FROM `wp_iarf_lms_course_preview_grants`' ) ) return array( (object) array( 'Key_name' => 'course_user' ) );
		if ( false !== strpos( $query, 'SHOW INDEX FROM `wp_iarf_lms_pandrator_bindings`' ) ) return array( (object) array( 'Key_name' => 'binding_identity' ) );
		if ( false !== strpos( $query, 'SHOW INDEX FROM `wp_iarf_lms_pandrator_binding_languages`' ) ) return array( (object) array( 'Key_name' => 'binding_language' ), (object) array( 'Key_name' => 'branch' ) );
		$pandrator_indexes = array(
			'wp_iarf_lms_pandrator_items' => array( 'item_identity', 'branch' ),
			'wp_iarf_lms_pandrator_passage_cache' => array( 'item_cache' ),
			'wp_iarf_lms_pandrator_versions' => array( 'item_history' ),
			'wp_iarf_lms_pandrator_outbox' => array( 'idempotency_key', 'branch_order' ),
			'wp_iarf_lms_pandrator_imports' => array( 'binding_branch_head' ),
		);
		foreach ( $pandrator_indexes as $table => $keys ) {
			if ( false !== strpos( $query, 'SHOW INDEX FROM `' . $table . '`' ) ) return array_map( static fn( $key ) => (object) array( 'Key_name' => $key ), $keys );
		}
		if ( false !== strpos( $query, 'SHOW INDEX FROM wp_iarf_lms_enrollment' ) ) return array( (object) array( 'Key_name' => 'user_course', 'Non_unique' => 0 ) );
		return array();
	}
	public function query( $query ) { $this->queries[] = $query; return 0; }
}

function resource_start_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS resource reading-start storage test failed: {$message}\n" );
		exit( 1 );
	}
}

$upgrade_include = ABSPATH . 'wp-admin/includes/upgrade.php';
$upgrade_directory = dirname( $upgrade_include );
$created_upgrade_directory = ! is_dir( $upgrade_directory );
if ( $created_upgrade_directory && ! mkdir( $upgrade_directory, 0777, true ) && ! is_dir( $upgrade_directory ) ) {
	throw new RuntimeException( 'Could not prepare the inert dbDelta include.' );
}
$created_upgrade_include = ! file_exists( $upgrade_include );
if ( $created_upgrade_include && false === file_put_contents( $upgrade_include, "<?php\n" ) ) {
	throw new RuntimeException( 'Could not prepare the inert dbDelta include.' );
}
register_shutdown_function( static function() use ( $upgrade_include, $upgrade_directory, $created_upgrade_include, $created_upgrade_directory ) {
	if ( $created_upgrade_include && file_exists( $upgrade_include ) ) unlink( $upgrade_include );
	if ( $created_upgrade_directory && is_dir( $upgrade_directory ) ) {
		@rmdir( dirname( $upgrade_directory ) );
		@rmdir( $upgrade_directory );
	}
} );

// Existing web requests close the existing migration gate without reading schema or running DDL.
$GLOBALS['resource_start_options'] = array(
	'iarf_lms_db_version' => '1.14.0',
	'iarf_lms_localization_migration_pending' => '0',
	'iarf_lms_resource_reading_starts_schema_version' => '0.0.0',
);
$GLOBALS['resource_start_events'] = array();
$GLOBALS['resource_start_dbdelta'] = array();
$installer_db = new Resource_Reading_Start_Installer_DB();
$GLOBALS['wpdb'] = $installer_db;
IARF_LMS_DB_Installer::check_version();
resource_start_check( '1' === $GLOBALS['resource_start_options']['iarf_lms_localization_migration_pending'], 'missing reading-start marker did not close the existing migration gate' );
resource_start_check( array() === $GLOBALS['resource_start_dbdelta'], 'check_version performed DDL on an existing installation' );
resource_start_check( 1 === count( $installer_db->queries ) && false !== strpos( $installer_db->queries[0], 'SHOW TABLES LIKE' ), 'check_version unexpectedly inspected physical columns' );

// The controlled full migration sends the additive definition to dbDelta, verifies the physical shape, then records the marker.
$GLOBALS['resource_start_options'] = array(
	'iarf_lms_db_version' => '1.14.0',
	'iarf_lms_subtitle_drafts_schema_version' => '1.13.8',
	'iarf_lms_catalogue_image_schema_version' => '1.14.0',
	'iarf_lms_preview_access_schema_version' => '1.14.0',
	'iarf_lms_session_cover_schema_version' => '1.14.3',
	'iarf_lms_resource_reading_starts_schema_version' => '0.0.0',
	'iarf_lms_localization_migration_pending' => '1',
);
$GLOBALS['resource_start_events'] = array();
$GLOBALS['resource_start_dbdelta'] = array();
$installer_db->queries = array();
$installer_db->events = array();
$GLOBALS['wpdb'] = $installer_db;
$upgrade = IARF_LMS_DB_Installer::complete_controlled_upgrade();
resource_start_check( true === $upgrade, 'controlled full migration rejected the verified reading-start column' );
$attachment_ddl = array_values( array_filter( $GLOBALS['resource_start_dbdelta'], static function( $query ) { return false !== strpos( $query, 'CREATE TABLE wp_iarf_lms_attachments' ); } ) );
resource_start_check( 1 === count( $attachment_ddl ) && false !== strpos( $attachment_ddl[0], 'reading_starts longtext' ), 'attachment DDL omitted the nullable reading-start storage column' );
resource_start_check( '1.14.0' === IARF_LMS_DB_Installer::db_version(), 'installer DB version changed instead of using the additive scope marker' );
resource_start_check( '1.14.4' === $GLOBALS['resource_start_options']['iarf_lms_resource_reading_starts_schema_version'], 'controlled migration did not publish the exact resource reading-start marker' );
$verified_at = array_search( 'physical_verify:reading_starts', $GLOBALS['resource_start_events'], true );
$marked_at = array_search( 'option:iarf_lms_resource_reading_starts_schema_version', $GLOBALS['resource_start_events'], true );
resource_start_check( false !== $verified_at && false !== $marked_at && $verified_at < $marked_at, 'resource reading-start marker was written before physical verification' );

$GLOBALS['resource_start_options']['iarf_lms_resource_reading_starts_schema_version'] = '0.0.0';
$installer_db->reading_starts_type = 'varchar(191)';
$failed_upgrade = IARF_LMS_DB_Installer::complete_controlled_upgrade();
resource_start_check( is_wp_error( $failed_upgrade ) && 'resource_reading_starts_schema_incomplete' === $failed_upgrade->get_error_code(), 'unexpected physical shape passed controlled verification' );
resource_start_check( '0.0.0' === $GLOBALS['resource_start_options']['iarf_lms_resource_reading_starts_schema_version'], 'failed physical verification advanced the resource marker' );
$installer_db->reading_starts_type = 'longtext';

// A failed Pandrator binding table check returns its error without closing
// localisation: the tables are additive and the connection is off by
// default, so they must not set the migration-pending flag.
$GLOBALS['resource_start_options']['iarf_lms_localization_migration_pending'] = '0';
$GLOBALS['resource_start_options']['iarf_lms_pandrator_bindings_schema_version'] = '0.0.0';
$installer_db->pandrator_tables_present = false;
$failed_pandrator_upgrade = IARF_LMS_DB_Installer::complete_controlled_upgrade();
resource_start_check( is_wp_error( $failed_pandrator_upgrade ) && 'pandrator_bindings_schema_incomplete' === $failed_pandrator_upgrade->get_error_code(), 'missing Pandrator binding tables passed controlled verification' );
resource_start_check( '0' === $GLOBALS['resource_start_options']['iarf_lms_localization_migration_pending'], 'a failed Pandrator table check closed localisation' );
resource_start_check( '0.0.0' === $GLOBALS['resource_start_options']['iarf_lms_pandrator_bindings_schema_version'], 'failed Pandrator verification advanced its marker' );
$installer_db->pandrator_tables_present = true;

final class Resource_Reading_Start_DB_Proxy {
	private Resource_Draft_Memory_DB $database;
	private array $columns;
	public function __construct( Resource_Draft_Memory_DB $database, array $columns ) { $this->database = $database; $this->columns = $columns; }
	public function &__get( $name ) { return $this->database->{$name}; }
	public function __isset( $name ): bool { return isset( $this->database->{$name} ); }
	public function __set( $name, $value ): void { $this->database->{$name} = $value; }
	public function get_col( $query, $column = 0 ) {
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM' ) ) {
			$this->database->last_error = '';
			return $this->columns;
		}
		return $this->database->get_col( $query, $column );
	}
	public function __call( $name, $arguments ) {
		return $this->database->{$name}( ...$arguments );
	}
}

final class Free_Library_Version_Navigation_Service {
	public static array $resolve_calls = array();
	public function resolve_selection( $version_id, $toc_entry_id, $toc_revision, $source_fingerprint, $course_id ) {
		self::$resolve_calls[] = array( (int) $version_id, (int) $course_id );
		return array(
			'version_id' => (int) $version_id,
			'toc_entry_id' => $toc_entry_id,
			'toc_revision' => $toc_revision,
			'source_fingerprint' => $source_fingerprint,
			'label' => 'Authorized page ' . (int) $version_id,
			'target' => array( 'type' => 'pdf', 'page' => 7, 'page_label' => '7' ),
			'source_kind' => 'pdf_outline',
		);
	}
}

$input_start = array(
	'version_id' => 901,
	'toc_entry_id' => 'toc_' . str_repeat( '1', 24 ),
	'toc_revision' => str_repeat( 'a', 64 ),
	'source_fingerprint' => str_repeat( 'b', 64 ),
);
$canonical_target = array(
	'version_id' => 901,
	'toc_entry_id' => 'toc_' . str_repeat( '2', 24 ),
	'toc_revision' => str_repeat( 'c', 64 ),
	'source_fingerprint' => str_repeat( 'd', 64 ),
	'label' => 'Old assigned page',
	'target' => array( 'type' => 'pdf', 'page' => 2 ),
	'source_kind' => 'pdf_outline',
);
$canonical_neighbor = array(
	'version_id' => 902,
	'toc_entry_id' => 'toc_' . str_repeat( '3', 24 ),
	'toc_revision' => str_repeat( 'e', 64 ),
	'source_fingerprint' => str_repeat( 'f', 64 ),
	'label' => 'Neighbor assigned page',
	'target' => array( 'type' => 'pdf', 'page' => 4 ),
	'source_kind' => 'pdf_outline',
);

// A focused write resolves only the requested relationship and keeps unrelated stored values byte-for-byte.
$database = resource_writer_database();
$database->attachments[101]['library_item_id'] = 700;
$database->attachments[101]['library_sync_mode'] = 'linked';
$database->attachments[101]['reading_starts'] = wp_json_encode( array( $canonical_target ) );
$database->attachments[102]['library_item_id'] = 702;
$database->attachments[102]['library_sync_mode'] = 'linked';
$database->attachments[102]['reading_starts'] = wp_json_encode( array( $canonical_neighbor ) );
$target_options = $database->attachments[101]['document_options'];
$neighbor_json = $database->attachments[102]['reading_starts'];
$GLOBALS['wpdb'] = new Resource_Reading_Start_DB_Proxy( $database, array( 'document_options', 'reading_starts' ) );
$writer = new IARF_LMS_Course_Draft_Write_Service();
Free_Library_Document_Resource_Service::$describe_calls = array();
Free_Library_Version_Navigation_Service::$resolve_calls = array();
$updated = $writer->mutate_resource( 5, 'update', 101, 10, array( 'description' => 'Updated only this material', 'reading_starts' => array( $input_start ) ), 8 );
resource_start_check( is_array( $updated ) && 101 === $updated['resource_id'], 'valid reading-start update did not save the exact relationship: ' . ( is_wp_error( $updated ) ? $updated->get_error_code() . ' ' . wp_json_encode( $updated->get_error_data() ) : gettype( $updated ) ) );
resource_start_check( 0 === $database->scoped_read_count && 1 === $database->target_read_count && 1 === $database->readback_count
	&& array( array( 'update', 101 ) ) === array_map( static function( $write ) { return array_slice( $write, 0, 2 ); }, $database->attachment_writes ), 'reading-start mutation scanned or wrote relationships beyond its exact target' );
resource_start_check( array( 'description', 'reading_starts' ) === array_keys( $database->attachment_writes[0][2] ), 'reading-start edit rewrote omitted target metadata' );
$saved_starts = IARF_LMS_Resource_Reading_Start_Service::decode( $database->attachments[101]['reading_starts'] );
resource_start_check( is_array( $saved_starts ) && 'Authorized page 901' === $saved_starts[0]['label'] && array( 'type' => 'pdf', 'page' => 7, 'page_label' => '7' ) === $saved_starts[0]['target'], 'resolved target metadata was not stored canonically' );
resource_start_check( array( array( 901, 5 ) ) === Free_Library_Version_Navigation_Service::$resolve_calls && array( 701 ) === Free_Library_Document_Resource_Service::$describe_calls, 'supplied starts were resolved against a neighbor or another course' );
resource_start_check( $neighbor_json === $database->attachments[102]['reading_starts']
	&& $target_options === $database->attachments[101]['document_options'], 'focused update changed neighbor starts or document-options bytes' );

$resolved_json = $database->attachments[101]['reading_starts'];
$navigation_calls = count( Free_Library_Version_Navigation_Service::$resolve_calls );
$description_update = $writer->mutate_resource( 5, 'update', 101, 10, array( 'description' => 'Preserve the assigned target' ), 9 );
resource_start_check( is_array( $description_update ) && $resolved_json === $database->attachments[101]['reading_starts'], 'omitted reading_starts changed its canonical stored target' );
resource_start_check( $navigation_calls === count( Free_Library_Version_Navigation_Service::$resolve_calls ), 'omitted reading_starts triggered external re-resolution' );
resource_start_check( array( 'description' ) === array_keys( $database->attachment_writes[1][2] ), 'description-only edit touched omitted JSON metadata' );

$cleared = $writer->mutate_resource( 5, 'update', 101, 10, array( 'reading_starts' => array() ), 10 );
resource_start_check( is_array( $cleared ) && null === $database->attachments[101]['reading_starts'], 'an explicit empty list did not clear the nullable storage column' );
resource_start_check( 0 === $database->scoped_read_count && 3 === $database->target_read_count && 3 === $database->readback_count
	&& array( array( 'update', 101 ), array( 'update', 101 ), array( 'update', 101 ) ) === array_map( static function( $write ) { return array_slice( $write, 0, 2 ); }, $database->attachment_writes ), 'preserving or clearing reading starts rewrote a sibling relationship' );
resource_start_check( array( 'reading_starts' ) === array_keys( $database->attachment_writes[2][2] ), 'explicit clear changed fields outside reading_starts' );

// Legacy schemas remain usable for empty/omitted starts, while nonempty writes fail closed with the migration gate.
$legacy = resource_writer_database();
$legacy->attachments[101]['reading_starts'] = null;
$GLOBALS['wpdb'] = new Resource_Reading_Start_DB_Proxy( $legacy, array( 'document_options' ) );
$legacy_writer = new IARF_LMS_Course_Draft_Write_Service();
$legacy_update = $legacy_writer->mutate_resource( 5, 'update', 101, 10, array( 'description' => 'Legacy-compatible edit' ), 8 );
resource_start_check( is_array( $legacy_update ), 'omitted starts failed on a legacy schema without the column' );
$legacy_before = $legacy->attachments;
$legacy_start = $legacy_writer->mutate_resource( 5, 'update', 101, 10, array( 'reading_starts' => array( $input_start ) ), 9 );
resource_start_check( is_wp_error( $legacy_start ) && 'resource_reading_starts_schema_pending' === $legacy_start->get_error_code()
	&& 409 === ( $legacy_start->get_error_data()['status'] ?? null ), 'nonempty starts did not fail with the pending-schema conflict' );
resource_start_check( $legacy_before === $legacy->attachments && 9 === $legacy->content_revision, 'legacy-schema refusal left data or revision effects' );

// Editor snapshots expose only the four writable identifiers and reject corrupt canonical storage.
$snapshot_row = $database->attachments[101];
$snapshot_row['syllabus_id'] = 0;
$snapshot_row['reading_starts'] = $resolved_json;
$snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( array(), array( $snapshot_row ) );
resource_start_check( is_array( $snapshot ) && 1 === count( $snapshot['course_materials'][0]['reading_starts'] ), 'writable snapshot omitted valid reading starts' );
$snapshot_entry = $snapshot['course_materials'][0]['reading_starts'][0];
resource_start_check( array( 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint' ) === array_keys( $snapshot_entry ), 'writable snapshot exposed stored labels, targets, or source metadata' );
$corrupt_row = $snapshot_row;
$corrupt_row['reading_starts'] = '{broken';
$corrupt = IARF_LMS_Syllabus_Contract::writable_snapshot( array(), array( $corrupt_row ) );
resource_start_check( is_wp_error( $corrupt ) && 'invalid_reading_starts' === $corrupt->get_error_code(), 'corrupt stored starts did not fail closed in the editor snapshot' );
$unknown_start = $input_start + array( 'label' => 'forged', 'target' => array( 'type' => 'pdf', 'page' => 1 ) );
$unknown_error = IARF_LMS_Syllabus_Contract::validate_resource_attachment( array( 'reading_starts' => array( $unknown_start ) ) );
resource_start_check( is_wp_error( $unknown_error ) && 'invalid_reading_start' === $unknown_error->get_error_code(), 'submitted stored-only fields were silently dropped instead of rejected' );

echo "LMS resource reading-start storage test passed.\n";
