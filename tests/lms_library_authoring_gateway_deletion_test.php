<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['opt'] = array();
function absint( $v ): int {
	return abs( (int) $v );
} function sanitize_key( $v ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $v ) );
} function get_current_user_id(): int {
	return 7;
} function get_option( string $k, $d = false ) {
	return $GLOBALS['opt'][ $k ] ?? $d;
}
final class IARF_LMS_DB_Installer {
	public static function db_version() {
		return '1.14.0'; }
}
final class IARF_LMS_Access_Policy {
	public static function course( $id ) {
		return 41 === (int) $id ? (object) array( 'id' => 41 ) : null; }
	public static function can_manage( $course, $user ) {
		return true; }
}
final class IARF_LMS_Localization_Service {
	public function assert_media_upload_context( $course, $type, $entity, $role, $language, $timeline, $revision ) {
		return compact( 'course', 'type', 'entity', 'role', 'language', 'timeline', 'revision' ); }
}
final class Deletion_Guard_DB {
	public string $prefix = 'wp_';
	public array $tables = array();
	public array $columns = array( 'id', 'course_id', 'syllabus_id', 'library_item_id', 'file_version_id', 'subtitle_version_id', 'document_options' );
	public array $sources = array();
	public array $revisions = array();
	public array $attachments = array();
	/**
	 * Synthetic attachment pages keyed by the bound SQL offset.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	public array $attachment_pages = array();
	/**
	 * Return full pages to exercise the finite pagination ceiling.
	 *
	 * @var bool
	 */
	public bool $full_option_pages = false;
	public array $reference_pins = array(
		'courses.library_item_id' => array(),
		'syllabus.library_item_id' => array(),
		'attachments.library_item_id' => array(),
		'syllabus.file_version_id' => array(),
		'syllabus.subtitle_version_id' => array(),
		'attachments.file_version_id' => array(),
	);
	public array $get_col_faults = array();
	public array $read_queries = array();
	public array $mutations = array();
	public string $last_error = '';
	public bool $error = false;
	public bool $errors_suppressed = false;
	public function suppress_errors( bool $suppress = true ): bool {
		$previous = $this->errors_suppressed;
		$this->errors_suppressed = $suppress;
		return $previous;
	}
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) {
			$a = $a[0];
		}
		foreach ( $a as $v ) {
			$q = preg_replace_callback( '/%[idsf]/', static function( $placeholder ) use ( $v ) {
				if ( '%i' === $placeholder[0] ) {
					return '`' . str_replace( '`', '``', (string) $v ) . '`';
				}
				if ( '%d' === $placeholder[0] ) {
					return (string) (int) $v;
				}
				if ( '%f' === $placeholder[0] ) {
					return sprintf( '%F', (float) $v );
				}
				return "'" . addslashes( (string) $v ) . "'";
			}, $q, 1 );
		} return $q;
	}
	public function get_var( $q ) {
		$this->read_queries[] = array( 'get_var', (string) $q );
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $q, $m ) ) {
			return ! empty( $this->tables[ $m[1] ] ) ? $m[1] : null;
		} return null;
	}
	public function get_results( $q, $output = ARRAY_A ) {
		unset( $output );
		$q = (string) $q;
		$this->read_queries[] = array( 'get_results', $q );
		$is_published_reference = str_contains( $q, 'iarf_lms_course_revisions' );
		$is_reference_select    = str_contains( $q, 'iarf_lms_media_sources WHERE' ) || $is_published_reference || ( str_contains( $q, 'iarf_lms_attachments' ) && str_contains( $q, 'document_options' ) && preg_match( '/^\s*SELECT\b/i', $q ) );
		if ( $is_reference_select ) {
			deletion_guard_assert( 1 === preg_match( '/\bLOCK IN SHARE MODE\s*$/i', $q ), 'each live-reference SELECT must end in LOCK IN SHARE MODE' );
		}
		if ( $is_published_reference ) {
			deletion_guard_assert( 1 === preg_match( '/\bORDER\s+BY\s+`?id`?\s+ASC\s+LOCK IN SHARE MODE\s*$/i', $q ), 'published-revision reference SELECT must order by id ASC before its shared lock' );
		}
		if ( $this->error ) {
			$this->last_error = 'raw rows';
			return false;
		}
		if ( str_contains( $q, 'SHOW COLUMNS' ) ) {
			deletion_guard_assert( 'SHOW COLUMNS FROM `wp_iarf_lms_attachments`' === $q, 'metadata probe must use the exact identifier-bound attachments table' );
			$out = array();
			foreach ( $this->columns as $field ) {
				$out[] = array( 'Field' => $field );
			} return $out;
		}
		if ( str_contains( $q, 'iarf_lms_media_sources WHERE' ) ) {
			return $this->sources;
		}
		if ( str_contains( $q, 'document_options' ) ) {
			$valid_page_query = preg_match(
				"/^SELECT id,document_options FROM `wp_iarf_lms_attachments` WHERE document_options IS NOT NULL AND document_options <> '' ORDER BY id ASC LIMIT 500 OFFSET ([0-9]+) LOCK IN SHARE MODE$/D",
				$q,
				$matches
			);
			deletion_guard_assert( 1 === $valid_page_query, 'option-reference page must retain the exact bounded query and shared lock' );
			$offset = (int) $matches[1];
			if ( $this->full_option_pages ) {
				return array_fill(
					0,
					500,
					array(
						'id'               => 1,
						'document_options' => '[]',
					)
				);
			}
			if ( array_key_exists( $offset, $this->attachment_pages ) ) {
				return $this->attachment_pages[ $offset ];
			}
			return 0 === $offset ? $this->attachments : array();
		}
		if ( $is_published_reference ) {
			return $this->revisions;
		}
		$this->last_error = 'unexpected fake result query';
		return false;
	}
	/**
	 * Return captured option-reference metadata and page queries.
	 *
	 * @return array<int,array{0:string,1:string}> Captured option-reference reads.
	 */
	public function option_reference_queries(): array {
		$queries = array();
		foreach ( $this->read_queries as $entry ) {
			if ( 'get_results' === ( $entry[0] ?? '' ) && ( str_contains( $entry[1], 'SHOW COLUMNS' ) || str_contains( $entry[1], 'document_options' ) ) ) {
				$queries[] = $entry;
			}
		}
		return $queries;
	}
	public function get_col( $q ) {
		$q = (string) $q;
		$this->read_queries[] = array( 'get_col', $q );
		if ( ! preg_match( '/^\s*SELECT\s+DISTINCT\s+(.+?)\s+FROM\s+`?wp_iarf_lms_(courses|syllabus|attachments)`?/i', $q, $matches ) ) {
			$this->last_error = 'unexpected fake reference query';
			return false;
		}
		$column = trim( $matches[1], " `\t\n\r\0\x0B" );
		$dot = strrpos( $column, '.' );
		if ( false !== $dot ) {
			$column = substr( $column, $dot + 1 );
		}
		$key = $matches[2] . '.' . $column;
		if ( ! array_key_exists( $key, $this->reference_pins ) ) {
			$this->last_error = 'unexpected fake reference column';
			return false;
		}
		$ordered_lock_pattern = '/\bORDER\s+BY\s+`?' . preg_quote( $column, '/' ) . '`?\s+ASC\s+LOCK IN SHARE MODE\s*$/i';
		deletion_guard_assert( 1 === preg_match( $ordered_lock_pattern, $q ), 'each direct get_col SELECT must end ORDER BY its identifier ASC LOCK IN SHARE MODE' );
		if ( array_key_exists( $key, $this->get_col_faults ) ) {
			$fault = $this->get_col_faults[ $key ];
			unset( $this->get_col_faults[ $key ] );
			if ( ! empty( $fault['throw'] ) ) {
				throw new RuntimeException( 'forced get_col failure' );
			}
			if ( array_key_exists( 'last_error', $fault ) ) {
				$this->last_error = (string) $fault['last_error'];
			}
			return $fault['result'];
		}
		if ( ! preg_match( '/\bIN\s*\(([^)]*)\)/i', $q, $in_match ) ) {
			$this->last_error = 'missing requested identity list';
			return false;
		}
		$requested = array_map( 'intval', array_map( 'trim', explode( ',', $in_match[1] ) ) );
		$found = array();
		foreach ( $this->reference_pins[ $key ] as $id ) {
			if ( in_array( $id, $requested, true ) ) {
				$found[] = $id;
			}
		}
		return array_values( array_unique( $found, SORT_REGULAR ) );
	}
	public function insert( $table, $row ) {
		$this->mutations[] = array( 'insert', $table, $row );
		return 1;
	}
	public function update( $table, $data, $where ) {
		$this->mutations[] = array( 'update', $table, $data, $where );
		return 1;
	}
	public function delete( $table, $where ) {
		$this->mutations[] = array( 'delete', $table, $where );
		return 1;
	}
	public function query( $q ) {
		$this->mutations[] = array( 'query', $q );
		return 1;
	}
}
function deletion_guard_assert( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "LMS Library deletion guard test failed: {$message}\n" );
		exit( 1 ); } }
