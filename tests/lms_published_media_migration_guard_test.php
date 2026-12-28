<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function current_time( string $type = 'mysql', bool $gmt = false ): string {
	unset( $type, $gmt );
	return '2026-09-08 12:00:00';
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function wp_json_encode( $value, int $flags = 0 ): string {
	return (string) json_encode( $value, $flags );
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string {
		return $this->code; }
	public function get_error_message(): string {
		return $this->message; }
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }

$GLOBALS['published_media_guard_options'] = array( 'iarf_lms_localization_migration_pending' => '1' );
function get_option( string $name, $default = false ) {
	return $GLOBALS['published_media_guard_options'][ $name ] ?? $default;
}

final class WP_CLI {
	public static function add_command(): void {}
	public static function error( string $message ): void {
		throw new RuntimeException( $message ); }
}

final class IARF_LMS_Library_Authoring_Gateway {
	public static function inspect_library_reference_deletion( array $version_ids, array $item_ids ): array {
		unset( $version_ids, $item_ids );
		return array(
			'decision' => 'unavailable',
			'reason'   => 'migration_pending',
		);
	}
}

final class IARF_Published_Media_Guard_DB {
	public string $prefix                  = 'wp_';
	public string $last_error              = '';
	public array $published_rows           = array();
	public array $version_rows             = array();
	public array $retained_rows            = array();
	public array $orphan_versions          = array();
	public array $orphan_lineage           = array();
	public array $orphan_items             = array();
	public array $queries                  = array();
	public array $updates                  = array();
	public array $drive_ids                = array();
	public bool $retained_lookup_failure   = false;
	public bool $errors_suppressed         = false;
	public bool $initial_suppression_state = false;
	public string $retained_table_mode     = 'present';
	public string $retained_result_mode    = 'rows';
	public array $prepared_calls           = array();
	public array $result_calls             = array();
	public array $suppression_calls        = array();

	public function suppress_errors( bool $suppress = true ): bool {
		$previous                  = $this->errors_suppressed;
		$this->suppression_calls[] = $suppress;
		$this->errors_suppressed   = $suppress;
		return $previous;
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$this->prepared_calls[] = array(
			'query' => $query,
			'args'  => $args,
		);
		foreach ( $args as $arg ) {
			$query = (string) preg_replace_callback(
				'/%[ids]/',
				static function ( array $match ) use ( $arg ): string {
					if ( '%i' === $match[0] ) {
						return '`' . str_replace( '`', '``', (string) $arg ) . '`';
					}
					return '%d' === $match[0] ? (string) (int) $arg : "'" . str_replace( "'", "''", (string) $arg ) . "'";
				},
				$query,
				1
			);
		}
		return $query;
	}

	public function get_var( string $query ) {
		$this->queries[]  = $query;
		$this->last_error = '';
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $match ) ) {
			$revisions_table = $this->prefix . 'iarf_lms_course_revisions';
			if ( $revisions_table === $match[1] ) {
				if ( 'throw' === $this->retained_table_mode ) {
					throw new RuntimeException( 'fake retained table lookup details' );
				}
				if ( 'error' === $this->retained_table_mode ) {
					$this->last_error = 'fake retained table diagnostic';
					return false;
				}
				if ( 'diagnostic' === $this->retained_table_mode ) {
					$this->last_error = 'fresh retained table diagnostic';
					return $match[1];
				}
				if ( 'missing' === $this->retained_table_mode ) {
					return null;
				}
				if ( 'wrong' === $this->retained_table_mode ) {
					return 'wp_unexpected_table';
				}
			}
			return $match[1];
		}
		return 0;
	}

	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( false !== strpos( $query, "readiness_status='ready'" ) && false !== strpos( $query, "source_type='google_drive'" ) ) {
			return $this->drive_ids;
		}
		return array();
	}

	public function get_results( string $query, $output = null ) {
		$this->queries[]      = $query;
		$this->result_calls[] = array(
			'query'  => $query,
			'output' => $output,
		);
		$this->last_error     = '';
		if ( false !== strpos( $query, 'SELECT c.id AS course_id' ) ) {
			return $this->published_rows;
		}
		if ( false !== strpos( $query, 'SELECT c.published_revision_id AS revision_id' ) ) {
			return $this->published_rows;
		}
		if ( false !== strpos( $query, 'SELECT v.id,v.item_id,v.readiness_status' ) ) {
			return $this->version_rows;
		}
		if ( false !== strpos( $query, "revision_state='published' OR published_at IS NOT NULL" ) ) {
			if ( $this->retained_lookup_failure ) {
				$this->last_error = 'retained lookup failed';
				return false;
			}
			if ( 'throw' === $this->retained_result_mode ) {
				throw new RuntimeException( 'fake retained row lookup details' );
			}
			if ( 'false' === $this->retained_result_mode ) {
				return false;
			}
			if ( 'null' === $this->retained_result_mode ) {
				return null;
			}
			if ( 'nonarray' === $this->retained_result_mode ) {
				return 'not-a-row-set';
			}
			if ( 'diagnostic' === $this->retained_result_mode ) {
				$this->last_error = 'fresh retained row diagnostic';
				return $this->retained_rows;
			}
			return $this->retained_rows;
		}
		if ( false !== strpos( $query, 'v.item_id<=0' ) ) {
			return $this->orphan_versions;
		}
		if ( false !== strpos( $query, 'v.source_version_id>0' ) ) {
			return $this->orphan_lineage;
		}
		if ( false !== strpos( $query, 'child.parent_id>0' ) ) {
			return $this->orphan_items;
		}
		return array();
	}

	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = compact( 'table', 'data', 'where' );
		return 1;
	}
}

