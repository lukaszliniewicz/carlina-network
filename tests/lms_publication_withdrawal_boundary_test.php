<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- Preserve the standalone fixture filename convention.
/**
 * Shared behavioral/fault matrix for the real database-only withdrawal owner.
 *
 * @package IARFNetworkTests
 */

// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.VariableComment, Squiz.Commenting.ClassComment -- Fixture-local WordPress/native protocol doubles, not public APIs.
// phpcs:disable Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, Generic.Classes.DuplicateClassName -- Self-contained mutually exclusive Library capability doubles plus the actual owner.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Preserve WordPress and database protocol signatures in doubles.
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private $data = null ) {}
	public function get_error_code(): string {
		return $this->code; }
	public function get_error_data() {
		return $this->data; }
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
function rest_do_request( $request ) {
	++$GLOBALS['wpdb']->rest_calls;
	throw new RuntimeException( 'REST is prohibited in this database-only fixture.' ); }
function get_current_user_id(): int {
	return 7; }
function current_time( $type, $gmt = false ): string {
	return '2026-10-06 12:00:00'; }
function withdrawal_assert( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private CLI assertion label, no web output or source content.
	}
}
function do_action( $name, ...$arguments ): void {
	withdrawal_assert( ! $GLOBALS['wpdb']->active, 'Action ran inside withdrawal SQL.' );
	$GLOBALS['wpdb']->effects[] = $name;
}
final class IARF_Course_Service {
	public function resync_publication_activity( $course ): void {
		withdrawal_assert( ! $GLOBALS['wpdb']->active, 'Activity ran inside withdrawal SQL.' );
		$GLOBALS['wpdb']->effects[] = 'activity';
	}
}
final class IARF_LMS_Access_Policy {
	public static function can_manage( $course, $actor ): bool {
		withdrawal_assert( $GLOBALS['wpdb']->active && 5 === (int) $course->id && 7 === $actor, 'Policy lost locked course or explicit actor.' );
		return 'permission' !== $GLOBALS['wpdb']->fault;
	}
}

$fixture_mode = $argv[1] ?? 'matrix';
if ( 'old-library' === $fixture_mode ) {
	final class Free_Library_LMS_Projection_Service {}
} elseif ( 'no-library' !== $fixture_mode ) {
	final class Free_Library_LMS_Projection_Service {
		public function withdraw_projection( int $course, int $published, int $root ) {
			$db = $GLOBALS['wpdb'];
			++$db->library_calls;
			withdrawal_assert( $db->active && 5 === $course && 11 === $published && 29 === $root && 0 === $db->writes, 'Library was not called in the admitted scope before Network writes.' );
			if ( 'library_failed' === $db->fault ) {
				return new WP_Error( 'library_fixture_failed', '', array( 'status' => 409 ) ); }
			if ( 'library_throw' === $db->fault ) {
				throw new RuntimeException( 'private diagnostic' ); }
			if ( 'library_malformed' === $db->fault ) {
				return array(
					'root_item_id'     => 30,
					'content_revision' => 4,
				); }
			$db->root = array(
				'id'               => 29,
				'status'           => 'draft',
				'is_unlisted'      => 1,
				'content_revision' => 4,
			);
			if ( 'library_scope_lost' === $db->fault ) {
				$db->active = false; }
			return array(
				'root_item_id'     => 29,
				'content_revision' => 4,
			);
		}
	}
}