function reset_deletion_guard(): Deletion_Guard_DB {
	$GLOBALS['opt'] = array(
		'iarf_lms_db_version'                     => '1.14.0',
		'iarf_lms_localization_migration_pending' => '0',
		'iarf_lms_state_migration_pending'        => '0',
		'iarf_lms_learning_migration_pending'     => '0',
	);
	$db = new Deletion_Guard_DB();
	foreach ( array( 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_course_languages', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_revisions' ) as $t ) {
		$db->tables[ 'wp_' . $t ] = true;
	}
	$GLOBALS['wpdb'] = $db;
	( new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' ) )->setValue( null, null );
	return $db;
}
function deletion_guard_options( int $item, array $pins ): string {
	return (string) json_encode( array( array( 'library_item_id' => $item, 'version_ids' => $pins, 'preferred_languages' => array(), 'label' => '', 'suitability' => 'complete', 'scope_note' => '' ) ) );
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';

$finite_keys = array( 'decision', 'reason', 'library_version_ids', 'library_item_ids', 'working_media_source_ids', 'working_media_track_ids', 'published_revision_ids', 'published_course_ids', 'contract_version' );

$prepare_db = new Deletion_Guard_DB();
$prepare_sql = 'SELECT DISTINCT %i FROM %i WHERE %i IN (%d) AND label = %s';
$prepare_expected = "SELECT DISTINCT `library``_item_id` FROM `wp_iarf_lms_courses` WHERE `library_item_id` IN (200) AND label = 'sample'";
$prepare_variadic = $prepare_db->prepare( $prepare_sql, 'library`_item_id', 'wp_iarf_lms_courses', 'library_item_id', 200, 'sample' );
$prepare_array = $prepare_db->prepare( $prepare_sql, array( 'library`_item_id', 'wp_iarf_lms_courses', 'library_item_id', 200, 'sample' ) );
deletion_guard_assert( $prepare_expected === $prepare_variadic && $prepare_variadic === $prepare_array, 'fake prepare must escape %i and preserve typed %d/%s equivalence for variadic and single-array calls' );

function deletion_guard_reference_result( string $decision, string $reason, array $versions, array $items ): array {
	return array(
		'decision' => $decision,
		'reason' => $reason,
		'library_version_ids' => $versions,
		'library_item_ids' => $items,
		'working_media_source_ids' => array(),
		'working_media_track_ids' => array(),
		'published_revision_ids' => array(),
		'published_course_ids' => array(),
		'contract_version' => 1,
	);
}
function deletion_guard_read_key( string $query ): ?string {
	if ( ! preg_match( '/^\s*SELECT\s+DISTINCT\s+(.+?)\s+FROM\s+`?wp_iarf_lms_(courses|syllabus|attachments)`?/i', $query, $matches ) ) {
		return null;
	}
	$column = trim( $matches[1], " `\t\n\r\0\x0B" );
	$dot = strrpos( $column, '.' );
	if ( false !== $dot ) {
		$column = substr( $column, $dot + 1 );
	}
	return $matches[2] . '.' . $column;
}
function deletion_guard_col_reads( Deletion_Guard_DB $db ): array {
	return array_values( array_filter( $db->read_queries, static function( $entry ) {
		return 'get_col' === ( $entry[0] ?? '' );
	} ) );
}
// 1. Working translation version pin blocks deletion; attachment IDs never leak as track IDs.
$db = reset_deletion_guard();
$db->attachments = array(
	array( 'id' => 11, 'document_options' => deletion_guard_options( 200, array( 60 ) ) ),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 60 ) === $d['library_version_ids'], 'working translation version must block' );
deletion_guard_assert( array() === $d['working_media_track_ids'] && array() === $d['working_media_source_ids'], 'attachment row IDs must not masquerade as track/source IDs' );
deletion_guard_assert( array_keys( $d ) === $finite_keys, 'finite contract fields only' );
$expected_option_queries = array(
	array(
		'get_results',
		'SHOW COLUMNS FROM `wp_iarf_lms_attachments`',
	),
	array(
		'get_results',
		"SELECT id,document_options FROM `wp_iarf_lms_attachments` WHERE document_options IS NOT NULL AND document_options <> '' ORDER BY id ASC LIMIT 500 OFFSET 0 LOCK IN SHARE MODE",
	),
);
deletion_guard_assert( $expected_option_queries === $db->option_reference_queries(), 'option reference query must use the exact quoted table, page bound, offset and lock' );
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array( 200 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 200 ) === $d['library_item_ids'], 'working translation item must block' );
deletion_guard_assert( array() === $db->mutations, 'deletion inspection must not mutate sources' );

