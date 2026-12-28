<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error { private $code; public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; } public function get_error_code() { return $this->code; } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function absint( $value ) { return abs( (int) $value ); }
$GLOBALS['subtitle_hook_calls'] = array();
/**
 * Record fixture hook invocations.
 *
 * @param mixed ...$args Hook arguments.
 * @return void
 */
function do_action( ...$args ) {
	$GLOBALS['subtitle_hook_calls'][] = $args;
}
function wp_list_pluck( $list, $field ) {
    return array_map( static function( $item ) use ( $field ) {
        return is_object( $item ) ? ( $item->$field ?? null ) : ( $item[$field] ?? null );
    }, $list );
}
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';

/** Return the explicit fixture WordPress principal. */
function get_current_user_id(): int {
	return 7;
}

class Subtitle_Locked_Hash_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $queries = [];
    public $track_reads = [];
    public $source_reads = [];
    public $media_track_reads = 0;
    public $selected_hash = '';
    public $begin_fail = false;
    public $new_hash = '';
    public $fail_stale_update = false;
    public $fail_media_track_read_at = 0;
    public $track_rows_by_read = [];
    public $source_rows_by_read = [];
	/**
	 * Shared checked SQL protocol.
	 *
	 * @var IARF_Course_Lifecycle_Transaction_Test_DB
	 */
	private IARF_Course_Lifecycle_Transaction_Test_DB $transaction_probe;

	/** Initialize the shared transaction protocol. */
	public function __construct() {
		$this->transaction_probe = new IARF_Course_Lifecycle_Transaction_Test_DB();
	}

    public function reset_case() {
		$this->transaction_probe = new IARF_Course_Lifecycle_Transaction_Test_DB();

        $this->last_error = '';
        $this->queries = [];
        $this->track_reads = [];
        $this->source_reads = [];
        $this->media_track_reads = 0;
        $this->selected_hash = '';
        $this->begin_fail = false;
        $this->new_hash = '';
        $this->fail_stale_update = false;
        $this->fail_media_track_read_at = 0;
        $this->track_rows_by_read = [];
        $this->source_rows_by_read = [];
    }
	/**
	 * Prepare only shared control/admission statements; retain business templates.
	 *
	 * @param string $sql SQL template.
	 * @param mixed  ...$args Bindings.
	 * @return string Prepared control/admission SQL or the business template.
	 */
	public function prepare( $sql, ...$args ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT)\b/', $sql ) || str_contains( $sql, 'information_schema.TABLES' ) ) {
			return $this->transaction_probe->prepare( $sql, ...$args );
		}
		return $sql;
	}

	/**
	 * Preserve the caller's suppression state through shared probes.
	 *
	 * @param bool $suppress Requested state.
	 * @return bool Previous state.
	 */
	public function suppress_errors( $suppress = true ): bool {
		return $this->transaction_probe->suppress_errors( $suppress );
	}
    public function get_var( $sql ) {
		if ( 'SELECT @@session.autocommit' === $sql ) {
			return $this->transaction_probe->get_var( $sql );
		}
        if ( false !== strpos( $sql, 'source_language' ) ) return 'en';
        if ( false !== strpos( $sql, 'content_revision' ) ) return 9;
        if ( false !== strpos( $sql, 'iarf_lms_course_languages' ) || false !== strpos( $sql, 'id <> ' ) ) return 0;
        return 1;
    }
    public function get_row( $sql, $mode = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
			$row              = $this->transaction_probe->get_row( $sql, $mode );
			$this->last_error = $this->transaction_probe->last_error;
			return $row;
		}
		$locked_track_sql = 'SELECT * FROM wp_iarf_lms_media_tracks '
			. 'WHERE id = %d AND course_id = %d FOR UPDATE';
		if ( $locked_track_sql === $sql ) {
			return subtitle_track_row();
		}
        if ( false !== strpos( $sql, 'free_library_item_versions' ) ) return [ 'projected_hash' => $this->selected_hash, 'canonical_hash' => $this->selected_hash ];
        return (object) [ 'id' => 5, 'source_language' => 'en', 'content_revision' => 8 ];
    }
    public function get_results( $sql, $mode = null ) {
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
			return $this->transaction_probe->get_results( $sql, $mode );
		}
        if ( false !== strpos( $sql, 'FROM wp_iarf_lms_media_tracks t' ) ) {
            $read = ++$this->media_track_reads;
            if ( $read === $this->fail_media_track_read_at ) {
                $this->last_error = 'simulated media track read failure';
                $this->track_reads[] = [ 'number' => $read, 'sql' => $sql, 'error' => true, 'rows' => [] ];
                return [];
            }
            $rows = $this->track_rows_by_read[$read] ?? [];
            $this->track_reads[] = [ 'number' => $read, 'sql' => $sql, 'error' => false, 'rows' => $rows ];
            return $rows;
        }
        if ( false !== strpos( $sql, 'FROM wp_iarf_lms_media_sources WHERE track_id IN' ) ) {
            $this->source_reads[] = [ 'track_read' => $this->media_track_reads, 'sql' => $sql ];
            return $this->source_rows_by_read[$this->media_track_reads] ?? [];
        }
        return [];
    }
    public function query( $sql ) {
		$sql = trim( $sql );
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT)\b/', $sql ) ) {
			$result           = $this->transaction_probe->query( $sql );
			$this->last_error = $this->transaction_probe->last_error;
			return $result;
		}
		$this->queries[] = $sql;
		if ( in_array( $sql, array( 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ), true ) ) {
			$this->transaction_probe->options['start_result'] = $this->begin_fail ? false : 0;
			$result           = $this->transaction_probe->query( $sql );
			$this->last_error = $this->transaction_probe->last_error;
			return $result;
		}
        if ( $this->fail_stale_update && false !== strpos( $sql, 'UPDATE wp_iarf_lms_localizations SET updated_at = UTC_TIMESTAMP(), is_stale=1' ) ) return false;
        return 1;
    }
	/**
	 * Record update calls in the fixture query trace.
	 *
	 * @param string $table Table name.
	 * @param array  $data Update data.
	 * @param array  $where Match criteria.
	 * @return int Number of affected rows.
	 */
	public function update( $table, $data, $where ) {
		$this->queries[] = 'fixture wpdb update ' . $table . ' (' . count( $data ) . ', ' . count( $where ) . ')';
		if ( false !== strpos( $table, 'media_tracks' ) && $this->new_hash ) {
			$this->selected_hash = $this->new_hash;
		}
		return 1;
	}
}
function subtitle_track_row( $readiness = 'ready', $source_hash = '' ) {
    return [
        'id' => '31', 'course_id' => '5', 'entity_type' => 'course', 'entity_id' => '5',
        'role' => 'subtitle', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'camera-a',
        'label' => '', 'readiness_status' => $readiness, 'is_default' => '1', 'sort_order' => '0',
        'source_hash' => $source_hash, 'announce_on_publish' => '1',
    ];
}
function subtitle_source_row( $readiness = 'ready', $source_hash = '' ) {
    return [
        'id' => '51', 'track_id' => '31', 'provider' => 'library', 'provider_ref' => '501',
        'library_version_id' => '501', 'source_url' => '', 'readiness_status' => $readiness,
        'provider_managed' => '1', 'source_hash' => $source_hash, 'is_default' => '1',
    ];
}
$db = new Subtitle_Locked_Hash_DB();
$GLOBALS['wpdb'] = $db;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$db->reset_case();
$db->selected_hash = str_repeat( 'b', 64 );
$result = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, [
    'entity_type' => 'course', 'entity_id' => 5, 'role' => 'subtitle', 'language' => 'en',
    'timeline_group' => 'camera-a', 'readiness_status' => 'ready', 'expected_revision' => 8,
    'expected_selected_subtitle_hash' => str_repeat( 'a', 64 ),
] );
if ( ! is_wp_error( $result ) || 'subtitle_source_hash_conflict' !== $result->get_error_code()
	|| array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' ) !== $db->queries ) {
    fwrite( STDERR, "Locked subtitle hash change did not conflict and roll back before mutation.\n" );
    exit( 1 );
}
echo "Locked subtitle hash regression test passed.\n";

