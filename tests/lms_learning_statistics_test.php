<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function current_time( $format, $gmt = false ) {
    unset( $gmt );
    $now = $GLOBALS['learning_test_utc_now'] ?? '2026-12-23 12:00:00';
    $date = new DateTimeImmutable( $now, new DateTimeZone( 'UTC' ) );
    return $format === 'mysql' ? $date->format( 'Y-m-d H:i:s' ) : $date->format( $format );
}
function apply_filters( $hook, $value ) {
    return array_key_exists( $hook, $GLOBALS['learning_test_filters'] ?? [] ) ? $GLOBALS['learning_test_filters'][ $hook ] : $value;
}
function user_can( $user_id, $capability ) { return ! empty( $GLOBALS['site_administrator'] ); }
function get_avatar_url( $user_id ) { return 'avatar-' . (int) $user_id; }

final class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( $feature, $course_id = 0 ) { unset( $feature, $course_id ); return true; }
}

final class IARF_LMS_Access_Policy {
    public static function course( $course_id ) {
        return (object) [
            'id' => (int) $course_id,
            'slug' => 'sample-course',
            'title' => 'Sample Course',
            'type' => 'self-paced',
            'status' => 'published',
            'content_revision' => 1,
            'publication_state' => 'published',
            'manager_user_id' => 5,
        ];
    }
    public static function can_view_learning_analytics( $course, $viewer_id ) { unset( $course, $viewer_id ); return true; }
    public static function can_view_participant_identity( $course, $viewer_id ) { unset( $course, $viewer_id ); return true; }
    public static function capabilities( $course, $viewer_id ) { unset( $course, $viewer_id ); return []; }
}

final class IARF_LMS_Learning_Profile_Service {
    public function get_management_profile( $course_id ) {
        unset( $course_id );
        return [ 'progress_mode' => 'off', 'quizzes_enabled' => false, 'assignments_enabled' => false, 'credential_mode' => 'none', 'presets' => [] ];
    }
}

final class IARF_LMS_Learning_Participant_Cursor {
    public function decode( $token, string $binding ) { unset( $token, $binding ); return null; }
    public function encode( array $position, string $binding ) { unset( $position, $binding ); return 'cursor'; }
}