// Option reference pages bind their offset and continue only after a full page.
$db = reset_deletion_guard();

$db->attachment_pages = array(
	0   => array_fill(
		0,
		500,
		array(
			'id'               => 10,
			'document_options' => '[]',
		)
	),
	500 => array(
		array(
			'id'               => 510,
			'document_options' => deletion_guard_options( 200, array( 60 ) ),
		),
	),
);

$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 60 ) === $d['library_version_ids'], 'later option-reference page must contribute its matching Library version' );

$expected_option_queries = array(
	array(
		'get_results',
		'SHOW COLUMNS FROM `wp_iarf_lms_attachments`',
	),
	array(
		'get_results',
		"SELECT id,document_options FROM `wp_iarf_lms_attachments` WHERE document_options IS NOT NULL AND document_options <> '' ORDER BY id ASC LIMIT 500 OFFSET 0 LOCK IN SHARE MODE",
	),
	array(
		'get_results',
		"SELECT id,document_options FROM `wp_iarf_lms_attachments` WHERE document_options IS NOT NULL AND document_options <> '' ORDER BY id ASC LIMIT 500 OFFSET 500 LOCK IN SHARE MODE",
	),
);

deletion_guard_assert( $expected_option_queries === $db->option_reference_queries(), 'second option-reference page must bind the exact next offset' );