function published_media_guard_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS published media migration guard test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-migration-command.php';

$command      = new IARF_LMS_Migration_Command();
$audit_method = new ReflectionMethod( IARF_LMS_Migration_Command::class, 'audit_published_media_references' );
$audit_method->setAccessible( true );
$blocking_method = new ReflectionMethod( IARF_LMS_Migration_Command::class, 'blocking_issues' );
$blocking_method->setAccessible( true );
$collect_drive_method = new ReflectionMethod( IARF_LMS_Migration_Command::class, 'collect_drive_ids' );
$collect_drive_method->setAccessible( true );
$repair_method = new ReflectionMethod( IARF_LMS_Migration_Command::class, 'repair_orphan_library_records' );
$repair_method->setAccessible( true );

$snapshot = static function ( array $sources, string $track_status = 'ready' ): string {
	return wp_json_encode(
		array(
			'course'       => array( 'id' => 7 ),
			'media_tracks' => array(
				array(
					'entity_type'      => 'syllabus',
					'entity_id'        => 31,
					'role'             => 'main',
					'language_code'    => 'en',
					'readiness_status' => $track_status,
					'sources'          => $sources,
				),
			),
		)
	);
};

$db                                 = new IARF_Published_Media_Guard_DB();
$db->published_rows                 = array(
	array(
		'course_id'   => 7,
		'revision_id' => 17,
		'payload'     => $snapshot(
			array(
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 886,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-quarantined',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 887,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-orphan-owner',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 888,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-missing',
				),
				array(
					'readiness_status'   => 'processing',
					'library_version_id' => 889,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-processing',
				),
			)
		) . ' ',
	),
);
$decoded_snapshot                   = json_decode( $db->published_rows[0]['payload'], true );
$decoded_snapshot['media_tracks'][] = array(
	'readiness_status' => 'processing',
	'sources'          => array(
		array(
			'readiness_status'   => 'ready',
			'library_version_id' => 893,
			'provider'           => 'google_drive',
			'provider_ref'       => 'drive-processing-track',
		),
	),
);
$db->published_rows[0]['payload']   = json_encode( $decoded_snapshot );
$db->version_rows                   = array(
	array(
		'id'               => 886,
		'item_id'          => 42,
		'readiness_status' => 'quarantined',
		'source_type'      => 'google_drive',
		'source_value'     => 'drive-quarantined',
		'owner_id'         => 42,
	),
	array(
		'id'               => 887,
		'item_id'          => 43,
		'readiness_status' => 'ready',
		'source_type'      => 'google_drive',
		'source_value'     => 'drive-orphan-owner',
		'owner_id'         => 0,
	),
);
$GLOBALS['wpdb']                    = $db;
$errors                             = array();
$issues                             = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( count( $issues ) === 3, 'ready missing/quarantined/orphan references were not all detected' );
published_media_guard_assert( array_keys( $issues[0] ) === array( 'course_id', 'revision_id', 'version_id', 'reason' ), 'published media issue leaked extra fields' );
published_media_guard_assert( ! in_array( 889, array_column( $issues, 'version_id' ), true ), 'processing source was incorrectly audited' );
published_media_guard_assert( ! $errors, 'valid JSON snapshot unexpectedly produced audit errors' );
$blocking_report = array(
	'schema'                             => array( 'ready' => true ),
	'library'                            => array(
		'schema_ready'      => true,
		'migration_pending' => false,
		'counts'            => array(),
	),
	'pending'                            => false,
	'orphans'                            => array(),
	'stale_library_item_links'           => array(),
	'phantom_media_values'               => 0,
	'legacy_language_values'             => 0,
	'unknown_subtitle_languages'         => array( 'count' => 0 ),
	'audit_errors'                       => array(),
	'published_courses_without_revision' => 0,
	'published_media_issues'             => $issues,
	'gdrive'                             => array(
		'required' => false,
		'checked'  => true,
		'errors'   => array(),
		'invalid'  => array(),
	),
);
$blocking        = $blocking_method->invoke( $command, $blocking_report, true, false );
published_media_guard_assert( count( $blocking ) === 1 && false !== strpos( $blocking[0], 'published_media_issues=3' ), 'published media issues did not block verification' );