final class Learning_Stats_Wpdb {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $tables = [
        'iarf_lms_learning_events', 'iarf_lms_learner_media_progress', 'iarf_lms_participant_rollups',
        'iarf_lms_course_daily_rollups', 'iarf_lms_enrollment', 'iarf_lms_course_staff',
        'iarf_lms_assessment_attempts', 'iarf_lms_assessment_placements', 'iarf_lms_assessments',
        'iarf_lms_learner_item_progress', 'iarf_lms_syllabus', 'iarf_lms_courses',
    ];
    public array $sql_log = [];
    public array $queries = [];
    public array $updates = [];
    public array $aggregate_row = [];
    public array $participant_rows = [];
    public array $added = [];
    public string $last_error = '';
    public array $event_rows = [];
    public int $grading_count = 0;
    public int $manager_user_id = 5;
    public array $daily_counts = [];
    public array $current_rollup = [];
    public array $media_aggregate = [];
    public ?string $last_event = null;
    public int $delete_batch = 0;

    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback( '/%[sdf]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index ] ?? '';
            $index++;
            if ( $match[0] === '%d' ) return (string) (int) $value;
            if ( $match[0] === '%f' ) return (string) (float) $value;
            return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
        }, $query );
    }
    public function query( $sql ) {
        $this->sql_log[] = $sql;
        $this->queries[] = $sql;
        if ( preg_match( '/^DELETE FROM wp_iarf_lms_learning_events WHERE id IN \(([\d,]+)\)$/', $sql, $m ) ) {
            $ids = array_map( 'intval', explode( ',', $m[1] ) );
            $this->event_rows = array_values( array_filter( $this->event_rows, static fn( $row ) => ! in_array( $row['id'], $ids, true ) ) );
            return count( $ids );
        }
        return 1;
    }
    public function get_row( $sql, $output = null ) {
        unset( $output );
        $this->sql_log[] = $sql;
        if ( str_contains( $sql, 'SELECT active_learning_seconds, last_activity_at' ) ) {
            return $this->current_rollup;
        }
        if ( 1 === preg_match( '/SELECT\s+\*\s+FROM\s+\S*iarf_lms_participant_rollups\s+WHERE\s+enrollment_id\s*=/', $sql ) ) {
            return array_merge( [ 'active_learning_seconds' => 0, 'last_activity_at' => null ], $this->current_rollup );
        }
        if ( str_contains( $sql, 'SELECT completion_status,completion_decided_at,last_activity_at' ) ) {
            return array_merge( [ 'completion_status' => 'not_started', 'completion_decided_at' => null ], $this->current_rollup );
        }
        if ( str_contains( $sql, 'SUM(active_seconds)' ) ) return $this->media_aggregate;
        if ( str_contains( $sql, 'SELECT COUNT(*) enrolled' ) ) return $this->aggregate_row;
        return null;
    }
    public function get_results( $sql, $output = null ) {
        unset( $output );
        $this->sql_log[] = $sql;
        if ( str_contains( $sql, 'FROM wp_iarf_lms_enrollment e' ) && str_contains( $sql, 'ORDER BY' ) ) return $this->participant_rows;
        if ( str_contains( $sql, 'GROUP BY t.course_id' ) ) {
            return $this->grading_count ? [ [ 'course_id' => 7, 'waiting' => $this->grading_count, 'oldest_submitted_at' => '2026-12-01 09:00:00' ] ] : [];
        }
        return [];
    }
    public function get_col( $sql ) {
        $this->sql_log[] = $sql;
        if ( str_contains( $sql, 'iarf_lms_learning_audit_events' ) ) return $this->added;
        if ( ! preg_match( "/^SELECT id FROM wp_iarf_lms_learning_events WHERE occurred_at < '([^']+)' ORDER BY id LIMIT (\d+)$/", $sql, $m ) ) return [];
        $old = array_filter( $this->event_rows, static fn( $row ) => strcmp( (string) $row['occurred_at'], $m[1] ) < 0 );
        return array_slice( array_column( $old, 'id' ), 0, (int) $m[2] );
    }
    public function get_var( $sql ) {
        $this->sql_log[] = $sql;
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", trim( $sql ), $match ) ) {
            $suffix = str_replace( 'wp_', '', $match[1] );
            return in_array( $suffix, $this->tables, true ) ? $match[1] : null;
        }
        if ( str_contains( $sql, 'SELECT manager_user_id FROM wp_iarf_lms_courses' ) ) return (string) $this->manager_user_id;
        if ( str_contains( $sql, 'COUNT(*) FROM wp_iarf_lms_assessment_attempts a' ) && str_contains( $sql, 'needs_grading' ) ) return (string) $this->grading_count;
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_iarf_lms_enrollment e' ) ) return (string) ( $this->daily_counts['enrolled'] ?? 0 );
        if ( str_contains( $sql, 'SELECT COUNT(DISTINCT e.user_id) FROM wp_iarf_lms_learning_events e' ) ) return (string) ( $this->daily_counts['active_learners'] ?? 0 );
        if ( str_contains( $sql, 'SUM(e.wall_active_ms)' ) ) return (string) ( $this->daily_counts['active_ms'] ?? 0 );
        if ( str_contains( $sql, 'SUM(wall_active_ms)' ) ) {
            $this->sql_log[] = 'RAW_EVENT_ACTIVE_READ';
            return '999000';
        }
        if ( str_contains( $sql, 'MAX(occurred_at)' ) ) return $this->last_event;
        if ( str_contains( $sql, 'MAX(last_activity_at)' ) ) return null;
        if ( str_contains( $sql, 'SELECT COUNT(*)' ) ) return '0';
        return '0';
    }
    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        unset( $format, $where_format );
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        if ( str_contains( (string) $table, 'iarf_lms_participant_rollups' ) ) {
            $this->current_rollup = array_merge( $this->current_rollup, $data );
        }
        return 1;
    }
    public function insert( $table, $data ) { $this->sql_log[] = 'INSERT ' . $table; return 1; }
}

$GLOBALS['learning_test_utc_now'] = '2026-12-23 12:00:00';
$GLOBALS['learning_test_filters'] = [];
$GLOBALS['wpdb'] = new Learning_Stats_Wpdb();
$wpdb = $GLOBALS['wpdb'];

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-query-service.php';

if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
	/** Stands in for the publication service; this scenario publishes no syllabus rows, as before. */
	final class IARF_LMS_Publication_Service {
		public function get_published_snapshot( $course_id ) {
			unset( $course_id );
			return array( 'syllabus' => array() );
		}

		public function get_published_snapshots( array $course_ids, $include_archived = false ) {
			unset( $include_archived );
			return array_fill_keys( array_map( 'intval', $course_ids ), array( 'syllabus' => array() ) );
		}
	}
}