// A hundred full pages are the finite scan ceiling.
$db = reset_deletion_guard();

$db->full_option_pages = true;

$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'unavailable' === $d['decision'] && 'reference_lookup_failed' === $d['reason'], 'the hundred-page option-reference ceiling must fail closed' );

$option_queries = $db->option_reference_queries();
deletion_guard_assert( 101 === count( $option_queries ), 'the scan must issue one metadata query and exactly one hundred page queries' );
$actual_offsets = array();
foreach ( array_slice( $option_queries, 1 ) as $entry ) {
	deletion_guard_assert( 1 === preg_match( '/OFFSET ([0-9]+) LOCK IN SHARE MODE$/D', $entry[1], $matches ), 'every option-reference page must preserve the shared lock suffix' );
	$actual_offsets[] = (int) $matches[1];
}
deletion_guard_assert( range( 0, 49500, 500 ) === $actual_offsets, 'the scan must use the exact 500-row page offsets and stop at its ceiling' );

// 2. Released snapshot pins protect assets: current published and superseded releases.
$db = reset_deletion_guard();
$db->revisions = array(
	array( 'id' => 71, 'course_id' => 41, 'revision_state' => 'published', 'published_at' => '2026-09-10',
		'payload' => json_encode( array( 'attachments' => array( array( 'id' => 11, 'document_options' => deletion_guard_options( 201, array( 61 ) ) ) ) ) ) ),
	array( 'id' => 70, 'course_id' => 41, 'revision_state' => 'superseded', 'published_at' => '2026-09-01',
		'payload' => json_encode( array( 'attachments' => array( array( 'id' => 11, 'document_options' => deletion_guard_options( 202, array( 62 ) ) ) ) ) ) ),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 61 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 71 ) === $d['published_revision_ids'] && array( 61 ) === $d['library_version_ids'], 'published snapshot pin must block' );
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 62 ), array( 202 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 70 ) === $d['published_revision_ids'] && array( 202 ) === $d['library_item_ids'], 'superseded release pin must block' );
deletion_guard_assert( array() === $db->mutations, 'snapshot inspection must not mutate sources' );

