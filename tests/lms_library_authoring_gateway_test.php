<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['opt']            = array();
$GLOBALS['user']           = 7;
$GLOBALS['global_allowed'] = true;
$GLOBALS['preview_fault']  = '--preview-fault' === ( $argv[1] ?? '' ) ? (string) ( $argv[2] ?? '' ) : '';
/**
 * Exercise or supply one isolated contract-fixture operation.
 *
 * @return mixed
 * @throws RuntimeException When a synthetic contract fault is selected.
 */
function is_user_logged_in(): bool {
	return ! empty( $GLOBALS['preview_logged_in'] ); }
function absint( $v ): int {
	return abs( (int) $v );
} function sanitize_key( $v ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $v ) );
} function get_current_user_id(): int {
	return (int) $GLOBALS['user'];
} function get_option( string $k, $d = false ) {
	return $GLOBALS['opt'][ $k ] ?? $d;
} function iarf_user_can_manage_lms_courses( $u ): bool {
	$GLOBALS['global_calls'] = (int) ( $GLOBALS['global_calls'] ?? 0 ) + 1;
	if ( ! empty( $GLOBALS['global_throw'] ) ) {
		throw new RuntimeException( 'global raw failure' );
	} return ! empty( $GLOBALS['global_allowed'] ) && 7 === (int) $u; }