/** Database double preserves both stores through the real transaction helper. */
final class Withdrawal_Boundary_DB {
	public string $prefix   = 'wp_';
	public $last_error      = '';
	public $last_result     = array();
	public bool $active     = false;
	public bool $suppressed = false;
	public string $fault;
	public int $writes           = 0;
	public int $library_calls    = 0;
	public int $rest_calls       = 0;
	public array $events         = array();
	public array $effects        = array();
	public array $course         = array(
		'id'                    => '5',
		'content_revision'      => '2',
		'published_revision_id' => '11',
		'library_item_id'       => '29',
		'status'                => 'published',
		'library_sync_mode'     => 'owned',
		'publication_state'     => 'published',
		'sync_state'            => 'idle',
		'manager_user_id'       => '7',
	);
	public array $root           = array(
		'id'               => 29,
		'status'           => 'publish',
		'is_unlisted'      => 0,
		'content_revision' => 3,
	);
	public array $revisions      = array(
		array(
			'id'             => 11,
			'payload'        => 'immutable',
			'revision_state' => 'published',
		),
	);
	public array $credits        = array( array( 'author_id' => 71 ) );
	public string $localization  = 'published';
	public ?string $published_at = '2026-10-05 00:00:00';
	public string $language      = 'published';
	public string $calendar_event = 'approved';
	private array $preimage      = array();
	private int $course_reads    = 0;
	public function __construct( string $fault = '' ) {
		$this->fault = $fault; }
	public function state(): array {
		return array( $this->course, $this->root, $this->revisions, $this->credits, $this->localization, $this->published_at, $this->language, $this->calendar_event ); }
	public function prepare( string $sql, ...$arguments ): string {
		$values = 1 === count( $arguments ) && is_array( $arguments[0] ) ? $arguments[0] : $arguments;
		return preg_replace_callback(
			'/%[ids]/',
			static function ( array $placeholder ) use ( &$values ): string {
				$value = array_shift( $values );
				return '%i' === $placeholder[0] ? '`' . $value . '`' : ( '%d' === $placeholder[0] ? (string) $value : "'" . $value . "'" );
			},
			$sql
		);
	}
	public function suppress_errors( bool $value ): bool {
		$before           = $this->suppressed;
		$this->suppressed = $value;
		return $before; }
	public function get_var( string $sql ) {
		if ( 'SELECT @@session.autocommit' === $sql ) {
			return 'unknown' === $this->fault ? '0' : '1'; }
		throw new RuntimeException( 'Unexpected get_var.' );
	}
	public function get_row( string $sql, $format = null ) {
		withdrawal_assert( 'SHOW ERRORS LIMIT 1' === $sql, 'Unexpected get_row.' );
		return array( 'Code' => '1305' );
	}
	public function get_col( string $sql ): array {
		withdrawal_assert( ! $this->active && str_contains( $sql, 'iarf_lms_sync_jobs' ), 'Caption effect ran inside SQL.' );
		$this->effects[] = 'caption_cancel';
		return array();
	}
	public function get_results( string $sql ): array {
		withdrawal_assert( str_contains( $sql, 'information_schema.TABLES' ), 'Unexpected admission query.' );
		preg_match_all( "/'([^']+)'/", $sql, $captures );
		withdrawal_assert( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_course_revisions', 'wp_iarf_lms_localizations', 'wp_iarf_lms_course_languages' ) === $captures[1], 'Withdrawal widened its admitted footprint.' );
		return array_map(
			fn( $table ) => (object) array(
				'table_name'   => $table,
				'table_engine' => 'engine' === $this->fault ? 'MyISAM' : 'InnoDB',
			),
			$captures[1]
		);
	}
	private function rows( array $rows ) {
		$this->last_result = $rows;
		return count( $rows );
	}
	public function query( string $sql ) {
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) ) {
			return 0; }
		if ( str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
			if ( $this->active ) {
				return 0; }
			$this->last_error = 'savepoint missing';
			return false;
		}
		$this->events[] = $sql;
		if ( 'START TRANSACTION' === $sql ) {
			$this->preimage = $this->state();
			$this->active   = true;
			if ( 'start_false' === $this->fault ) {
				return false; }
			if ( 'start_throw' === $this->fault ) {
				throw new RuntimeException( 'private start' ); }
			return 0;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
			if ( 'rollback' === $this->fault ) {
				return false; }
			[ $this->course, $this->root, $this->revisions, $this->credits, $this->localization, $this->published_at, $this->language, $this->calendar_event ] = $this->preimage;
			$this->active = false;
			return 0;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
			if ( 'commit_failed' === $this->fault ) {
				return false; }
			$this->active = false;
			if ( 'commit_false' === $this->fault ) {
				return false; }
			if ( 'commit_throw' === $this->fault ) {
				throw new RuntimeException( 'private lost acknowledgement' ); }
			return 0;
		}
		withdrawal_assert( $this->active, 'Business SQL escaped active scope.' );
		if ( str_starts_with( $sql, 'SELECT * FROM `wp_iarf_lms_courses`' ) ) {
			++$this->course_reads;
			if ( 'missing' === $this->fault ) {
				return $this->rows( array() ); }
			if ( 'read_false' === $this->fault ) {
				return false; }
			if ( 'read_throw' === $this->fault ) {
				throw new RuntimeException( 'private read' ); }
			if ( 'read_diagnostic' === $this->fault ) {
				$this->last_error = 'private read diagnostic'; }
			if ( 'read_null_diagnostic' === $this->fault ) {
				$this->last_error = null; }
			if ( 'read_subclass' === $this->fault ) {
				$row = new class() extends stdClass {};
				foreach ( $this->course as $key => $value ) {
					$row->$key = $value;
				} return $this->rows( array( $row ) ); }
			if ( 'read_oversize' === $this->fault ) {
				return $this->rows( array_fill( 0, 3, (object) $this->course ) ); }
			if ( 'read_envelope' === $this->fault ) {
				return $this->rows( array( $this->course ) ); }
			if ( 'read_count' === $this->fault ) {
				$this->last_result = array( (object) $this->course );
				return 0; }
			if ( 'read_duplicate' === $this->fault ) {
				return $this->rows( array( (object) $this->course, (object) $this->course ) ); }
			if ( 'postread' === $this->fault && $this->course_reads > 1 ) {
				return $this->rows( array( (object) array_merge( $this->course, array( 'published_revision_id' => '12' ) ) ) ); }
			return $this->rows( array( (object) $this->course ) );
		}
		if ( str_contains( $sql, 'iarf_lms_course_revisions' ) ) {
			if ( 'candidate_false' === $this->fault ) {
				return false; }
			if ( 'candidate_bad' === $this->fault ) {
				return $this->rows( array( (object) array( 'id' => '01' ) ) ); }
			return $this->rows( 'candidate' === $this->fault ? array( (object) array( 'id' => '12' ) ) : array() );
		}
		if ( str_starts_with( $sql, 'SELECT id ' ) ) {
			return $this->rows( 'remaining_published' === $this->fault ? array( (object) array( 'id' => 1 ) ) : array() );
		}
		if ( str_starts_with( $sql, 'UPDATE ' ) ) {
			++$this->writes;
			if ( 'write_false' === $this->fault || 'rollback' === $this->fault ) {
				return false; }
			if ( 'write_throw' === $this->fault ) {
				throw new RuntimeException( 'private write' ); }
			if ( 'write_bool' === $this->fault ) {
				return true; }
			if ( 'write_zero' === $this->fault ) {
				return 0; }
			if ( 'write_diagnostic' === $this->fault ) {
				$this->last_error = 'private write diagnostic'; }
			if ( str_contains( $sql, 'UPDATE `wp_iarf_lms_courses`' ) ) {
				withdrawal_assert( str_contains( $sql, "WHERE id = 5 AND status = 'published' AND content_revision = 2 AND published_revision_id = 11" ), 'CAS omitted current identity.' );
				$this->course['status']            = 'draft';
				$this->course['publication_state'] = 'draft';
				$this->course['sync_state']        = 'idle';
				$this->course['content_revision']  = '3';
			} elseif ( str_contains( $sql, 'iarf_lms_localizations' ) ) {
				if ( 'localization_false' === $this->fault ) {
					return false; }
				$this->localization = 'approved';
				$this->published_at = null;
			} elseif ( str_contains( $sql, 'iarf_lms_course_languages' ) ) {
				if ( 'language_false' === $this->fault ) {
					return false; }
				$this->language = 'approved';
			} elseif ( str_contains( $sql, 'iarf_cal_events' ) ) {
				if ( 'calendar_false' === $this->fault ) {
					return false; }
				if ( str_contains( $sql, "status = 'lms_hidden'" ) ) {
					$this->calendar_event = 'lms_hidden'; }
			} else {
				throw new RuntimeException( 'Unexpected write.' ); }
			return 1;
		}
		throw new RuntimeException( 'Unexpected SQL.' );
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

function withdrawal_run( string $fault = '', array $course = array(), array $input = array( 5, 2, 7 ), bool $publisher = false, bool $initial_active = false ): array {
	$db              = new Withdrawal_Boundary_DB( $fault );
	$db->course      = array_merge( $db->course, $course );
	$db->active      = $initial_active;
	$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind the disposable WordPress protocol double.
	$before          = $db->state();
	$result          = $publisher ? ( new IARF_LMS_Publication_Service() )->withdraw_publication( ...$input ) : ( new IARF_LMS_Publication_Withdrawal_Service( $db ) )->withdraw( ...$input );
	withdrawal_assert( 0 === $db->rest_calls, 'Withdrawal attempted a REST call.' );
	withdrawal_assert( false === $db->suppressed, 'Transaction probe leaked suppression.' );
	withdrawal_assert( $db->revisions === $before[2] && $db->credits === $before[3], 'Withdrawal changed immutable revisions or credits.' );
	return array( $db, $result, $before );
}
function withdrawal_error( array $measurement, string $code, ?string $outcome = null, bool $unchanged = true ): void {
	[ $db, $result, $before ] = $measurement;
	withdrawal_assert( is_wp_error( $result ) && $result->get_error_code() === $code, 'Unexpected finite error: ' . $code );
	withdrawal_assert( ( $result->get_error_data()['outcome'] ?? null ) === $outcome, 'Wrong durability outcome.' );
	withdrawal_assert( array() === $db->effects, 'Failure performed postcommit effects.' );
	if ( $unchanged ) {
		withdrawal_assert( $before === $db->state(), 'Failure did not restore both stores.' ); }
}
function withdrawal_success( array $measurement, bool $hidden, bool $effects = false ): void {
	[ $db, $result, $before ] = $measurement;
	withdrawal_assert( is_array( $result ) && true === $result['success'] && 3 === $result['content_revision'] && 11 === $result['published_revision'], 'Wrong successful current revision.' );
	withdrawal_assert( 'lms_hidden' === $db->calendar_event, 'A future session of the withdrawn course stayed on the calendar.' );
	withdrawal_assert( ! $db->active && 'draft' === $db->course['status'] && 'approved' === $db->localization && null === $db->published_at && 'approved' === $db->language, 'Successful state was not committed.' );
	withdrawal_assert( $hidden ? 'draft' === $db->root['status'] && 1 === $db->library_calls : $before[1] === $db->root && 0 === $db->library_calls, 'Wrong root mutation.' );
	withdrawal_assert( $effects ? array( 'iarf_lms_course_revision_advanced', 'activity', 'iarf_lms_course_unpublished', 'caption_cancel' ) === $db->effects : array() === $db->effects, 'Wrong postcommit effects.' );
}

if ( in_array( $fixture_mode, array( 'no-library', 'old-library' ), true ) ) {
	withdrawal_error( withdrawal_run( '', array(), array( 5, 2, 7 ), true ), 'library_withdrawal_unavailable' );
	withdrawal_success( withdrawal_run( '', array( 'library_sync_mode' => 'linked' ) ), false );
	withdrawal_success( withdrawal_run( '', array( 'library_item_id' => '0' ) ), false );
} else {
	withdrawal_success( withdrawal_run(), true );
	withdrawal_success( withdrawal_run( '', array(), array( 5, 2, 7 ), true ), true, true );
	withdrawal_success( withdrawal_run( '', array( 'library_sync_mode' => 'linked' ) ), false );
	withdrawal_success( withdrawal_run( '', array( 'library_item_id' => '0' ) ), false );
	foreach ( array( 'read_false', 'read_throw', 'read_diagnostic', 'read_null_diagnostic', 'read_envelope', 'read_subclass', 'read_oversize', 'read_count', 'read_duplicate', 'candidate_false', 'candidate_bad', 'library_throw', 'library_malformed', 'write_false', 'write_throw', 'write_bool', 'write_zero', 'write_diagnostic', 'localization_false', 'language_false', 'calendar_false', 'postread', 'remaining_published' ) as $fault ) {
		withdrawal_error( withdrawal_run( $fault, array(), array( 5, 2, 7 ), true ), 'course_withdrawal_failed' );
	}
	foreach ( array( array( 'id' => '05' ), array( 'content_revision' => true ), array( 'published_revision_id' => '-1' ), array( 'library_item_id' => null ), array( 'status' => null ), array( 'library_sync_mode' => 'bogus' ) ) as $course ) {
		withdrawal_error( withdrawal_run( '', $course ), 'course_withdrawal_failed' );
	}
	withdrawal_error( withdrawal_run( 'library_failed' ), 'library_fixture_failed' );
	withdrawal_error( withdrawal_run( 'missing' ), 'course_not_found' );
	withdrawal_error( withdrawal_run( '', array( 'content_revision' => '3' ) ), 'course_revision_conflict' );
	withdrawal_error( withdrawal_run( '', array( 'status' => 'draft' ) ), 'course_not_published' );
	withdrawal_error( withdrawal_run( '', array( 'published_revision_id' => '0' ) ), 'course_not_published' );
	withdrawal_error( withdrawal_run( 'candidate' ), 'publication_candidate_active' );
	withdrawal_error( withdrawal_run( 'permission' ), 'rest_forbidden' );
	withdrawal_error( withdrawal_run( '', array(), array( 5, 2, 8 ) ), 'course_withdrawal_actor_mismatch' );
	foreach ( array( array( 0, 2, 7 ), array( 5, 0, 7 ), array( 5, 2, 0 ) ) as $input ) {
		$case = withdrawal_run( '', array(), $input );
		withdrawal_error( $case, 'course_withdrawal_invalid' );
		withdrawal_assert( array() === $case[0]->events, 'Invalid inputs reached SQL.' );
	}
	foreach ( array( 'start_false', 'start_throw' ) as $fault ) {
		$case = withdrawal_run( $fault );
		withdrawal_error( $case, 'course_withdrawal_failed' );
		withdrawal_assert( 0 === $case[0]->library_calls && 0 === $case[0]->writes && ! $case[0]->active, 'Failed START reached either store.' );
	}
	withdrawal_error( withdrawal_run( 'start_false', array( 'library_sync_mode' => 'linked' ) ), 'course_withdrawal_failed' );
	withdrawal_error( withdrawal_run( 'engine' ), 'course_transaction_schema_unavailable' );
	withdrawal_error( withdrawal_run( 'unknown' ), 'course_transaction_state_unknown' );
	$active = withdrawal_run( '', array(), array( 5, 2, 7 ), false, true );
	withdrawal_error( $active, 'course_transaction_active' );
	withdrawal_assert( $active[0]->active && array() === $active[0]->events, 'Borrowed scope was taken over.' );
	foreach ( array( 'commit_failed', 'commit_false', 'commit_throw', 'rollback', 'library_scope_lost' ) as $fault ) {
		$case = withdrawal_run( $fault, array(), array( 5, 2, 7 ), true );
		withdrawal_error( $case, 'course_withdrawal_failed', 'unknown', false );
		if ( str_starts_with( $fault, 'commit_' ) ) {
			withdrawal_assert( ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $case[0]->events, true ), 'COMMIT uncertainty triggered rollback.' );
			if ( 'commit_failed' !== $fault ) {
				withdrawal_assert( ! $case[0]->active && 'draft' === $case[0]->root['status'] && 'draft' === $case[0]->course['status'], 'Lost acknowledgement did not retain committed stores.' );
			}
		}
	}
	$committed       = withdrawal_run();
	$GLOBALS['wpdb'] = $committed[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reuse the committed disposable connection for stale-retry proof.
	$retry           = ( new IARF_LMS_Publication_Withdrawal_Service( $committed[0] ) )->withdraw( 5, 2, 7 );
	withdrawal_assert( is_wp_error( $retry ) && 'course_revision_conflict' === $retry->get_error_code(), 'Stale retry hid the current state conflict.' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Finite standalone CLI result.
fwrite( STDOUT, "Publication withdrawal boundary matrix passed: {$fixture_mode}\n" );