// 3. Unrelated files stay allowed; bare version lists without item context are not guessed.
$db = reset_deletion_guard();
$db->attachments = array(
	array( 'id' => 11, 'document_options' => deletion_guard_options( 200, array( 60 ) ) ),
);
$db->revisions = array(
	array( 'id' => 71, 'course_id' => 41, 'revision_state' => 'published', 'published_at' => '2026-09-10',
		'payload' => json_encode( array( 'unrelated' => array( 'version_ids' => array( 999 ) ), 'file_version_id' => 50 ) ) ),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 999 ) );
deletion_guard_assert( 'allow' === $d['decision'], 'unrelated file must stay allowed; bare version lists are not guessed' );
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 50 ) );
deletion_guard_assert( 'blocked' === $d['decision'] && array( 50 ) === $d['library_version_ids'], 'singular snapshot IDs still guard' );

// 4. Old schema without the column stays safe: no working refs, snapshots still guard.
$db = reset_deletion_guard();
$db->columns = array( 'id', 'course_id', 'syllabus_id', 'library_item_id', 'file_version_id', 'subtitle_version_id' );
$db->attachments = array(
	array( 'id' => 11, 'document_options' => deletion_guard_options( 200, array( 60 ) ) ),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'allow' === $d['decision'], 'old schema must not invent working refs' );

// 5. Malformed snapshot options and DB errors fail closed.
$db = reset_deletion_guard();
$db->revisions = array(
	array( 'id' => 71, 'course_id' => 41, 'revision_state' => 'published', 'published_at' => '2026-09-10',
		'payload' => json_encode( array( 'attachments' => array( array( 'id' => 11, 'document_options' => '{bad' ) ) ) ) ),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'unavailable' === $d['decision'] && 'reference_lookup_failed' === $d['reason'], 'malformed snapshot options must fail closed' );
$db = reset_deletion_guard();
$db->attachments = array(
	array( 'id' => 11, 'document_options' => deletion_guard_options( 200, array( 60 ) ) ),
);
IARF_LMS_Library_Authoring_Gateway::readiness();
$db->error = true;
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 60 ) );
deletion_guard_assert( 'unavailable' === $d['decision'] && 'reference_lookup_failed' === $d['reason'], 'working lookup DB error must retain its downstream diagnostic and fail closed' );