class WP_Error {
	public $code;
	public $data;
	public function __construct( $code = 'context_invalid', $data = array() ) {
		$this->code = $code;
		$this->data = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_data( $code = '' ) {
		return $this->data;
	}
} function is_wp_error( $v ): bool {
	return $v instanceof WP_Error; }
final class IARF_LMS_DB_Installer {
	public static function db_version() {
		return '1.13.5'; }
}
final class IARF_LMS_Access_Policy {
	public static bool $manage        = true;
	public static int $revision        = 9;
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var bool Synthetic Network membership.
	 */
	public static bool $member = true;
	/**
	 * Exercise or supply one isolated contract-fixture operation.
	 *
	 * @param mixed $user Synthetic fixture input.
	 * @return mixed
	 * @throws RuntimeException When a synthetic contract fault is selected.
	 */
	public static function is_network_member( $user ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The synthetic host signature deliberately accepts arguments whose values this fault double does not consume.
		return self::$member; }
	public static bool $throw         = false;
	public static bool $missing       = false;
	public static int $calls          = 0;
	public static array $manage_calls = array();
	public static function course( $id ) {
		++self::$calls;
		if ( self::$throw ) {
			throw new RuntimeException( 'course raw failure' );
		} return self::$missing || 41 !== (int) $id ? null : (object) array( 'id' => 41, 'content_revision' => self::$revision );
	} public static function can_manage( $course, $user ) {
		self::$manage_calls[] = array( (int) $course->id, (int) $user );
		return self::$manage && 7 === (int) $user; }
}
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- This standalone fixture supplies several cooperating host doubles in one isolated process.
/** Synthetic optional-host contract double for an isolated CLI fixture. */
final class IARF_LMS_Course_Preview_Grant_Repository {
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var mixed
	 */
	public static array $calls = array();
	/**
	 * Exercise or supply one isolated contract-fixture operation.
	 *
	 * @param mixed $course Synthetic fixture input.
	 * @param mixed $user Synthetic fixture input.
	 * @return mixed
	 * @throws RuntimeException When a synthetic contract fault is selected.
	 */
	public function has_active_grant( $course, $user ): bool {
		self::$calls[] = array( $course, $user );
		if ( ! empty( $GLOBALS['preview_grant_diagnostic'] ) ) {
			$GLOBALS['wpdb']->last_error = 'synthetic preview grant read failure';
		}
		$grant = $GLOBALS['preview_grant'] ?? array();
		return ( $grant['user_id'] ?? 0 ) === $user && empty( $grant['revoked'] ) && ( $grant['expires'] ?? 0 ) > time();
	}
}
if ( 'throw' === $GLOBALS['preview_fault'] || 'malformed' === $GLOBALS['preview_fault'] ) {
	// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- This standalone fixture supplies several cooperating host doubles in one isolated process.
	/** Synthetic optional-host contract double for an isolated CLI fixture. */
	final class IARF_LMS_Course_Preview_Service {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
		/**
		 * Exercise or supply one isolated contract-fixture operation.
		 *
		 * @param mixed $course Synthetic fixture input.
		 * @param mixed $user Synthetic fixture input.
		 * @param mixed $view Synthetic fixture input.
		 * @return mixed
		 * @throws RuntimeException When a synthetic contract fault is selected.
		 */
		public function resolve_for_read( $course, $user, $view ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The synthetic host signature deliberately accepts arguments whose values this fault double does not consume.
			if ( 'throw' === $GLOBALS['preview_fault'] ) {
				throw new RuntimeException( 'preview raw failure' );
			}
			return array(
				'is_preview' => true,
				'use_draft'  => 'true',
				'error'      => null,
			);
		}
	}
} elseif ( 'absent' !== $GLOBALS['preview_fault'] ) {
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-preview-service.php';
}
final class IARF_LMS_Localization_Service {
	public static string $mode = 'ok';
	public static array $error_data = array( 'content_revision' => 99, 'message' => 'do not leak' );
	public static array $calls = array();
	public function assert_media_upload_context( $course, $type, $entity, $role, $language, $timeline, $revision ) {
		self::$calls[] = func_get_args();
		if ( 'throw' === self::$mode ) {
			throw new RuntimeException( 'context raw failure' );
		} if ( 'error' === self::$mode ) {
			return new WP_Error( 'raw_context_failure', array( 'content_revision' => 99, 'message' => 'do not leak' ) );
		} if ( 'malformed' === self::$mode ) {
			return new WP_Error( array( 'raw' ), array( 'content_revision' => 99, 'message' => 'do not leak' ) );
		} if ( str_starts_with( self::$mode, 'error:' ) ) {
			return new WP_Error( substr( self::$mode, 6 ), self::$error_data );
		} if ( 'bad' === self::$mode ) {
			return new stdClass();
		} if ( (int) $revision !== IARF_LMS_Access_Policy::$revision ) {
			return new WP_Error( 'course_revision_conflict', array( 'content_revision' => IARF_LMS_Access_Policy::$revision ) );
		} return compact( 'course', 'type', 'entity', 'role', 'language', 'timeline', 'revision' ); }
}
final class Gateway_DB {
	public string $prefix     = 'wp_';
	public array $tables      = array();
	public array $queries     = array();
	public string $last_error = '';
	public bool $throw        = false;
	public bool $error        = false;
	public bool $errors_suppressed = false;
	public int $source        = 88;
	public int $count         = 1;
	public ?object $row       = null;
	public array $sources     = array();
	public array $revisions   = array();
	/**
	 * Synthetic state controlled by the CLI fixture.
	 *
	 * @var array<object> Synthetic duplicate working source rows.
	 */
	public array $working_rows = array();
	public function suppress_errors( bool $suppress = true ): bool {
		$previous              = $this->errors_suppressed;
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
	} public function get_var( $q ) {
		$this->queries[] = $q;
		if ( $this->throw ) {
			throw new RuntimeException( 'db raw failure' );
		} if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $q, $m ) ) {
			if ( $this->error ) {
				$this->last_error = 'raw show';
			} return ! empty( $this->tables[ $m[1] ] ) ? $m[1] : null;
		} if ( str_contains( $q, 'file_version_id FROM' ) ) {
			if ( $this->error ) {
				$this->last_error = 'raw source';
			} return $this->source;
		} if ( str_contains( $q, 'COUNT(*)' ) ) {
			$course_claim = preg_match( '/^SELECT COUNT\(\*\) FROM wp_iarf_lms_courses WHERE id = [1-9][0-9]*$/D', $q );
			$entity_claim = preg_match( '/^SELECT COUNT\(\*\) FROM `wp_iarf_lms_(syllabus|attachments)` WHERE id = [1-9][0-9]* AND course_id = [1-9][0-9]*$/D', $q );
			if ( ! $course_claim && ! $entity_claim ) {
				$this->last_error = 'unexpected claim query';
				return null;
			}
			if ( $this->error ) {
				$this->last_error = 'raw claim';
			} return $this->count;
		} return null;
	} public function get_row( $q ) {
		$this->queries[] = $q;
		if ( $this->throw ) {
			throw new RuntimeException( 'db raw failure' );
		} if ( $this->error ) {
			$this->last_error = 'raw row';
		}
		if ( $this->working_rows && str_contains( $q, 'AS translator_assigned' ) ) {
			a( str_contains( $q, "ORDER BY CASE WHEN t.readiness_status = 'ready' AND s.readiness_status = 'ready' THEN 0 ELSE 1 END ASC,t.id ASC,s.id ASC LIMIT 1" ), 'duplicate source SELECT orders ready pair first deterministically' );
			$rows = $this->working_rows;
			usort(
				$rows,
				static function ( $a, $b ) {
					$rank = static fn( $r ) => array( 'ready' === $r->track_status && 'ready' === $r->source_status ? 0 : 1, $r->track_id, $r->source_id );
					return $rank( $a ) <=> $rank( $b );
				}
			);
			return $rows[0];
		}
		return $this->row;
	} public function get_results( $q ) {
		$this->queries[] = $q;
		if ( $this->throw ) {
			throw new RuntimeException( 'db raw failure' );
		} if ( $this->error ) {
			$this->last_error = 'raw rows';
			return false;
		} return str_contains( $q, 'iarf_lms_media_sources WHERE' ) ? $this->sources : $this->revisions; }
	public function get_col( $q ) {
		$this->queries[] = $q;
		if ( $this->throw ) {
			throw new RuntimeException( 'db raw failure' );
		}
		if ( $this->error ) {
			$this->last_error = 'raw direct pin lookup';
			return false;
		}
		if ( ! preg_match( '/^\s*SELECT\s+DISTINCT\s+`([a-z_][a-z0-9_]*)`\s+FROM\s+`(wp_iarf_lms_(courses|syllabus|attachments))`\s+WHERE\s+`([a-z_][a-z0-9_]*)`\s+IN\s*\(\s*\d+(?:\s*,\s*\d+)*\s*\)\s+ORDER\s+BY\s+`([a-z_][a-z0-9_]*)`\s+ASC\s+LOCK\s+IN\s+SHARE\s+MODE\s*$/i', (string) $q, $matches ) ) {
			$this->last_error = 'unexpected direct pin query';
			return false;
		}
		$allowed_columns = array(
			'courses'     => array( 'library_item_id' ),
			'syllabus'    => array( 'library_item_id' ),
			'attachments' => array( 'library_item_id' ),
		);
		$column = strtolower( $matches[1] );
		if ( $column !== strtolower( $matches[4] ) || $column !== strtolower( $matches[5] ) || ! in_array( $column, $allowed_columns[ $matches[3] ], true ) ) {
			$this->last_error = 'unexpected direct pin column';
			return false;
		}
		return array();
	}
}
function a( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "LMS Library authoring gateway test failed: {$message}\n" );
		exit( 1 ); } }
/**
 * Build a finite upload result for a specific role.
 *
 * @param string $decision Authorization decision.
 * @param string $reason Finite decision reason.
 * @param string $role Media track role.
 * @return array<string, int|string> Failure result envelope.
 */
function media_failure( string $decision, string $reason, string $role = 'main' ): array {
	return array(
		'decision'          => $decision,
		'reason'            => $reason,
		'source_version_id' => 0,
		'current_revision'  => 0,
		'contract_version'  => 1,
		'course_id'         => 41,
		'entity_type'       => 'attachment',
		'entity_id'         => 31,
		'role'              => $role,
		'language_code'     => 'pl',
		'timeline_group'    => 'original',
		'expected_revision' => 9,
	); }