$db->published_rows = array(
	array(
		'course_id'   => 7,
		'revision_id' => 18,
		'payload'     => '{malformed',
	),
);
$errors             = array();
$issues             = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( array() === $issues && count( $errors ) === 1, 'malformed snapshot did not fail closed as an audit error' );
$blocking_report['published_media_issues'] = array();
$blocking_report['audit_errors']           = $errors;
$blocking                                  = $blocking_method->invoke( $command, $blocking_report, false, false );
published_media_guard_assert( count( $blocking ) === 1 && false !== strpos( $blocking[0], 'audit_error[LMS published media audit]' ), 'malformed published snapshot audit error did not block verification' );

$db->published_rows = array(
	array(
		'course_id'   => 7,
		'revision_id' => 19,
		'payload'     => $snapshot(
			array(
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 890,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-valid',
				),
			)
		),
	),
);
$db->version_rows   = array(
	array(
		'id'               => 890,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'google_drive',
		'source_value'     => 'drive-valid',
		'owner_id'         => 42,
	),
);
$errors             = array();
$issues             = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( array() === $issues && array() === $errors, 'valid current published reference did not pass audit' );
$db->drive_ids = array( 'drive-valid' );
$drive_ids     = $collect_drive_method->invoke( $command );
published_media_guard_assert( in_array( 'drive-valid', $drive_ids, true ), 'current published ready Drive version was omitted from provider audit IDs' );