// 6. Current item associations block only their matched item identities.
$direct_pin_cases = array(
	'courses.library_item_id' => array( 'item', 200 ),
	'syllabus.library_item_id' => array( 'item', 201 ),
	'attachments.library_item_id' => array( 'item', 202 ),
);
foreach ( $direct_pin_cases as $column_key => $case ) {
	$db = reset_deletion_guard();
	$db->reference_pins[ $column_key ] = array( $case[1] );
	$requested_versions = 'version' === $case[0] ? array( $case[1] ) : array();
	$requested_items = 'item' === $case[0] ? array( $case[1] ) : array();
	$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( $requested_versions, $requested_items );
	$expected = deletion_guard_reference_result(
		'blocked',
		'lms_reference_exists',
		'version' === $case[0] ? array( $case[1] ) : array(),
		'item' === $case[0] ? array( $case[1] ) : array()
	);
	deletion_guard_assert( $expected === $d, "{$column_key}: direct live asset pin must return the exact v1 blocked envelope without unrelated identities" );
	$column_reads = array_values( array_filter( deletion_guard_col_reads( $db ), static function( $entry ) use ( $column_key ) {
		return $column_key === deletion_guard_read_key( $entry[1] );
	} ) );
	deletion_guard_assert( 1 === count( $column_reads ) && false !== strpos( $column_reads[0][1], 'SELECT DISTINCT' ), "{$column_key}: direct pin must use one DISTINCT requested-ID read" );
	deletion_guard_assert( array() === $db->mutations && false === $db->errors_suppressed, "{$column_key}: direct pin inspection must remain read-only and restore suppression" );
}

// The three former current flat-version cases now identify canonical sources.
$canonical_cases = array(
	'syllabus.file_version_id'     => array( 300, 400, 500 ),
	'syllabus.subtitle_version_id' => array( 301, 401, 501 ),
	'attachments.file_version_id'  => array( 302, 402, 502 ),
);
foreach ( $canonical_cases as $column_key => $case ) {
	$db                                   = reset_deletion_guard();
	$db->reference_pins[ $column_key ]    = array( 999, 'malformed stale alias' );
	$db->sources                          = array(
		array(
			'id'                 => $case[1],
			'track_id'           => $case[2],
			'library_version_id' => $case[0],
		),
	);
	$preimage                             = $db->reference_pins;
	$d                                    = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( $case[0] ) );
	$expected                             = deletion_guard_reference_result( 'blocked', 'lms_reference_exists', array( $case[0] ), array() );
	$expected['working_media_source_ids'] = array( $case[1] );
	$expected['working_media_track_ids']  = array( $case[2] );
	deletion_guard_assert( $expected === $d, "{$column_key}: canonical source identities alone determine the exact current reference envelope" );
	deletion_guard_assert( array() === deletion_guard_col_reads( $db ), "{$column_key}: version-only requests issue no live item or flat-version column reads" );
	deletion_guard_assert( $preimage === $db->reference_pins && array() === $db->mutations && false === $db->errors_suppressed, "{$column_key}: stale disagreement preserves complete flat preimages and read-only state" );
}

// Positive and malformed current flat fields are inert without canonical refs.
foreach ( array_keys( $canonical_cases ) as $column_key ) {
	foreach ( array( array( 300 ), array( 'malformed', null, -1, array() ) ) as $flat_values ) {
		$db                                = reset_deletion_guard();
		$db->reference_pins[ $column_key ] = $flat_values;
		$preimage                          = $db->reference_pins;
		$d                                 = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 300 ), array( 200 ) );
		deletion_guard_assert( deletion_guard_reference_result( 'allow', 'no_references', array(), array() ) === $d, "{$column_key}: current flat-only state must stay inert" );
		$reads = deletion_guard_col_reads( $db );
		deletion_guard_assert( 3 === count( $reads ) && ! array_filter( $reads, static fn( $read ) => deletion_guard_read_key( $read[1] ) === $column_key ), "{$column_key}: mixed requests inspect only the three item associations" );
		deletion_guard_assert( $preimage === $db->reference_pins && array() === $db->mutations && false === $db->errors_suppressed, "{$column_key}: inert inspection preserves complete malformed or positive flat state" );
	}
}