$db->reset_case();
$db->begin_fail = true;
$begin_failed = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, [
    'entity_type' => 'course', 'entity_id' => 5, 'role' => 'main', 'language' => 'en', 'expected_revision' => 8,
] );
if ( ! is_wp_error( $begin_failed ) || 'media_track_transaction_failed' !== $begin_failed->get_error_code()
	|| array( 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE' ) !== $db->queries ) {
    fwrite( STDERR, "Failed transaction start did not stop before writes.\n" ); exit( 1 );
}

$db->reset_case();
array_splice( $GLOBALS['subtitle_hook_calls'], 0 );
$db->fail_media_track_read_at = 1;
$saved_read_failed = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, [
    'entity_type' => 'course', 'entity_id' => 5, 'role' => 'main', 'language' => 'en', 'expected_revision' => 8,
] );
if ( ! is_wp_error( $saved_read_failed ) || 'media_track_read_failed' !== $saved_read_failed->get_error_code()
	|| 'START TRANSACTION' !== ( $db->queries[0] ?? null )
	|| 'ROLLBACK AND NO CHAIN NO RELEASE' !== ( $db->queries[ count( $db->queries ) - 1 ] ?? null )
	|| ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->queries, true ) || in_array( 'COMMIT AND NO CHAIN NO RELEASE', $db->queries, true )
	|| 1 !== $db->media_track_reads || array( 1 ) !== array_column( $db->track_reads, 'number' )
	|| array() !== $db->track_reads[0]['rows'] || empty( $db->track_reads[0]['error'] )
	|| array() !== $db->source_reads
	|| false !== strpos( implode( "\n", $db->queries ), 'fixture wpdb update wp_iarf_lms_media_sources' )
	|| array() !== $GLOBALS['subtitle_hook_calls'] ) {
    fwrite( STDERR, "Saved track read failure did not roll back before commit.\n" ); exit( 1 );
}
echo "Media transaction failure regressions passed.\n";