$db->published_rows = array(
	array(
		'course_id'   => 7,
		'revision_id' => 20,
		'payload'     => $snapshot(
			array(
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 901,
					'provider'           => 'youtube',
					'provider_ref'       => 'abcdefghijk',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 902,
					'provider'           => 'google_drive',
					'provider_ref'       => 'drive-canonical',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 903,
					'provider'           => 'url',
					'source_url'         => 'https://example.test/video.mp4',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 904,
					'provider'           => 'library',
					'provider_ref'       => 'ignored-local-metadata',
					'source_url'         => 'ignored-local-metadata',
				),
				array(
					'readiness_status'   => 'ready',
					'library_version_id' => 905,
					'provider'           => 'library',
				),
			)
		),
	),
);
$db->version_rows   = array(
	array(
		'id'               => 901,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'youtube',
		'source_value'     => 'abcdefghijk',
		'owner_id'         => 42,
	),
	array(
		'id'               => 902,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'google_drive',
		'source_value'     => 'drive-canonical',
		'owner_id'         => 42,
	),
	array(
		'id'               => 903,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'url',
		'source_value'     => 'https://example.test/video.mp4',
		'owner_id'         => 42,
	),
	array(
		'id'               => 904,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'local_file',
		'source_value'     => '/srv/media/course.mp4',
		'owner_id'         => 42,
	),
	array(
		'id'               => 905,
		'item_id'          => 42,
		'readiness_status' => 'ready',
		'source_type'      => 'media_library_id',
		'source_value'     => '12345',
		'owner_id'         => 42,
	),
);
$errors             = array();
$issues             = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( array() === $issues && array() === $errors, 'canonical YouTube/Drive/URL/local Library identities did not pass' );

$db->published_rows[0]['payload'] = $snapshot(
	array(
		array(
			'readiness_status'   => 'ready',
			'library_version_id' => 902,
			'provider'           => 'youtube',
			'provider_ref'       => 'wrong-ref',
		),
	)
);
$errors                           = array();
$issues                           = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( count( $issues ) === 1 && 'provider_source_mismatch' === $issues[0]['reason'], 'provider identity mismatch was not distinguished from a missing source' );

foreach ( array(
	array(
		'library_version_id' => 901,
		'provider'           => 'youtube',
		'provider_ref'       => 'lmnopqrstuv',
	),
	array(
		'library_version_id' => 902,
		'provider'           => 'google_drive',
		'provider_ref'       => 'deleted-drive-id',
	),
	array(
		'library_version_id' => 903,
		'provider'           => 'url',
		'source_url'         => 'https://example.test/old.mp4',
	),
) as $mismatched_source ) {
	$db->published_rows[0]['payload'] = $snapshot( array( array_merge( $mismatched_source, array( 'readiness_status' => 'ready' ) ) ) );
	$errors                           = array();
	$issues                           = $audit_method->invokeArgs( $command, array( &$errors ) );
	published_media_guard_assert( count( $issues ) === 1 && 'provider_source_mismatch' === $issues[0]['reason'], 'same-provider stale reference was accepted' );
}

$db->published_rows[0]['payload'] = $snapshot(
	array(
		array(
			'readiness_status'   => 'processing',
			'library_version_id' => 902,
			'provider'           => 'google_drive',
			'provider_ref'       => 'drive-canonical',
		),
		array(
			'readiness_status'   => 'failed',
			'library_version_id' => 903,
			'provider'           => 'url',
			'source_url'         => 'https://example.test/video.mp4',
		),
	)
);
$errors                           = array();
$issues                           = $audit_method->invokeArgs( $command, array( &$errors ) );
published_media_guard_assert( count( $issues ) === 1 && 0 === $issues[0]['version_id'] && 'ready_track_without_ready_source' === $issues[0]['reason'], 'ready track with only processing/failed sources did not block' );