$assertions = 0;
$assert = static function( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $assertions++;
};

// Assessment scoring lives in its own loaded helper.
$repository_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php' );
$assessment_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-assessment-rollup.php' );
$loader_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
$assert( class_exists( 'IARF_LMS_Learning_Assessment_Rollup' ) && ! str_contains( $repository_source, 'private function assessment_rollup_metrics' ), 'assessment rollup scoring moved out of the repository' );
$assert( str_contains( $assessment_source, 'public function assessment_rollup_metrics' ) && str_contains( $loader_source, 'learning/class-learning-assessment-rollup.php' ), 'assessment rollup helper is loaded with its siblings' );

// Shared staff exclusion helper uses the staff table with an active-status NOT EXISTS.
$GLOBALS['wpdb'] = new Learning_Stats_Wpdb();
$wpdb = $GLOBALS['wpdb'];
$exclusion = IARF_LMS_Learning_Repository::learner_exclusion_sql( 7, 'e.user_id', 5 );
$assert( str_contains( $exclusion, 'e.user_id <> 5' ) && str_contains( $exclusion, "NOT EXISTS (SELECT 1 FROM wp_iarf_lms_course_staff cs WHERE cs.course_id = 7 AND cs.user_id = e.user_id AND cs.status = 'active')" ), 'shared learner exclusion uses manager and active-staff NOT EXISTS' );
$assert( ! str_contains( IARF_LMS_Learning_Repository::learner_exclusion_sql( 7, 'e.user_id', 0 ), '<>' ), 'no manager condition is added when the manager id is absent' );

// Summary, participants and awaiting-grading queries exclude manager and active staff.
$GLOBALS['wpdb']->aggregate_row = [ 'enrolled' => '4', 'active_learners' => '2', 'average_progress' => '50', 'completed' => '1', 'credential_ready' => '0', 'video_active_seconds' => '0', 'video_unique_seconds' => '0', 'data_fresh_at' => null ];
$GLOBALS['wpdb']->grading_count = 3;
$query_service = new IARF_LMS_Learning_Query_Service();
$summary = $query_service->summary( 7, 99, 30 );
$assert( is_array( $summary ) && $summary['metrics']['awaiting_grading'] === 3, 'summary still returns metrics' );
$summary_queries = implode( "\n", $GLOBALS['wpdb']->sql_log );
$assert( str_contains( $summary_queries, "e.user_id <> 5 AND NOT EXISTS (SELECT 1 FROM wp_iarf_lms_course_staff cs WHERE cs.course_id = 7 AND cs.user_id = e.user_id AND cs.status = 'active')" ), 'summary learner aggregate excludes manager and active staff' );
$assert( str_contains( $summary_queries, 'GROUP BY t.course_id' ) && ! str_contains( $summary_queries, 'a.user_id <> 5' ), 'awaiting-grading count is the grading list count, staff attempts included' );

$GLOBALS['wpdb']->sql_log = [];
$GLOBALS['wpdb']->participant_rows = [];
$participants = $query_service->participants( 7, 99, [] );
$assert( is_array( $participants ) && $participants['items'] === [], 'participants returns its list shape' );
$participant_queries = implode( "\n", $GLOBALS['wpdb']->sql_log );
$assert( str_contains( $participant_queries, "e.user_id <> 5 AND NOT EXISTS (SELECT 1 FROM wp_iarf_lms_course_staff cs WHERE cs.course_id = 7 AND cs.user_id = e.user_id AND cs.status = 'active')" ), 'participants query excludes manager and active staff' );