function working_failure( string $decision, string $reason ): array {
	return array(
		'decision'           => $decision,
		'reason'             => $reason,
		'course_id'          => 41,
		'library_version_id' => 88,
		'contract_version'   => 1,
	); }
function operation_failure( string $decision, string $reason, string $action = 'lms_item_create' ): array {
	return array(
		'decision'         => $decision,
		'reason'           => $reason,
		'action'           => $action,
		'contract_version' => 1,
	); }
function readiness_failure( string $status, string $reason, string $installed = '1.13.5', string $required = '1.13.5' ): array {
	return array(
		'ready'                => false,
		'status'               => $status,
		'reason'               => $reason,
		'installed_db_version' => $installed,
		'required_db_version'  => $required,
		'contract_version'     => 1,
	); }
function deletion_failure( string $reason ): array {
	return array(
		'decision'                 => 'unavailable',
		'reason'                   => $reason,
		'library_version_ids'      => array(),
		'library_item_ids'         => array(),
		'working_media_source_ids' => array(),
		'working_media_track_ids'  => array(),
		'published_revision_ids'   => array(),
		'published_course_ids'     => array(),
		'contract_version'         => 1,
	); }
function claim_failure( string $reason ): array {
	return array(
		'decision'         => 'unavailable',
		'reason'           => $reason,
		'contract_version' => 1,
		'course_id'        => 41,
		'entity_id'        => 31,
		'entity_type'      => 'attachment',
	); }