// Exact historical flat-only file and subtitle pins still retain Library versions.
foreach ( array( 'file_version_id', 'subtitle_version_id' ) as $historical_field ) {
	$db                                 = reset_deletion_guard();
	$db->revisions                      = array(
		array(
			'id'             => 79,
			'course_id'      => 41,
			'revision_state' => 'superseded',
			'published_at'   => '2026-09-01',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone fixture has no WordPress JSON wrapper; preserve exact immutable payload bytes.
			'payload'        => json_encode( array( $historical_field => 300 ) ),
		),
	);
	$d                                  = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 300 ) );
	$expected                           = deletion_guard_reference_result( 'blocked', 'lms_reference_exists', array( 300 ), array() );
	$expected['published_revision_ids'] = array( 79 );
	$expected['published_course_ids']   = array( 41 );
	deletion_guard_assert( $expected === $d && array() === deletion_guard_col_reads( $db ) && array() === $db->mutations, "{$historical_field}: exact retained immutable flat-only pin must still block without current column reads" );
}

// Mixed duplicate inputs collect only the bounded matched set, sorted and unique.
$db = reset_deletion_guard();
$db->reference_pins['courses.library_item_id'] = array( 502, 999, 500 );
$db->reference_pins['syllabus.library_item_id'] = array( 501, 502 );
$db->reference_pins['attachments.library_item_id'] = array( 500, 501 );
$db->reference_pins['syllabus.file_version_id']     = array( 900, 'malformed' );
$db->reference_pins['syllabus.subtitle_version_id'] = array( 900 );
$db->reference_pins['attachments.file_version_id']  = array( 900 );
$db->sources                                        = array(
	array(
		'id'                 => 800,
		'track_id'           => 900,
		'library_version_id' => 700,
	),
	array(
		'id'                 => 801,
		'track_id'           => 901,
		'library_version_id' => 701,
	),
	array(
		'id'                 => 802,
		'track_id'           => 902,
		'library_version_id' => 702,
	),
);
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion(
	array( 702, 700, 701, 702, 900 ),
	array( 502, 500, 501, 502, 901 )
);
$expected = deletion_guard_reference_result( 'blocked', 'lms_reference_exists', array( 700, 701, 702 ), array( 500, 501, 502 ) );
$expected['working_media_source_ids'] = array( 800, 801, 802 );
$expected['working_media_track_ids']  = array( 900, 901, 902 );
deletion_guard_assert( $expected === $d && array_keys( $d ) === $finite_keys, 'mixed duplicate requests must return only exact sorted matched asset IDs in the finite v1 envelope' );
$mixed_reads = deletion_guard_col_reads( $db );
deletion_guard_assert( 3 === count( $mixed_reads ), 'nonempty item/version requests must inspect exactly the three fixed live-item columns' );
$expected_read_keys = array( 'courses.library_item_id', 'syllabus.library_item_id', 'attachments.library_item_id' );
$actual_read_keys = array();
foreach ( $mixed_reads as $entry ) {
	$key = deletion_guard_read_key( $entry[1] );
	$actual_read_keys[] = $key;
	deletion_guard_assert( null !== $key && false !== strpos( $entry[1], 'SELECT DISTINCT' ), 'direct pin reads must use the fixed DISTINCT query shape' );
	deletion_guard_assert( false !== strpos( $entry[1], 'wp_iarf_lms_' ), 'direct pin reads must use the existing Network table identifiers' );
	$expected_ids = array( 500, 501, 502, 901 );
	deletion_guard_assert( preg_match( '/\bIN\s*\(([^)]*)\)/i', $entry[1], $in_match ) && $expected_ids === array_map( 'intval', array_map( 'trim', explode( ',', $in_match[1] ) ) ), "{$key}: query must use the complete normalized requested IDs" );
}
sort( $expected_read_keys );
sort( $actual_read_keys );
deletion_guard_assert( $expected_read_keys === $actual_read_keys && array() === $db->mutations && false === $db->errors_suppressed, 'mixed live-pin inspection must read every fixed column once without writes and restore suppression' );