// The course team does not learn the address of somebody it added, in the list or by searching for it.
$GLOBALS['wpdb']->tables[] = 'iarf_lms_learning_audit_events';
$GLOBALS['wpdb']->added    = [ '11' ];
$GLOBALS['wpdb']->participant_rows = array_map( static fn( $id ) => [ 'user_id' => $id, 'enrollment_id' => 100 + $id, 'date_enrolled' => '', 'display_name' => "Person $id", 'user_email' => "person$id@example.test", 'user_nicename' => "person-$id", 'enrollment_status' => 'active', 'last_activity_at' => null, 'updated_at' => null, 'sort_value' => '' ], [ 11, 12 ] );
$emails = static fn(): array => array_column( $query_service->participants( 7, 99, [ 'query' => 'example' ] )['items'], 'email', 'user_id' );
$GLOBALS['wpdb']->sql_log = [];
$assert( $emails() === [ 11 => '', 12 => 'person12@example.test' ], 'the address of an added person is kept from the course team' );
$assert( str_contains( implode( "\n", $GLOBALS['wpdb']->sql_log ), 'AND e.user_id NOT IN (11)) OR u.user_nicename' ), 'and a search by address does not find them' );
$GLOBALS['site_administrator'] = true;
$assert( $emails()[11] === 'person11@example.test', 'a site administrator sees it' );
$GLOBALS['site_administrator'] = false;

// Daily rollup excludes staff and manager from enrolled and active figures.
$GLOBALS['wpdb']->sql_log = [];
$GLOBALS['wpdb']->queries = [];
$GLOBALS['wpdb']->daily_counts = [ 'enrolled' => 4, 'active_learners' => 2, 'active_ms' => 9000 ];
$repository = new IARF_LMS_Learning_Repository();
$assert( $repository->recompute_daily_rollup( 7, '2026-12-22' ) === true, 'daily rollup saves for a retained day' );
$daily_sql = implode( "\n", $GLOBALS['wpdb']->sql_log );
$assert( str_contains( $daily_sql, "e.user_id <> 5 AND NOT EXISTS (SELECT 1 FROM wp_iarf_lms_course_staff cs WHERE cs.course_id = 7 AND cs.user_id = e.user_id AND cs.status = 'active')" ), 'daily enrolled and active queries exclude manager and active staff' );
$daily_insert = null;
foreach ( $GLOBALS['wpdb']->queries as $query ) {
    if ( str_contains( $query, 'INSERT INTO wp_iarf_lms_course_daily_rollups' ) ) $daily_insert = $query;
}
$assert( is_string( $daily_insert ) && str_contains( $daily_insert, '(7,\'2026-12-22\',4,2,9,' ), 'daily enrolled and active figures come from the excluded counts' );

// A day older than event retention is left alone; disabling retention allows recomputation.
$GLOBALS['wpdb']->sql_log = [];
$GLOBALS['wpdb']->queries = [];
$assert( $repository->recompute_daily_rollup( 7, '2026-01-01' ) === true, 'old daily rollup returns without error' );
$assert( ! str_contains( implode( "\n", $GLOBALS['wpdb']->sql_log ), 'FROM wp_iarf_lms_enrollment e' ) && $GLOBALS['wpdb']->queries === [], 'old daily rollup leaves the stored row alone' );
$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 0;
$GLOBALS['wpdb']->queries = [];
$assert( $repository->recompute_daily_rollup( 7, '2026-01-01' ) === true && count( $GLOBALS['wpdb']->queries ) === 1, 'retention 0 recomputes old daily rows too' );
$GLOBALS['learning_test_filters'] = [];

// Evidence totals survive deletion of old raw events and use durable media progress.
$GLOBALS['learning_test_filters'] = [];
$GLOBALS['wpdb'] = new Learning_Stats_Wpdb();
$wpdb = $GLOBALS['wpdb'];
$evidence_repository = new IARF_LMS_Learning_Repository();
$wpdb->current_rollup = [ 'active_learning_seconds' => '500', 'video_active_seconds' => '500', 'video_unique_seconds' => '400', 'last_activity_at' => '2026-10-05 10:00:00' ];
$wpdb->media_aggregate = [ 'active_seconds' => '180', 'unique_seconds' => '120', 'last_played_at' => '2026-10-02 10:00:00' ];
$wpdb->last_event = null;
$assert( $evidence_repository->recompute_evidence_rollup( [ 'id' => 9, 'course_id' => 7, 'user_id' => 12 ] ) === true, 'evidence rollup recomputes without old events' );
$evidence_update = $wpdb->updates[0]['data'] ?? [];
$assert( ( $evidence_update['active_learning_seconds'] ?? null ) === 500 && ( $evidence_update['last_activity_at'] ?? null ) === '2026-10-05 10:00:00', 'stored active time and last activity never fall after event deletion' );
$assert( ( $evidence_update['video_active_seconds'] ?? null ) === 180 && ( $evidence_update['video_unique_seconds'] ?? null ) === 120, 'video totals follow the media progress, which is kept' );
$assert( ! in_array( 'RAW_EVENT_ACTIVE_READ', $wpdb->sql_log, true ), 'active learning time is not recomputed from raw event wall time' );
$wpdb->updates = [];
$wpdb->sql_log = [];
$wpdb->current_rollup = [ 'active_learning_seconds' => '0', 'video_active_seconds' => '0', 'video_unique_seconds' => '0', 'last_activity_at' => null ];
$wpdb->media_aggregate = [ 'active_seconds' => '240', 'unique_seconds' => '180', 'last_played_at' => '2026-10-08 10:00:00' ];
$assert( $evidence_repository->recompute_evidence_rollup( [ 'id' => 9, 'course_id' => 7, 'user_id' => 12 ] ) === true, 'evidence rollup uses media progress when stored totals are empty' );
$second_update = $wpdb->updates[0]['data'] ?? [];
$assert( ( $second_update['active_learning_seconds'] ?? null ) === 240 && ( $second_update['last_activity_at'] ?? null ) === '2026-10-08 10:00:00', 'active time comes from media progress and last activity follows it' );