$old_hash = str_repeat( 'a', 64 );
$new_hash = str_repeat( 'b', 64 );
$source_params = [ 'entity_type' => 'course', 'entity_id' => 5, 'role' => 'subtitle', 'language' => 'en', 'timeline_group' => 'camera-a', 'readiness_status' => 'ready', 'expected_revision' => 8, 'expected_selected_subtitle_hash' => $old_hash ];
$db->reset_case();
$db->selected_hash = $old_hash;
$db->new_hash = $new_hash;
$db->track_rows_by_read  = array( 1 => array( subtitle_track_row( 'ready', $new_hash ) ) );
$db->source_rows_by_read = array( 1 => array( subtitle_source_row( 'ready', $new_hash ) ) );
$staled = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, $source_params );
$track_stale_sql = array_values( array_filter( $db->queries, static function( $query ) { return false !== strpos( $query, "UPDATE wp_iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status='draft'" ); } ) );
$localization_stale_sql = array_values( array_filter( $db->queries, static function( $query ) { return false !== strpos( $query, 'UPDATE wp_iarf_lms_localizations SET updated_at = UTC_TIMESTAMP(), is_stale=1' ); } ) );
if ( is_wp_error( $staled ) || count( $track_stale_sql ) !== 1 || count( $localization_stale_sql ) !== 1
    || false === strpos( $track_stale_sql[0], 'timeline_group=%s' ) || false === strpos( $track_stale_sql[0], 'source_hash=%s' )
    || false === strpos( $localization_stale_sql[0], 'entity_type=%s' ) || false === strpos( $localization_stale_sql[0], 'source_hash=%s' )
	|| ! in_array( 'COMMIT AND NO CHAIN NO RELEASE', $db->queries, true ) || 1 !== $db->media_track_reads
	|| 31 !== (int) $db->track_reads[0]['rows'][0]['id']
    || count( $db->source_reads ) !== 1 || 31 !== $staled['media_track']['id']
    || 5 !== $staled['media_track']['course_id'] || true !== $staled['media_track']['announce_on_publish']
    || 501 !== $staled['media_track']['sources'][0]['library_version_id']
    || true !== $staled['media_track']['sources'][0]['provider_managed'] ) {
    fwrite( STDERR, "Source subtitle replacement did not stale exact bound targets atomically.\n" ); exit( 1 );
}
echo "Source subtitle staleness transaction regressions passed.\n";

$db->reset_case();
$db->selected_hash = $old_hash;
$db->new_hash = $new_hash;
$db->fail_stale_update = true;
$db->track_rows_by_read  = array( 1 => array( subtitle_track_row( 'ready', $new_hash ) ) );
$db->source_rows_by_read = array( 1 => array( subtitle_source_row( 'ready', $new_hash ) ) );
$failed_stale = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, $source_params );
if ( ! is_wp_error( $failed_stale ) || 'source_subtitle_stale_update_failed' !== $failed_stale->get_error_code()
	|| ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->queries, true ) || in_array( 'COMMIT AND NO CHAIN NO RELEASE', $db->queries, true ) ) {
    fwrite( STDERR, "Target staleness update failure did not roll back source replacement.\n" ); exit( 1 );
}
echo "Source subtitle staleness transaction regressions passed.\n";

$db->reset_case();
$db->selected_hash = $old_hash;
$db->track_rows_by_read  = array( 1 => array( subtitle_track_row( 'processing', $old_hash ) ) );
$db->source_rows_by_read = array( 1 => array( subtitle_source_row( 'processing', $old_hash ) ) );
$pending_params = $source_params; $pending_params['readiness_status'] = 'processing';
$pending = ( new IARF_LMS_Localization_Service() )->save_media_track( 5, 31, $pending_params );
if ( is_wp_error( $pending ) || count( array_filter( $db->queries, static function( $query ) { return false !== strpos( $query, 'SET updated_at = UTC_TIMESTAMP(), is_stale=1' ) || false !== strpos( $query, "SET updated_at = CASE WHEN readiness_status='draft'" ); } ) ) !== 0 ) {
    fwrite( STDERR, "Pending source subtitle upload staled a target before selection changed.\n" ); exit( 1 );
}
echo "Pending source staging staleness regression passed.\n";