// No matching direct pin is an ordinary allow, and empty requests do no DB work.
$db = reset_deletion_guard();
$db->reference_pins['courses.library_item_id'] = array( 999 );
$db->reference_pins['syllabus.subtitle_version_id'] = array( 888 );
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 300 ), array( 200 ) );
deletion_guard_assert( 'allow' === $d['decision'] && array() === $d['library_version_ids'] && array() === $d['library_item_ids'] && array() === $d['working_media_source_ids'] && array() === $d['working_media_track_ids'] && array() === $d['published_revision_ids'] && array() === $d['published_course_ids'], 'unrelated direct live pins must not block requested assets' );
deletion_guard_assert( array() === $db->mutations, 'an unrelated direct-pin allow must not mutate persistent state' );
$db = reset_deletion_guard();
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array() );
deletion_guard_assert( 'allow' === $d['decision'] && array() === $db->read_queries && array() === $db->mutations, 'empty deletion requests must issue no database queries or mutations' );

// Direct columns remain authoritative when the optional legacy options column is absent.
$db = reset_deletion_guard();
$db->columns = array( 'id', 'course_id', 'syllabus_id', 'library_item_id', 'file_version_id', 'subtitle_version_id' );
$db->reference_pins['courses.library_item_id'] = array( 200 );
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array( 200 ) );
deletion_guard_assert( deletion_guard_reference_result( 'blocked', 'lms_reference_exists', array(), array( 200 ) ) === $d, 'direct current-schema pins remain guarded when document_options is absent' );
deletion_guard_assert(
	array( array( 'get_results', 'SHOW COLUMNS FROM `wp_iarf_lms_attachments`' ) ) === $db->option_reference_queries(),
	'missing document_options column must not issue a paged option-reference query'
);

// Each malformed or failed direct query fails closed with the finite lookup error.
$bad_get_col_results = array(
	'false' => array( 'result' => false ),
	'null' => array( 'result' => null ),
	'non-array' => array( 'result' => 'not-an-array' ),
	'non-list' => array( 'result' => array( 1 => 200 ) ),
	'leading-zero' => array( 'result' => array( '0200' ) ),
	'signed' => array( 'result' => array( '+200' ) ),
	'zero' => array( 'result' => array( 0 ) ),
	'negative' => array( 'result' => array( -1 ) ),
	'boolean' => array( 'result' => array( true ) ),
	'float' => array( 'result' => array( 200.0 ) ),
	'null-row' => array( 'result' => array( null ) ),
	'duplicate' => array( 'result' => array( 200, 200 ) ),
	'unrequested' => array( 'result' => array( 999 ) ),
	'last-error' => array( 'result' => array( 200 ), 'last_error' => 'forced get_col diagnostic' ),
	'throw' => array( 'throw' => true ),
);
foreach ( $bad_get_col_results as $fault_name => $fault ) {
	$db = reset_deletion_guard();
	$db->reference_pins['courses.library_item_id'] = array( 200 );
	$db->errors_suppressed = true;
	$db->get_col_faults['courses.library_item_id'] = $fault;
	$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array( 200 ) );
	deletion_guard_assert( 'unavailable' === $d['decision'] && 'reference_lookup_failed' === $d['reason'], "{$fault_name} get_col envelope must fail closed with the finite lookup error" );
	deletion_guard_assert( true === $db->errors_suppressed && array() === $db->mutations, "{$fault_name} get_col failure must restore suppression and remain read-only" );
}

// Stale diagnostics from an earlier caller must not reject clean direct results.
$db = reset_deletion_guard();
$db->reference_pins['courses.library_item_id'] = array( 200 );
$ready = IARF_LMS_Library_Authoring_Gateway::readiness();
deletion_guard_assert( true === $ready['ready'], 'gateway must be ready before testing stale last_error cleanup at the direct-read boundary' );
$db->last_error = 'stale caller diagnostic';
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array( 200 ) );
deletion_guard_assert( deletion_guard_reference_result( 'blocked', 'lms_reference_exists', array(), array( 200 ) ) === $d, 'stale last_error must be cleared per direct read so a clean new pin is still reported' );
deletion_guard_assert( array() === $db->mutations && false === $db->errors_suppressed, 'stale diagnostic cleanup must preserve read-only behavior and suppression state' );

echo "LMS Library deletion guard test passed.\n";