$db->published_rows  = array();
$db->retained_rows   = array(
	array(
		'id'             => 201,
		'course_id'      => 7,
		'revision_state' => 'superseded',
		'published_at'   => '2026-08-01',
		'payload'        => json_encode( array( 'media_tracks' => array( array( 'sources' => array( array( 'library_version_id' => 886 ) ) ) ) ) ),
	),
);
$db->orphan_versions = array(
	array(
		'id'           => 886,
		'item_id'      => 0,
		'source_type'  => 'google_drive',
		'source_value' => 'drive-quarantined',
	),
);
$db->orphan_lineage  = array();
$db->orphan_items    = array();
$GLOBALS['wpdb']     = $db;
$thrown              = false;
try {
	$quarantine = array();
	$result     = array(
		'orphan_versions_quarantined' => 0,
		'orphan_lineage_quarantined'  => 0,
		'orphan_items_detached'       => 0,
	);
	$repair_method->invokeArgs( $command, array( &$quarantine, &$result ) );
} catch ( Throwable $error ) {
	$thrown = false !== strpos( $error->getMessage(), 'retained by a published LMS revision' );
}
published_media_guard_assert( $thrown, 'historical published reference did not protect orphan quarantine' );
published_media_guard_assert( array() === $db->updates, 'retained orphan was mutated before guard failure' );

$db->retained_rows   = array(
	array(
		'id'             => 202,
		'course_id'      => 7,
		'revision_state' => 'superseded',
		'published_at'   => '2026-08-02',
		'payload'        => json_encode( array( 'course' => array( 'library_item_id' => 42 ) ) ),
	),
);
$db->orphan_versions = array();
$db->orphan_items    = array(
	array(
		'id'        => 42,
		'parent_id' => 999,
	),
);
$db->updates         = array();
$thrown              = false;
try {
	$quarantine = array();
	$result     = array(
		'orphan_versions_quarantined' => 0,
		'orphan_lineage_quarantined'  => 0,
		'orphan_items_detached'       => 0,
	);
	$repair_method->invokeArgs( $command, array( &$quarantine, &$result ) );
} catch ( Throwable $error ) {
	$thrown = false !== strpos( $error->getMessage(), 'retained by a published LMS revision' );
}
published_media_guard_assert( $thrown, 'historical published item reference did not protect orphan detach' );
published_media_guard_assert( array() === $db->updates, 'retained orphan item was detached before guard failure' );

$db->retained_rows   = array();
$db->orphan_versions = array(
	array(
		'id'           => 891,
		'item_id'      => 0,
		'source_type'  => 'google_drive',
		'source_value' => 'drive-old',
	),
);
$db->orphan_items    = array();
$result              = array(
	'orphan_versions_quarantined' => 0,
	'orphan_lineage_quarantined'  => 0,
	'orphan_items_detached'       => 0,
);
$quarantine          = array();
$repair_method->invokeArgs( $command, array( &$quarantine, &$result ) );
published_media_guard_assert( count( $db->updates ) === 1 && 1 === $result['orphan_versions_quarantined'], 'unreferenced orphan did not preserve existing quarantine behavior' );

$db->updates                 = array();
$db->orphan_versions         = array(
	array(
		'id'           => 892,
		'item_id'      => 0,
		'source_type'  => 'google_drive',
		'source_value' => 'drive-error',
	),
);
$db->retained_lookup_failure = true;
$thrown                      = false;
try {
	$quarantine = array();
	$result     = array(
		'orphan_versions_quarantined' => 0,
		'orphan_lineage_quarantined'  => 0,
		'orphan_items_detached'       => 0,
	);
	$repair_method->invokeArgs( $command, array( &$quarantine, &$result ) );
} catch ( Throwable $error ) {
	$thrown = false !== strpos( $error->getMessage(), 'Could not verify retained LMS publication references' );
}
published_media_guard_assert( $thrown, 'retained-reference lookup failure did not fail closed' );
published_media_guard_assert( array() === $db->updates, 'lookup failure mutated an orphan before refusing cleanup' );