// Learning event retention filter range and bounded deletion.
$GLOBALS['learning_test_filters'] = [];
$assert( iarf_learning_event_retention_days() === 90, 'learning event retention defaults to ninety days' );
$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 5;
$assert( iarf_learning_event_retention_days() === 30, 'learning event retention has a minimum of thirty days' );
$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 0;
$assert( iarf_learning_event_retention_days() === 0, 'zero disables learning event deletion' );
$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 365;
$assert( iarf_learning_event_retention_days() === 365, 'a longer configured learning event retention is honoured' );
$GLOBALS['learning_test_filters'] = [];

$GLOBALS['wpdb'] = new Learning_Stats_Wpdb();
$wpdb = $GLOBALS['wpdb'];
$wpdb->event_rows = [
    [ 'id' => 1, 'occurred_at' => '2026-09-01 00:00:00' ],
    [ 'id' => 2, 'occurred_at' => '2026-09-02 00:00:00' ],
    [ 'id' => 3, 'occurred_at' => '2026-09-03 00:00:00' ],
    [ 'id' => 4, 'occurred_at' => '2026-09-04 00:00:00' ],
    [ 'id' => 5, 'occurred_at' => '2026-09-05 00:00:00' ],
    [ 'id' => 6, 'occurred_at' => '2026-12-20 00:00:00' ],
];
$deleted = IARF_LMS_Learning_Repository::prune_expired_events( 2 );
$deletes = array_values( array_filter( $wpdb->queries, static fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_iarf_lms_learning_events' ) ) );
$assert( $deleted === 5 && count( $deletes ) === 3 && count( $wpdb->event_rows ) === 1 && (int) $wpdb->event_rows[0]['id'] === 6, 'expired events delete in bounded batches and recent events remain' );
$reads = array_values( array_filter( $wpdb->sql_log, static fn( $sql ) => str_starts_with( $sql, 'SELECT id FROM wp_iarf_lms_learning_events' ) ) );
$assert( str_contains( $reads[0], "'2026-09-24 12:00:00'" ) && str_contains( $reads[0], 'LIMIT 2' ), 'expired events are found by the UTC ninety-day cutoff, a batch at a time' );
$assert( ! str_contains( implode( "\n", $deletes ), 'occurred_at' ), 'deleting by date would lock every row of the table' );

$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 10;
$wpdb->event_rows = [ [ 'id' => 7, 'occurred_at' => '2026-11-01 00:00:00' ] ];
$wpdb->queries = [];
$assert( IARF_LMS_Learning_Repository::prune_expired_events( 2 ) === 1, 'minimum retention applies to the configured filter too' );
$assert( str_contains( implode( "\n", $wpdb->sql_log ), "'2026-11-23 12:00:00'" ) && $wpdb->event_rows === [], 'below-minimum retention uses thirty days' );

$GLOBALS['learning_test_filters']['iarf_learning_event_retention_days'] = 0;
$wpdb->event_rows = [ [ 'id' => 8, 'occurred_at' => '2020-01-01 00:00:00' ] ];
$wpdb->queries = [];
$assert( IARF_LMS_Learning_Repository::prune_expired_events( 2 ) === 0 && $wpdb->queries === [] && count( $wpdb->event_rows ) === 1, 'retention zero keeps all events without delete queries' );

echo "LMS learning statistics tests passed ({$assertions} assertions).\n";