function reset_gateway(): void {
	$GLOBALS['opt'] = array(
		'iarf_lms_db_version'                     => '1.13.5',
		'iarf_lms_localization_migration_pending' => '0',
		'iarf_lms_state_migration_pending'        => '0',
		'iarf_lms_learning_migration_pending'     => '0',
	);
	$db             = new Gateway_DB();
	foreach ( array( 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_course_languages', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_revisions' ) as $t ) {
		$db->tables[ 'wp_' . $t ] = true;
	} $db->row                            = (object) array(
		'course_id'           => 41,
		'track_language'      => 'pl',
		'track_status'        => 'ready',
		'source_status'       => 'ready',
		'library_version_id'  => 88,
		'source_language'     => 'pl',
		'enabled_language'    => '',
		'translator_assigned' => 1,
	);
	$db->sources                          = array(
		array(
			'id'                 => 51,
			'track_id'           => 61,
			'library_version_id' => 88,
		),
	);
	$db->revisions                        = array(
		array(
			'id'             => 71,
			'course_id'      => 41,
			'revision_state' => 'published',
			'published_at'   => '2026-08-22',
			'payload'        => '{"library_version_id":88,"library_item_id":42}',
		),
	);
	$GLOBALS['wpdb']                      = $db;
	$GLOBALS['user']                      = 7;
	$GLOBALS['global_allowed']            = true;
	$GLOBALS['global_throw']              = false;
	$GLOBALS['global_calls']              = 0;
	IARF_LMS_Access_Policy::$manage       = true;
	IARF_LMS_Access_Policy::$revision     = 9;
	IARF_LMS_Access_Policy::$member                  = true;
	$GLOBALS['preview_logged_in']                    = true;
	$GLOBALS['preview_grant_diagnostic']             = false;
	$GLOBALS['preview_grant']                        = array(
		'user_id' => 8,
		'expires' => time() + 1000,
		'revoked' => false,
	);
	IARF_LMS_Course_Preview_Grant_Repository::$calls = array();
	IARF_LMS_Access_Policy::$throw        = false;
	IARF_LMS_Access_Policy::$missing      = false;
	IARF_LMS_Access_Policy::$calls        = 0;
	IARF_LMS_Access_Policy::$manage_calls = array();
	IARF_LMS_Localization_Service::$mode  = 'ok';
	IARF_LMS_Localization_Service::$error_data = array( 'content_revision' => 99, 'message' => 'do not leak' );
	IARF_LMS_Localization_Service::$calls = array();
	( new ReflectionProperty( IARF_LMS_Library_Authoring_Gateway::class, 'readiness_cache' ) )->setValue( null, null ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-authoring-gateway.php';
$r = new ReflectionClass( IARF_LMS_Library_Authoring_Gateway::class );
a( $r->isFinal() && 1 === IARF_LMS_Library_Authoring_Gateway::CONTRACT_VERSION, 'class contract' );
$prepare_db       = new Gateway_DB();
$prepare_sql      = 'SELECT DISTINCT %i FROM %i WHERE %i IN (%d) AND label = %s';
$prepare_expected = "SELECT DISTINCT `library``_item_id` FROM `wp_iarf_lms_courses` WHERE `library_item_id` IN (200) AND label = 'sample'";
$prepare_variadic = $prepare_db->prepare( $prepare_sql, 'library`_item_id', 'wp_iarf_lms_courses', 'library_item_id', 200, 'sample' );
$prepare_array    = $prepare_db->prepare( $prepare_sql, array( 'library`_item_id', 'wp_iarf_lms_courses', 'library_item_id', 200, 'sample' ) );
a( $prepare_expected === $prepare_variadic && $prepare_variadic === $prepare_array, 'fake prepare identifier escaping and variadic/array typed placeholders' );
$pin_probe = new Gateway_DB();
$pin_queries = array(
	'SELECT DISTINCT `library_item_id` FROM `wp_iarf_lms_courses` WHERE `library_item_id` IN (42) ORDER BY `library_item_id` ASC LOCK IN SHARE MODE',
	'SELECT DISTINCT `library_item_id` FROM `wp_iarf_lms_syllabus` WHERE `library_item_id` IN (42) ORDER BY `library_item_id` ASC LOCK IN SHARE MODE',
	'SELECT DISTINCT `library_item_id` FROM `wp_iarf_lms_attachments` WHERE `library_item_id` IN (42) ORDER BY `library_item_id` ASC LOCK IN SHARE MODE',
);
foreach ( $pin_queries as $pin_query ) {
	a( array() === $pin_probe->get_col( $pin_query ), 'each fixed live-pin query must return a clean empty result in this fixture' );
}
a( 3 === count( $pin_probe->queries ), 'fake get_col must log all three fixed live-item reads' );
foreach ( array( 'syllabus.file_version_id', 'syllabus.subtitle_version_id', 'attachments.file_version_id' ) as $retired_pin ) {
	list( $table, $column ) = explode( '.', $retired_pin );
	$query                  = "SELECT DISTINCT `{$column}` FROM `wp_iarf_lms_{$table}` WHERE `{$column}` IN (88) ORDER BY `{$column}` ASC LOCK IN SHARE MODE";
	a( false === $pin_probe->get_col( $query ) && 'unexpected direct pin column' === $pin_probe->last_error, 'retired flat version columns must not be accepted as current reference queries' );
}
a( false === $pin_probe->get_col( str_replace( ' LOCK IN SHARE MODE', '', $pin_queries[0] ) ) && 'unexpected direct pin query' === $pin_probe->last_error, 'plain unlocked live-pin query must fail with a diagnostic' );
a( false === $pin_probe->get_col( 'SELECT id FROM `wp_iarf_lms_courses`' ) && 'unexpected direct pin query' === $pin_probe->last_error, 'unknown get_col query must fail with a diagnostic instead of an empty result' );
$pin_probe->last_error = 'stale diagnostic';
$pin_probe->error      = true;
a( false === $pin_probe->get_col( $pin_queries[0] ) && 'raw direct pin lookup' === $pin_probe->last_error, 'get_col error must return false and set a fresh diagnostic' );
$pin_probe->error = false;
$pin_probe->throw = true;
$pin_threw = false;
try {
	$pin_probe->get_col( $pin_queries[0] );
} catch ( RuntimeException $error ) {
	$pin_threw = 'db raw failure' === $error->getMessage();
}
a( $pin_threw, 'get_col database exceptions must continue to propagate' );
$pin_probe->errors_suppressed = true;
$previous_suppression         = $pin_probe->suppress_errors( false );
$restored_suppression         = $pin_probe->suppress_errors( $previous_suppression );
a( true === $previous_suppression && false === $restored_suppression && true === $pin_probe->errors_suppressed, 'suppress_errors must return and restore the previous state' );
foreach ( array(
	'contract_version'                   => 0,
	'readiness'                          => 0,
	'preflight_media_upload'             => 8,
	'revalidate_media_upload'            => 8,
	'authorize_working_media_read'       => 3,
	'inspect_library_reference_deletion' => 2,
	'validate_recoverable_upload_claim'  => 1,
	'authorize_library_operation'        => 2,
) as $name => $arity ) {
	$m = $r->getMethod( $name );
	a( $m->isPublic() && $m->isStatic() && $m->getNumberOfParameters() === $arity, "reflection {$name}" ); }
reset_gateway();
$ready = IARF_LMS_Library_Authoring_Gateway::readiness();
a(
	$ready === array(
		'ready'                => true,
		'status'               => 'ready',
		'reason'               => 'ready',
		'installed_db_version' => '1.13.5',
		'required_db_version'  => '1.13.5',
		'contract_version'     => 1,
	),
	'ready envelope'
);
$n = count( $GLOBALS['wpdb']->queries );
a( $ready === IARF_LMS_Library_Authoring_Gateway::readiness() && $n === count( $GLOBALS['wpdb']->queries ), 'readiness cache' );
reset_gateway();
unset( $GLOBALS['wpdb']->tables['wp_iarf_lms_media_sources'] );
a( readiness_failure( 'schema_unready', 'schema_missing' ) === IARF_LMS_Library_Authoring_Gateway::readiness(), 'missing table envelope' );
foreach ( array( 'iarf_lms_localization_migration_pending', 'iarf_lms_state_migration_pending', 'iarf_lms_learning_migration_pending' ) as $o ) {
	reset_gateway();
	$GLOBALS['opt'][ $o ] = '1';
	a( readiness_failure( 'migration_pending', 'migration_pending' ) === IARF_LMS_Library_Authoring_Gateway::readiness(), "pending {$o} envelope" );
} reset_gateway();
$GLOBALS['opt']['iarf_lms_db_version'] = '0';
a( readiness_failure( 'schema_unready', 'db_version_behind', '0' ) === IARF_LMS_Library_Authoring_Gateway::readiness(), 'db version envelope' );
reset_gateway();
$GLOBALS['wpdb']->error = true;
a( readiness_failure( 'degraded', 'database_unavailable' ) === IARF_LMS_Library_Authoring_Gateway::readiness(), 'show error envelope' );
reset_gateway();
$GLOBALS['wpdb']->throw = true;
a( readiness_failure( 'degraded', 'readiness_failed' ) === IARF_LMS_Library_Authoring_Gateway::readiness(), 'readiness exception envelope' );
reset_gateway();
$retired_upload = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'translated_document', 'pl', 'original', 9, 7 );
a(
	media_failure( 'deny', 'invalid_media_role', 'translated_document' ) === $retired_upload
	&& 1 === IARF_LMS_Access_Policy::$calls
	&& array( array( 41, 7 ) ) === IARF_LMS_Access_Policy::$manage_calls
	&& array() === IARF_LMS_Localization_Service::$calls
	&& 0 === count( array_filter( $GLOBALS['wpdb']->queries, static fn( string $query ): bool => str_contains( $query, 'file_version_id FROM' ) ) ),
	'retired translated-document upload is denied without source-version lookup'
);
$u = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( 'allow' === $u['decision'] && 0 === $u['source_version_id'] && 9 === $u['current_revision'], 'upload allow' );
a( array( array( 41, 'attachment', 31, 'main', 'pl', 'original', 9 ) ) === IARF_LMS_Localization_Service::$calls, 'upload exact args' );
a( array_keys( $u ) === array( 'decision', 'reason', 'source_version_id', 'current_revision', 'contract_version', 'course_id', 'entity_type', 'entity_id', 'role', 'language_code', 'timeline_group', 'expected_revision' ), 'upload keys' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
$stale_upload = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( 'deny' === $stale_upload['decision'] && 'course_revision_conflict' === $stale_upload['reason'] && 10 === $stale_upload['current_revision'], 'strict upload preflight continues to reject a stale revision' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
$revalidated = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( 'allow' === $revalidated['decision'] && 9 === $revalidated['expected_revision'] && 10 === $revalidated['current_revision'] && 0 === $revalidated['source_version_id'], 'staged upload revalidation preserves its old identity at the current revision' );
a( array( array( 41, 'attachment', 31, 'main', 'pl', 'original', 10 ) ) === IARF_LMS_Localization_Service::$calls, 'revalidation rechecks exact typed context at current revision' );
a( array( array( 41, 7 ) ) === IARF_LMS_Access_Policy::$manage_calls, 'revalidation uses current explicit Native manager authority' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
$future_upload = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 11, 7 );
a( 'deny' === $future_upload['decision'] && 'course_revision_conflict' === $future_upload['reason'] && 0 === $future_upload['current_revision'] && 11 === $future_upload['expected_revision'], 'future staged revision is denied without exposing current revision' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
$invalid_revision = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 0, 7 );
a( 'deny' === $invalid_revision['decision'] && 'media_upload_context_required' === $invalid_revision['reason'] && 0 === $invalid_revision['current_revision'] && 0 === $invalid_revision['expected_revision'], 'invalid original revision is rejected without exposing current revision' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
IARF_LMS_Access_Policy::$manage = false;
$management_lost = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( 'deny' === $management_lost['decision'] && 'policy_denied' === $management_lost['reason'] && 0 === $management_lost['current_revision'] && array() === IARF_LMS_Localization_Service::$calls, 'management loss denies before detailed context or revision output' );
reset_gateway();
IARF_LMS_Access_Policy::$revision = 10;
IARF_LMS_Localization_Service::$mode = 'error:localization_entity_not_found';
$entity_lost = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( 'deny' === $entity_lost['decision'] && 'localization_entity_not_found' === $entity_lost['reason'] && 0 === $entity_lost['current_revision'], 'lost entity context denies without exposing current revision' );
reset_gateway();
$GLOBALS['opt']['iarf_lms_state_migration_pending'] = '1';
$unready_revalidation = IARF_LMS_Library_Authoring_Gateway::revalidate_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( media_failure( 'unavailable', 'migration_pending' ) === $unready_revalidation && 0 === IARF_LMS_Access_Policy::$calls && array() === IARF_LMS_Localization_Service::$calls, 'unready revalidation preserves finite readiness denial' );
reset_gateway();
$rich_language = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'zh_hant_tw', 'original', 9, 7 );
a( 'allow' === $rich_language['decision'] && 'zh-Hant-TW' === $rich_language['language_code'], 'multi-subtag BCP 47 language remains compatible' );
a( array( array( 41, 'course', 41, 'main', 'zh-Hant-TW', 'original', 9 ) ) === IARF_LMS_Localization_Service::$calls, 'canonical multi-subtag language reaches localization service' );
reset_gateway();
$legacy_language = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'english', 'original', 9, 7 );
a( 'allow' === $legacy_language['decision'] && 'en' === $legacy_language['language_code'], 'legacy language alias remains compatible' );
reset_gateway();
$u = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 0, 'bad', 0, 'bad', '!', '', 0, 7 );
a( 'deny' === $u['decision'] && 'course_not_found' === $u['reason'] && 1 === IARF_LMS_Access_Policy::$calls, 'course existence retains precedence over context validation' );
reset_gateway();
$u = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'bad', 41, 'main', 'pl', 'original', 9, 7 );
a( 'deny' === $u['decision'] && 'invalid_localization_entity' === $u['reason'] && 1 === IARF_LMS_Access_Policy::$calls && 1 === count( IARF_LMS_Access_Policy::$manage_calls ), 'invalid entity follows course authority' );
reset_gateway();
$u = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'bad', 'pl', 'original', 9, 7 );
a( 'deny' === $u['decision'] && 'invalid_media_role' === $u['reason'] && 1 === IARF_LMS_Access_Policy::$calls && 1 === count( IARF_LMS_Access_Policy::$manage_calls ), 'invalid role follows course authority' );
reset_gateway();
$u = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', '!', 'original', 9, 7 );
a( 'deny' === $u['decision'] && 'course_media_language_required' === $u['reason'] && 1 === IARF_LMS_Access_Policy::$calls && 1 === count( IARF_LMS_Access_Policy::$manage_calls ), 'invalid language follows course authority' );
foreach ( array(
	'negative course'    => array( -41, 'course', 41, 'main', 'pl', 'original', 9, 7 ),
	'negative entity'    => array( 41, 'course', -41, 'main', 'pl', 'original', 9, 7 ),
	'negative revision'  => array( 41, 'course', 41, 'main', 'pl', 'original', -9, 7 ),
	'fractional course'  => array( 41.5, 'course', 41, 'main', 'pl', 'original', 9, 7 ),
	'fractional entity'  => array( 41, 'course', 41.5, 'main', 'pl', 'original', 9, 7 ),
	'fractional revision' => array( 41, 'course', 41, 'main', 'pl', 'original', 9.5, 7 ),
	'nonnumeric course'  => array( 'course-id', 'course', 41, 'main', 'pl', 'original', 9, 7 ),
	'nonnumeric entity'  => array( 41, 'course', 'entity-id', 'main', 'pl', 'original', 9, 7 ),
	'nonnumeric revision' => array( 41, 'course', 41, 'main', 'pl', 'original', 'revision', 7 ),
	'overflow course'    => array( '9223372036854775808', 'course', 41, 'main', 'pl', 'original', 9, 7 ),
	'overflow entity'    => array( 41, 'course', '9223372036854775808', 'main', 'pl', 'original', 9, 7 ),
	'overflow revision'  => array( 41, 'course', 41, 'main', 'pl', 'original', '9223372036854775808', 7 ),
) as $label => $arguments ) {
	reset_gateway();
	$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( ...$arguments );
	$course_invalid = false !== strpos( $label, 'course' );
	a( 'deny' === $result['decision'] && ( $course_invalid ? 'course_not_found' : 'media_upload_context_required' ) === $result['reason'], "{$label} is rejected after the established authority precedence" );
	a( 1 === IARF_LMS_Access_Policy::$calls && ( $course_invalid ? 0 : 1 ) === count( IARF_LMS_Access_Policy::$manage_calls ) && array() === IARF_LMS_Localization_Service::$calls, "{$label} never reaches localization after its authority checks" );
}
reset_gateway();
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, -7 );
a( 'deny' === $result['decision'] && 'policy_denied' === $result['reason'] && 1 === IARF_LMS_Access_Policy::$calls && array( array( 41, 0 ) ) === IARF_LMS_Access_Policy::$manage_calls && array() === IARF_LMS_Localization_Service::$calls, 'negative user is bounded to anonymous and denied by course authority' );
reset_gateway();
IARF_LMS_Access_Policy::$manage = false;
a( media_failure( 'deny', 'policy_denied' ) === IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 ), 'manager deny envelope' );
reset_gateway();
IARF_LMS_Access_Policy::$manage = false;
$denied_invalid = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'bad', 31, 'bad', '!', '', 0, 7 );
a( 'deny' === $denied_invalid['decision'] && 'policy_denied' === $denied_invalid['reason'] && 1 === IARF_LMS_Access_Policy::$calls && 1 === count( IARF_LMS_Access_Policy::$manage_calls ) && array() === IARF_LMS_Localization_Service::$calls, 'manager denial precedes detailed upload-context validation' );
foreach ( array(
	'error' => 'deny|context_invalid',
	'bad'   => 'deny|context_invalid',
	'throw' => 'unavailable|authorization_failed',
) as $mode => $expected ) {
	reset_gateway();
	IARF_LMS_Localization_Service::$mode = $mode;
	[$decision, $reason]                 = explode( '|', $expected );
	a( media_failure( $decision, $reason ) === IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 ), "context {$mode} envelope" );
} reset_gateway();
$context_errors = array(
	'localization_entity_not_found',
	'invalid_media_role',
	'course_media_language_required',
	'expected_revision_required',
	'course_revision_conflict',
	'course_not_found',
	'policy_denied',
	'invalid_request',
	'context_invalid',
	'media_upload_context_required',
	'invalid_localization_entity',
);
foreach ( $context_errors as $code ) {
	reset_gateway();
	IARF_LMS_Localization_Service::$mode = 'error:' . $code;
	$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
	$expected_code     = 'expected_revision_required' === $code ? 'context_invalid' : $code;
	$expected_revision = 'course_revision_conflict' === $code ? 99 : 0;
	a( 'deny' === $result['decision'] && $expected_code === $result['reason'] && $expected_revision === $result['current_revision'] && 0 === $result['source_version_id'], "allowlisted context {$code} envelope" );
	a( ! isset( $result['message'], $result['data'], $result['errors'] ), "context {$code} does not leak raw error fields" );
}
reset_gateway();
IARF_LMS_Localization_Service::$mode = 'error:expected_revision_required';
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
a( 'context_invalid' === $result['reason'] && 0 === $result['current_revision'], 'unreachable expected-revision error is not exposed for a supplied revision' );
reset_gateway();
IARF_LMS_Localization_Service::$mode = 'error:course_revision_conflict';
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
a( 99 === $result['current_revision'] && 0 === $result['source_version_id'], 'revision conflict current revision' );
reset_gateway();
IARF_LMS_Localization_Service::$mode = 'error:course_revision_conflict';
IARF_LMS_Localization_Service::$error_data = array( 'content_revision' => -9, 'message' => 'do not leak' );
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
a( 0 === $result['current_revision'], 'negative revision is bounded to zero' );
reset_gateway();
IARF_LMS_Localization_Service::$mode = 'error:course_revision_conflict';
IARF_LMS_Localization_Service::$error_data = array( 'content_revision' => '999999999999999999999', 'message' => 'do not leak' );
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
a( 2147483647 === $result['current_revision'], 'large revision is bounded to int range' );
reset_gateway();
IARF_LMS_Localization_Service::$mode = 'malformed';
$result = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'course', 41, 'main', 'pl', 'original', 9, 7 );
a( 'deny' === $result['decision'] && 'context_invalid' === $result['reason'] && 0 === $result['current_revision'], 'malformed context error' );
reset_gateway();
$GLOBALS['opt']['iarf_lms_state_migration_pending'] = '1';
$unready_upload                                     = IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 );
a( media_failure( 'unavailable', 'migration_pending' ) === $unready_upload && 0 === IARF_LMS_Access_Policy::$calls && array() === IARF_LMS_Localization_Service::$calls, 'unready preflight envelope/downstream' );
reset_gateway();
$GLOBALS['opt']['iarf_lms_state_migration_pending'] = '1';
$unready_working                                    = IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 );
a( working_failure( 'unavailable', 'migration_pending' ) === $unready_working && 0 === IARF_LMS_Access_Policy::$calls, 'unready working envelope/downstream' );
reset_gateway();
$w = IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 );
a( 'allow' === $w['decision'] && 'manager_allowed' === $w['reason'], 'manager ready' );
a( array_keys( $w ) === array( 'decision', 'reason', 'course_id', 'library_version_id', 'contract_version' ), 'working keys' );
reset_gateway();
IARF_LMS_Access_Policy::$manage = false;
a( 'translator_assigned' === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 )['reason'], 'course-level translator assignment remains allowed regardless of track language' );
reset_gateway();
IARF_LMS_Access_Policy::$manage            = false;
$GLOBALS['wpdb']->row->translator_assigned = 0;
a( 'translator_not_assigned' === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 8 )['reason'], 'unassigned translator denied' );
foreach ( array( 'track_status', 'source_status' ) as $field ) {
	reset_gateway();
	$GLOBALS['wpdb']->row->{$field} = 'processing';
	a( working_failure( 'deny', 'working_source_unready' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 ), "{$field} envelope" );
}reset_gateway();
$GLOBALS['wpdb']->row = null;
a( working_failure( 'deny', 'working_source_not_found' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 ), 'missing source envelope' );
reset_gateway();
IARF_LMS_Library_Authoring_Gateway::readiness();
$GLOBALS['wpdb']->error = true;
a( working_failure( 'unavailable', 'working_source_lookup_failed' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 ), 'working query error envelope' );
reset_gateway();
$d = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 88, 88 ), array( 42 ) );
a( 'blocked' === $d['decision'] && array( 88 ) === $d['library_version_ids'] && array( 42 ) === $d['library_item_ids'] && array( 51 ) === $d['working_media_source_ids'], 'deletion dedupe' );
a( array_keys( $d ) === array( 'decision', 'reason', 'library_version_ids', 'library_item_ids', 'working_media_source_ids', 'working_media_track_ids', 'published_revision_ids', 'published_course_ids', 'contract_version' ), 'deletion keys' );
reset_gateway();
a( 'allow' === IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array(), array() )['decision'], 'empty deletion' );
reset_gateway();
$GLOBALS['wpdb']->revisions[0]['payload'] = '{';
a( deletion_failure( 'reference_lookup_failed' ) === IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 88 ) ), 'bad snapshot envelope' );
reset_gateway();
IARF_LMS_Library_Authoring_Gateway::readiness();
$GLOBALS['wpdb']->error = true;
a( deletion_failure( 'reference_lookup_failed' ) === IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 88 ) ), 'deletion db error envelope' );
foreach ( array(
	'course'     => array( 41, 41 ),
	'syllabus'   => array( 41, 31 ),
	'attachment' => array( 41, 31 ),
) as $type => $ids ) {
	reset_gateway();
	$db = $GLOBALS['wpdb'];
	a(
		'valid' === IARF_LMS_Library_Authoring_Gateway::validate_recoverable_upload_claim(
			array(
				'course_id'   => $ids[0],
				'entity_type' => $type,
				'entity_id'   => $ids[1],
			)
		)['decision'],
		"{$type} claim"
	);
	$expected_claim_queries = array(
		'course'     => 'SELECT COUNT(*) FROM wp_iarf_lms_courses WHERE id = 41',
		'syllabus'   => 'SELECT COUNT(*) FROM `wp_iarf_lms_syllabus` WHERE id = 31 AND course_id = 41',
		'attachment' => 'SELECT COUNT(*) FROM `wp_iarf_lms_attachments` WHERE id = 31 AND course_id = 41',
	);
	a( $expected_claim_queries[ $type ] === $db->queries[ array_key_last( $db->queries ) ], "{$type} claim must use the exact scoped table and bound identifiers" );
}reset_gateway();
$claim_probe = new Gateway_DB();
a( null === $claim_probe->get_var( 'SELECT COUNT(*) FROM `wp_iarf_lms_attachments` WHERE id = 31' ) && 'unexpected claim query' === $claim_probe->last_error, 'claim fake must reject an unscoped or unexpected entity query' );
$GLOBALS['wpdb']->count = 0;
a(
	'invalid' === IARF_LMS_Library_Authoring_Gateway::validate_recoverable_upload_claim(
		array(
			'course_id'   => 41,
			'entity_type' => 'attachment',
			'entity_id'   => 31,
		)
	)['decision'],
	'unlinked claim'
);
reset_gateway();
IARF_LMS_Library_Authoring_Gateway::readiness();
$GLOBALS['wpdb']->error = true;
a(
	claim_failure( 'claim_lookup_failed' ) === IARF_LMS_Library_Authoring_Gateway::validate_recoverable_upload_claim(
		array(
			'course_id'   => 41,
			'entity_type' => 'attachment',
			'entity_id'   => 31,
		)
	),
	'claim db error envelope'
);
foreach ( array( 'lms_item_create', 'lms_item_group_hardening_bypass', 'lms_staged_media_claim', 'lms_localization_publish' ) as $action ) {
	reset_gateway();
	a( 'allow' === IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( $action, 7 )['decision'], "{$action}" );
}reset_gateway();
$GLOBALS['global_allowed'] = false;
a( operation_failure( 'deny', 'policy_denied' ) === IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_item_create', 7 ), 'global deny envelope' );
reset_gateway();
a( operation_failure( 'deny', 'invalid_operation', 'unknown' ) === IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'unknown', 7 ), 'unknown op envelope' );
reset_gateway();
$GLOBALS['opt']['iarf_lms_state_migration_pending'] = '1';
$unready_operation                                  = IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_item_create', 7 );
a( operation_failure( 'unavailable', 'migration_pending' ) === $unready_operation && 0 === $GLOBALS['global_calls'], 'unready op envelope/downstream' );
reset_gateway();
IARF_LMS_Access_Policy::$missing = true;
a( media_failure( 'deny', 'course_not_found' ) === IARF_LMS_Library_Authoring_Gateway::preflight_media_upload( 41, 'attachment', 31, 'main', 'pl', 'original', 9, 7 ), 'upload missing course envelope' );
reset_gateway();
IARF_LMS_Access_Policy::$throw = true;
a( working_failure( 'unavailable', 'authorization_failed' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 ), 'working policy throwable envelope' );
reset_gateway();
$GLOBALS['wpdb']->revisions = array();
$working_only               = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 88 ) );
a( 'blocked' === $working_only['decision'] && array() === $working_only['published_revision_ids'], 'working-only reference' );
reset_gateway();
$GLOBALS['wpdb']->sources = array();
$published_only           = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( array( 88 ), array( 42 ) );
a( 'blocked' === $published_only['decision'] && array() === $published_only['working_media_source_ids'] && array( 71 ) === $published_only['published_revision_ids'], 'published-only reference' );
reset_gateway();
$GLOBALS['global_throw'] = true;
a( operation_failure( 'unavailable', 'authorization_failed' ) === IARF_LMS_Library_Authoring_Gateway::authorize_library_operation( 'lms_item_create', 7 ), 'operation throwable envelope' );