$expected_unverifiable   = 'Could not verify retained LMS publication references before orphan cleanup.';
$expected_retained       = 'Cannot quarantine or detach a Library record retained by a published LMS revision.';
$attempt_orphan_repair   = static function () use ( $repair_method, $command ): array {
	$quarantine = array();
	$result     = array(
		'orphan_versions_quarantined' => 0,
		'orphan_lineage_quarantined'  => 0,
		'orphan_items_detached'       => 0,
	);
	try {
		$repair_method->invokeArgs( $command, array( &$quarantine, &$result ) );
		return array( 'message' => null );
	} catch ( Throwable $error ) {
		return array( 'message' => $error->getMessage() );
	}
};
$configure_retained_case = static function (
	array $rows,
	int $version_id = 950,
	int $item_id = 0,
	string $table_mode = 'present',
	string $result_mode = 'rows',
	bool $initial_suppression = false
) use ( $db ): void {
	$db->published_rows            = array();
	$db->retained_rows             = $rows;
	$db->orphan_versions           = array(
		array(
			'id'           => $version_id,
			'item_id'      => $item_id,
			'source_type'  => 'google_drive',
			'source_value' => 'drive-candidate',
		),
	);
	$db->orphan_lineage            = array();
	$db->orphan_items              = array();
	$db->updates                   = array();
	$db->retained_lookup_failure   = false;
	$db->retained_table_mode       = $table_mode;
	$db->retained_result_mode      = $result_mode;
	$db->initial_suppression_state = $initial_suppression;
	$db->errors_suppressed         = $initial_suppression;
	$db->last_error                = 'stale diagnostic before retained lookup';
	$db->queries                   = array();
	$db->prepared_calls            = array();
	$db->result_calls              = array();
	$db->suppression_calls         = array();
	$GLOBALS['wpdb']               = $db;
};
$assert_unverifiable_without_write = static function ( string $case ) use ( $db, $attempt_orphan_repair, $expected_unverifiable ): void {
	$outcome = $attempt_orphan_repair();
	published_media_guard_assert( $expected_unverifiable === $outcome['message'], "{$case} did not fail with the finite retained-reference verification error" );
	published_media_guard_assert( array() === $db->updates, "{$case} updated an orphan before refusing cleanup" );
	published_media_guard_assert( $db->initial_suppression_state === $db->errors_suppressed, "{$case} did not restore the caller's database error-suppression state" );
	published_media_guard_assert( '' === $db->last_error, "{$case} left a stale database diagnostic behind" );
	published_media_guard_assert( array( true, $db->initial_suppression_state ) === $db->suppression_calls, "{$case} did not suppress and restore database diagnostics" );
};