reset_gateway();
if ( '' !== $GLOBALS['preview_fault'] ) {
	a( true === IARF_LMS_Library_Authoring_Gateway::readiness()['ready'], 'preview dependency does not change base readiness' );
	a( 'allow' === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 7 )['decision'], 'preview dependency does not change normal manager authority' );
	a( working_failure( 'unavailable', 'preview_authority_unavailable' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), 'preview missing/throw/malformed authority fails closed' );
	echo "preview fault passed\n";
	exit;
}
IARF_LMS_Access_Policy::$manage            = false;
$GLOBALS['wpdb']->row->translator_assigned = 0;
a( 'deny' === IARF_LMS_Library_Authoring_Gateway::authorize_working_media_read( 41, 88, 8 )['decision'], 'named preview grantee lacks normal manager/translator authority' );
$preview = IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only the standalone fixture process uses this synthetic state; no live WordPress runtime is loaded.
a( working_failure( 'allow', 'preview_allowed' ) === $preview, 'ready exact named grantee preview' );
a( array( array( 41, 8 ) ) === IARF_LMS_Course_Preview_Grant_Repository::$calls, 'preview rechecks current named grant with exact principal' );
foreach ( array( 'absent', 'revoked', 'expired', 'nonmember', 'notloggedin' ) as $case ) {
	reset_gateway();
	IARF_LMS_Access_Policy::$manage            = false;
	$GLOBALS['wpdb']->row->translator_assigned = 1;
	if ( 'absent' === $case ) {
		$GLOBALS['preview_grant'] = array();
	}
	if ( 'revoked' === $case ) {
		$GLOBALS['preview_grant']['revoked'] = true;
	}
	if ( 'expired' === $case ) {
		$GLOBALS['preview_grant']['expires'] = time() - 1;
	}
	if ( 'nonmember' === $case ) {
		IARF_LMS_Access_Policy::$member = false;
	}
	if ( 'notloggedin' === $case ) {
		$GLOBALS['preview_logged_in'] = false;
	}
	a( working_failure( 'deny', 'preview_forbidden' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), "{$case}: preview cannot substitute translator authority" );
}
reset_gateway();
a( working_failure( 'deny', 'preview_forbidden' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 0 ), 'anonymous preview denied by current service' );
reset_gateway();
$GLOBALS['preview_grant_diagnostic'] = true;
a( working_failure( 'unavailable', 'preview_authority_unavailable' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), 'preview grant diagnostic never allows despite a positive result' );
foreach ( array( 'track_status', 'source_status' ) as $field ) {
	reset_gateway();
	$GLOBALS['wpdb']->row->{$field} = 'processing';
	a( working_failure( 'deny', 'working_source_unready' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), 'preview requires both readiness fields' );
}
foreach ( array( 'course_id', 'library_version_id' ) as $field ) {
	reset_gateway();
	$GLOBALS['wpdb']->row->{$field} = 999;
	a( working_failure( 'deny', 'working_source_not_found' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), 'preview requires exact current source identity' );
}
reset_gateway();
IARF_LMS_Library_Authoring_Gateway::readiness();
$GLOBALS['wpdb']->error = true;
a( working_failure( 'unavailable', 'working_source_lookup_failed' ) === IARF_LMS_Library_Authoring_Gateway::authorize_working_preview_media_read( 41, 88, 8 ), 'preview lookup diagnostic fails closed' );
foreach ( array( 'authorize_working_media_read', 'authorize_working_preview_media_read' ) as $method ) {
	foreach ( array( false, true ) as $reverse ) {
		reset_gateway();
		$ready                         = clone $GLOBALS['wpdb']->row;
		$ready->track_id               = 2;
		$ready->source_id              = 20;
		$unready                       = clone $ready;
		$unready->source_status        = 'processing';
		$unready->track_id             = 1;
		$unready->source_id            = 1;
		$GLOBALS['wpdb']->working_rows = $reverse ? array( $ready, $unready ) : array( $unready, $ready );
		$before                        = count( $GLOBALS['wpdb']->queries );
		$value                         = IARF_LMS_Library_Authoring_Gateway::{$method}( 41, 88, 'authorize_working_media_read' === $method ? 7 : 8 );
		a( 'allow' === $value['decision'], 'matching ready source wins in either duplicate order' );
		$queries = array_filter( array_slice( $GLOBALS['wpdb']->queries, $before ), static fn( $q ) => str_contains( $q, 'AS translator_assigned' ) );
		a( 1 === count( $queries ), 'duplicate matching retains one membership SELECT' );
	}
}
foreach ( array( 'absent', 'throw', 'malformed' ) as $fault ) {
	$output = array();
	$status = 0; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only the standalone fixture process uses this synthetic state; no live WordPress runtime is loaded.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --preview-fault ' . escapeshellarg( $fault ), $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The escaped fixed local PHP fixture is isolated because optional classes cannot be unloaded.
	a( 0 === $status && 'preview fault passed' === implode( "\n", $output ), 'isolated preview dependency fault' );
}
echo "LMS Library authoring gateway test passed.\n";