// Historical option pins retain versions even when their owning item is not
// among the orphan IDs being considered.
$encoded_options = json_encode(
	array(
		array(
			'library_item_id' => 812,
			'version_ids'     => array( 950 ),
		),
	)
);
$configure_retained_case(
	array(
		array(
			'id'             => 301,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-03',
			'payload'        => json_encode( array( 'document_options' => $encoded_options ) ),
		),
	)
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( $expected_retained === $outcome['message'], 'encoded document_options version-only pin did not retain its referenced version' );
published_media_guard_assert( array() === $db->updates, 'encoded document_options pin allowed an orphan write' );

$decoded_options = array(
	array(
		'library_item_id' => 813,
		'version_ids'     => array( 950 ),
	),
);
$configure_retained_case(
	array(
		array(
			'id'             => 302,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-04',
			'payload'        => json_encode( array( 'document_options' => $decoded_options ) ),
		),
	)
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( $expected_retained === $outcome['message'], 'decoded document_options version-only pin did not retain its referenced version' );
published_media_guard_assert( array() === $db->updates, 'decoded document_options pin allowed an orphan write' );

// Typed vectors outside an encoded options field still need their own item.
$configure_retained_case(
	array(
		array(
			'id'      => 310,
			'payload' => json_encode(
				array(
					'nested' => array(
						'library_item_id' => '815',
						'version_ids'     => array( '950' ),
					),
				)
			),
		),
	)
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( $expected_retained === $outcome['message'] && array() === $db->updates, 'context-qualified version_ids did not retain its referenced version' );
published_media_guard_assert( array( true, false ) === $db->suppression_calls && false === $db->errors_suppressed && '' === $db->last_error, 'retained fallback did not restore suppression and clear diagnostics' );

// Null is the resolver's canonical empty value. Empty strings, JSON null, and
// empty decoded lists are equivalent empty option sets.
foreach ( array( '', 'null', null, array() ) as $empty_options ) {
	$configure_retained_case(
		array(
			array(
				'id'             => 303,
				'course_id'      => 7,
				'revision_state' => 'superseded',
				'published_at'   => '2026-08-05',
				'payload'        => json_encode( array( 'document_options' => $empty_options ) ),
			),
		)
	);
	$outcome = $attempt_orphan_repair();
	published_media_guard_assert( null === $outcome['message'], 'a legitimate empty document_options value failed closed' );
	published_media_guard_assert( 1 === count( $db->updates ), 'a legitimate empty document_options value did not preserve orphan quarantine' );
	published_media_guard_assert( '' === $db->last_error, 'successful empty-options lookup left a stale database diagnostic behind' );
}

// A positive item with an omitted vector is also a valid, empty option entry.
$configure_retained_case(
	array(
		array(
			'id'             => 304,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-06',
			'payload'        => json_encode( array( 'document_options' => array( array( 'library_item_id' => 814 ) ) ) ),
		),
	)
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( null === $outcome['message'] && 1 === count( $db->updates ), 'missing version_ids vector was not treated as an empty option pin list' );

// The fallback uses a checked table lookup and a prepared, ordered shared-lock
// scan. The %i binding must quote the exact table identifier.
$configure_retained_case(
	array(
		array(
			'id'             => 305,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-07',
			'payload'        => json_encode( array( 'document_options' => null ) ),
		),
	)
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( null === $outcome['message'], 'null document_options did not remain a valid empty option set' );
$expected_retained_query = "SELECT id,course_id,revision_state,published_at,payload FROM `wp_iarf_lms_course_revisions` WHERE revision_state='published' OR published_at IS NOT NULL ORDER BY id ASC LOCK IN SHARE MODE";
$expected_template       = "SELECT id,course_id,revision_state,published_at,payload FROM %i WHERE revision_state='published' OR published_at IS NOT NULL ORDER BY id ASC LOCK IN SHARE MODE";
$retained_prepare_calls  = array_values( array_filter( $db->prepared_calls, static fn ( array $call ): bool => false !== strpos( $call['query'], '%i' ) ) );
$retained_result_calls   = array_values( array_filter( $db->result_calls, static fn ( array $call ): bool => false !== strpos( $call['query'], 'iarf_lms_course_revisions' ) ) );
$table_lookup_queries    = array_values( array_filter( $db->queries, static fn ( string $query ): bool => 0 === strpos( $query, "SHOW TABLES LIKE 'wp_iarf_lms_course_revisions'" ) ) );
published_media_guard_assert( 1 === count( $retained_prepare_calls ) && $expected_template === $retained_prepare_calls[0]['query'] && array( 'wp_iarf_lms_course_revisions' ) === $retained_prepare_calls[0]['args'], 'retained revision lookup did not bind the exact table through %i' );
published_media_guard_assert( 1 === count( $retained_result_calls ) && $expected_retained_query === $retained_result_calls[0]['query'] && ARRAY_A === $retained_result_calls[0]['output'], 'retained revision lookup did not use the ordered shared-lock query with ARRAY_A rows' );
published_media_guard_assert( 1 === count( $table_lookup_queries ), 'retained revision table existence was not freshly checked' );
published_media_guard_assert( array( true, false ) === $db->suppression_calls && false === $db->errors_suppressed && '' === $db->last_error, 'successful fallback did not restore false error suppression and clear diagnostics' );

// Suppression restoration also preserves a caller that entered with errors
// already suppressed.
$configure_retained_case( array(), 951, 0, 'present', 'rows', true );
$outcome = $attempt_orphan_repair();
published_media_guard_assert( null === $outcome['message'] && array( true, true ) === $db->suppression_calls && true === $db->errors_suppressed && '' === $db->last_error, 'fallback failed to preserve initially enabled error suppression' );

foreach ( array( 'missing', 'error', 'diagnostic', 'wrong', 'throw' ) as $table_mode ) {
	$configure_retained_case( array(), 952, 0, $table_mode );
	$assert_unverifiable_without_write( "retained revision table {$table_mode} lookup" );
}

foreach ( array( 'false', 'null', 'nonarray', 'diagnostic', 'throw' ) as $result_mode ) {
	$configure_retained_case( array(), 953, 0, 'present', $result_mode );
	$assert_unverifiable_without_write( "retained revision row {$result_mode} result" );
}

// Every row and payload in this security-sensitive scan has a strict shape.
$malformed_row_sets = array(
	array( 'not-an-array-row' ),
	array(
		array(
			'id'      => 306,
			'payload' => array( 'library_version_id' => 950 ),
		),
	),
	array(
		array(
			'id'      => 306,
			'payload' => null,
		),
	),
	array(
		array(
			'id'      => 306,
			'payload' => '{malformed',
		),
	),
	array(
		array(
			'id'      => 306,
			'payload' => 'null',
		),
	),
	array( array( 'id' => 306 ) ),
);
foreach ( $malformed_row_sets as $index => $malformed_rows ) {
	$configure_retained_case( $malformed_rows, 954 );
	$assert_unverifiable_without_write( 'malformed retained row/payload shape ' . ( $index + 1 ) );
}

$malformed_option_values = array(
	'{malformed-json',
	'{"library_item_id":812,"version_ids":[950]}',
	json_encode( array( 'not-an-entry' ) ),
	json_encode( array( array( 'version_ids' => array( 950 ) ) ) ),
	json_encode(
		array(
			array(
				'library_item_id' => 0,
				'version_ids'     => array( 950 ),
			),
		)
	),
	json_encode(
		array(
			array(
				'library_item_id' => 812,
				'version_ids'     => null,
			),
		)
	),
	json_encode(
		array(
			array(
				'library_item_id' => 812,
				'version_ids'     => '950',
			),
		)
	),
	json_encode(
		array(
			array(
				'library_item_id' => 812,
				'version_ids'     => array( 'pin' => 950 ),
			),
		)
	),
	json_encode(
		array(
			array(
				'library_item_id' => array( 812 ),
				'version_ids'     => array( 950 ),
			),
		)
	),
	json_encode(
		array(
			array(
				'library_item_id' => 812,
				'version_ids'     => array( array( 'id' => 950 ) ),
			),
		)
	),
);
foreach ( $malformed_option_values as $index => $malformed_options ) {
	$configure_retained_case(
		array(
			array(
				'id'             => 307,
				'course_id'      => 7,
				'revision_state' => 'superseded',
				'published_at'   => '2026-08-08',
				'payload'        => json_encode( array( 'document_options' => $malformed_options ) ),
			),
		),
		950
	);
	$assert_unverifiable_without_write( 'malformed document_options shape ' . ( $index + 1 ) );
}

$configure_retained_case(
	array(
		array(
			'id'             => 308,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-09',
			'payload'        => json_encode(
				array(
					'document_options' => (object) array(
						'library_item_id' => 812,
						'version_ids'     => array( 950 ),
					),
				)
			),
		),
	),
	950
);
$assert_unverifiable_without_write( 'object-shaped decoded document_options' );

// Bare vectors do not identify a version unless they belong to a positive
// Library item in their own document-option context.
$configure_retained_case(
	array(
		array(
			'id'             => 309,
			'course_id'      => 7,
			'revision_state' => 'superseded',
			'published_at'   => '2026-08-10',
			'payload'        => json_encode(
				array(
					'version_ids' => array( 950 ),
					'nested'      => array( 'version_ids' => array( 950 ) ),
				)
			),
		),
	),
	950
);
$outcome = $attempt_orphan_repair();
published_media_guard_assert( null === $outcome['message'] && 1 === count( $db->updates ), 'bare version_ids outside an owned document-option context did not remain ignored' );

echo "LMS published media migration guard test passed.\n";
