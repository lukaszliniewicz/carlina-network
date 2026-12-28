<?php
declare(strict_types=1);

/* Actual public-service lifecycle fixture; SQL stays inside this stateful double. */
$test_root = getenv( 'TEST_ROOT' );
if ( false === $test_root || '' === $test_root ) $test_root = dirname( __DIR__ );
$test_root = realpath( $test_root );
if ( false === $test_root ) {
    fwrite( STDERR, "TEST_ROOT does not resolve to a repository root.\n" );
    exit( 2 );
}
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $test_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return (string) $value; }
function esc_url_raw( $value ): string { return trim( (string) $value ); }
function sanitize_key( $value ): string { return (string) ( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: '' ); }
function absint( $value ): int { return abs( (int) $value ); }
function wp_list_pluck( $list, $field ): array {
    $out = [];
    foreach ( (array) $list as $row ) {
        if ( is_object( $row ) && isset( $row->{$field} ) ) $out[] = $row->{$field};
        elseif ( is_array( $row ) && array_key_exists( $field, $row ) ) $out[] = $row[$field];
    }
    return $out;
}
function do_action( ...$args ): void {
    global $wpdb;
    $GLOBALS['probe_hooks'][] = [ 'hook' => (string) ( $args[0] ?? '' ), 'args' => array_slice( $args, 1 ), 'transaction_open' => $wpdb->transaction_open ];
}
function as_unschedule_all_actions( $hook, $args = [], $group = '' ): int {
    global $wpdb;
    $GLOBALS['probe_scheduler'][] = [ 'kind' => 'action_scheduler', 'hook' => $hook, 'args' => $args, 'group' => $group, 'transaction_open' => $wpdb->transaction_open ];
    return 0;
}
function wp_clear_scheduled_hook( $hook, $args = [] ): int {
    global $wpdb;
    $GLOBALS['probe_scheduler'][] = [ 'kind' => 'wp_cron', 'hook' => $hook, 'args' => $args, 'transaction_open' => $wpdb->transaction_open ];
    return 0;
}
function iarf_delete_resource_activities( $kind, $resource_id ): void {
    global $wpdb;
    $id = (int) $resource_id;
    $present = (bool) ( $GLOBALS['probe_activity_markers'][$id] ?? false );
    $GLOBALS['probe_activity_calls'][] = [ 'kind' => $kind, 'resource_id' => $id, 'marker_present_before' => $present, 'transaction_open' => $wpdb->transaction_open ];
    $GLOBALS['probe_activity_markers'][$id] = false;
}

/* Narrow language, permalink, contributor, scheduler and activity boundaries. */
final class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ): string { return strtolower( trim( (string) $value ) ); }
    public function language_exists( $language, $enabled_only = true ): bool { return 'en' === self::normalize_language( $language ); }
	/**
	 * Record revision admission for the draft-writer fixture.
	 *
	 * @param int   $course_id         Course being updated.
	 * @param mixed $expected_revision Expected revision value.
	 * @param bool  $for_update        Whether the check is for an update.
	 * @return bool
	 */
	public function assert_expected_revision( $course_id, $expected_revision, $for_update = false ) {
		$GLOBALS['probe_course_update_events'][] = array(
			'kind'              => 'expected_revision',
			'course_id'         => (int) $course_id,
			'expected_revision' => $expected_revision,
			'for_update'        => (bool) $for_update,
		);
		return true;
	}
	/**
	 * Record translation staleness for the draft-writer fixture.
	 *
	 * @param int $course_id Course being updated.
	 * @return bool
	 */
	public function mark_stale_translations( $course_id ) {
		$GLOBALS['probe_course_update_events'][] = array(
			'kind'      => 'mark_stale',
			'course_id' => (int) $course_id,
		);
		return true;
	}
	/**
	 * Record the revision advance for the draft-writer fixture.
	 *
	 * @param int    $course_id Course being updated.
	 * @param string $state     Requested revision state.
	 * @return int
	 */
	public function advance_course_revision( $course_id, $state = 'dirty' ) {
		$GLOBALS['probe_course_update_events'][] = array(
			'kind'      => 'advance_revision',
			'course_id' => (int) $course_id,
			'state'     => (string) $state,
		);
		return 9;
	}
}
final class IARF_LMS_Permalink_Service {
    public static function unique_course_slug( $title, $exclude_id = 0 ): string {
        $slug = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $title ), '-' ) );
        $GLOBALS['probe_permalink_calls'][] = [ 'title' => (string) $title, 'exclude_id' => (int) $exclude_id, 'slug' => $slug ];
        return $slug;
    }
}
final class IARF_LMS_Contributor_Service {
    public function admit_course_profiles( $contributors = null, $organisers = null ) {
        return array();
    }
    public function save_for_course( $course_id, $contributors, $organisers, $notify = true, $classification_profiles = null ) {
        if ( array() !== $classification_profiles ) throw new RuntimeException( 'Lifecycle fixture must forward its empty admitted profile map.' );
        $GLOBALS['probe_contributor_calls'][] = [ 'course_id' => (int) $course_id, 'contributors' => $contributors, 'organisers' => $organisers, 'notify' => (bool) $notify ];
        return $GLOBALS['probe_contributor_error'] ?? true;
    }
}

final class IARF_Course_Lifecycle_Probe_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $transaction_open = false;
    public int $insert_id = 0;
    public $autocommit = 1;
    public bool $error_suppression = false;
    public array $tables = [];
    public array $operation_events = [];
    public array $control_events = [];
    public array $read_events = [];
    public array $admission_events = [];
    public array $transaction_state_events = [];
    public array $unknown_operations = [];
    private array $suffixes;
    private array $faults;
    private ?array $snapshot = null;
    private int $next_course_id;
    private $last_diagnostic_code = null;

    public function __construct( array $faults = [], int $next_course_id = 1001 ) {
        $this->faults = $faults;
        $this->next_course_id = $next_course_id;
        $this->transaction_open = $this->fault( 'initial_transaction_open' );
        $this->autocommit = $faults['autocommit'] ?? 1;
        $this->suffixes = [
            'iarf_lms_courses', 'iarf_lms_course_revisions', 'iarf_lms_sync_jobs', 'iarf_lms_syllabus',
            'iarf_lms_attachments', 'iarf_lms_syllabus_contributors', 'iarf_lms_course_contributors',
            'iarf_lms_enrollment', 'iarf_lms_localizations', 'iarf_lms_course_languages',
            'iarf_lms_translation_grants', 'iarf_lms_translation_invites', 'iarf_lms_source_subtitle_revisions',
            'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_metrics', 'iarf_lms_course_staff',
            'iarf_lms_learning_audit_events', 'iarf_lms_certificate_awards', 'iarf_lms_completion_rule_sets',
            'iarf_lms_assessment_attempts', 'iarf_lms_assessment_artifacts', 'iarf_lms_assessment_rubric_scores',
            'iarf_lms_assessment_responses', 'iarf_lms_assessment_placements', 'iarf_lms_assessments',
            'iarf_lms_assessment_items', 'iarf_lms_assessment_item_options', 'iarf_lms_assessment_revisions',
            'iarf_lms_course_daily_rollups', 'iarf_lms_participant_rollups', 'iarf_lms_learner_media_progress',
            'iarf_lms_learner_item_progress', 'iarf_lms_learning_events', 'iarf_lms_learning_profiles',
        ];
        // The attendance register pair belongs to the course's tables unless a case says the site has not got them.
        if ( ! ( $faults['registers_absent'] ?? false ) ) $this->suffixes = array_merge( $this->suffixes, array( 'iarf_lms_registers', 'iarf_lms_register_marks' ) );
        foreach ( $this->suffixes as $suffix ) $this->tables[$this->prefix . $suffix] = [];
        foreach ( $this->suffixes as $index => $suffix ) {
            $table = $this->prefix . $suffix;
            $row = [ 'id' => 900000 + $index, 'foreign_sentinel' => true ];
            if ( 'iarf_lms_media_sources' === $suffix ) $row['track_id'] = 990001;
            else $row['course_id'] = 999;
            if ( 'iarf_lms_assessment_items' === $suffix ) $row['assessment_id'] = 990002;
            if ( 'iarf_lms_assessment_item_options' === $suffix ) $row['item_id'] = 990003;
            if ( in_array( $suffix, [ 'iarf_lms_assessment_artifacts', 'iarf_lms_assessment_rubric_scores', 'iarf_lms_assessment_responses' ], true ) ) $row['attempt_id'] = 990004;
            $this->tables[$table][$row['id']] = $row;
        }
    }

    private function norm( string $sql ): string { return trim( (string) preg_replace( '/\s+/', ' ', str_replace( [ "\r", "\n", "\t" ], ' ', $sql ) ) ); }
    private function sig( string $sql ): string { return hash( 'sha256', $this->norm( $sql ) ); }
    private function gap( string $kind, string $sql ): never {
        $this->unknown_operations[] = [ 'kind' => $kind, 'signature_sha256' => $this->sig( $sql ) ];
        throw new RuntimeException( 'HARNESS_GAP_' . strtoupper( $kind ) . '_' . substr( $this->sig( $sql ), 0, 12 ) );
    }
    private function event( string $kind, array $data = [] ): void { $this->operation_events[] = [ 'kind' => $kind ] + $data; }
    private function fault( string $key ): bool { return ( $this->faults[$key] ?? false ) === true; }
    private function diagnostic( $code = 1105 ): void { $this->last_error = 'Synthetic probe diagnostic.'; $this->last_diagnostic_code = $code; }

    public function suppress_errors( $suppress = true ): bool {
        $previous = $this->error_suppression;
        $this->error_suppression = (bool) $suppress;
        return $previous;
    }

    public function prepare( string $query, ...$arguments ): string {
        $this->last_error = '';
        $bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
        $index = 0;
        $prepared = preg_replace_callback( '/%([dfsi])/', function( array $match ) use ( $bindings, &$index ): string {
            if ( ! array_key_exists( $index, $bindings ) ) throw new RuntimeException( 'HARNESS_GAP_PREPARE_BINDING' );
            $value = $bindings[$index++];
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'f' === $match[1] ) return (string) (float) $value;
            if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
        if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) throw new RuntimeException( 'HARNESS_GAP_PREPARE_PLACEHOLDERS' );
        $this->event( 'prepare', [ 'binding_count' => count( $bindings ) ] );
        return $prepared;
    }

    public function get_row( string $query, $output = null ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
            $this->transaction_state_events[] = [ 'shape' => 'show_errors', 'output' => $output ];
            return null === $this->last_diagnostic_code ? [] : [ 'Code' => $this->last_diagnostic_code ];
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_courses WHERE id = (\d+) FOR UPDATE$/', $sql, $m ) ) {
            $id = (int) $m[1];
            $row = $this->tables['wp_iarf_lms_courses'][$id] ?? null;
            if ( $this->fault( 'read_course' ) ) {
                $this->diagnostic();
                $this->read_events[] = [ 'shape' => 'course_for_update', 'course_id' => $id, 'row_present' => false, 'diagnostic_present' => true ];
                return null;
            }
            $this->read_events[] = [ 'shape' => 'course_for_update', 'course_id' => $id, 'row_present' => (bool) $row, 'diagnostic_present' => false ];
            return $row ? (object) $row : null;
        }
        $this->gap( 'get_row', $sql );
    }

    public function get_results( string $query, $output = null ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( str_contains( $sql, 'FROM information_schema.TABLES' ) ) {
            preg_match_all( "/'((?:[^']|'')*)'/", $sql, $matches );
            $names = array_map( static function( $name ) { return str_replace( "''", "'", $name ); }, $matches[1] ?? array() );
            $rows = array();
            foreach ( $names as $name ) {
                $suffix = substr( $name, strlen( $this->prefix ) );
                if ( ( $this->fault( 'staff_table_absent' ) || $this->fault( 'admitted_staff_absent' ) ) && 'iarf_lms_course_staff' === $suffix ) continue;
                if ( ! in_array( $suffix, $this->suffixes, true ) ) continue;
                if ( ( $this->faults['schema_missing_table'] ?? '' ) === $name || ( $this->faults['schema_missing_table'] ?? '' ) === $suffix ) continue;
                $engines = $this->faults['schema_engines'] ?? array();
                $engine = $engines[$name] ?? $engines[$suffix] ?? 'InnoDB';
                $rows[] = (object) array( 'table_name' => $name, 'table_engine' => $engine );
            }
            if ( $this->faults['schema_duplicate_table'] ?? false ) {
                $duplicate = $rows[0] ?? null;
                if ( null !== $duplicate ) $rows[] = clone $duplicate;
            }
            if ( isset( $this->faults['schema_unexpected_table'] ) ) {
                $rows[] = (object) array( 'table_name' => (string) $this->faults['schema_unexpected_table'], 'table_engine' => 'InnoDB' );
            }
            if ( $this->fault( 'schema_read' ) ) $this->diagnostic();
            $this->admission_events[] = [ 'kind' => 'engine_batch', 'sql' => $sql, 'names' => $names, 'rows' => count( $rows ), 'diagnostic_present' => '' !== $this->last_error ];
            return $rows;
        }
        if ( preg_match( '/^SELECT id,revision_state,failure_code FROM wp_iarf_lms_course_revisions WHERE course_id = (\d+) FOR UPDATE$/', $sql, $m ) ) {
            $course_id = (int) $m[1];
            if ( $this->fault( 'read_revisions' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'revisions', 'course_id' => $course_id, 'rows' => null, 'diagnostic_present' => true ]; return null; }
            return $this->course_rows( 'wp_iarf_lms_course_revisions', $course_id, [ 'id', 'revision_state', 'failure_code' ], 'revisions' );
        }
        if ( preg_match( '/^SELECT id,job_status FROM wp_iarf_lms_sync_jobs WHERE course_id = (\d+) FOR UPDATE$/', $sql, $m ) ) {
            $course_id = (int) $m[1];
            if ( $this->fault( 'read_jobs' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'jobs', 'course_id' => $course_id, 'rows' => null, 'diagnostic_present' => true ]; return null; }
            return $this->course_rows( 'wp_iarf_lms_sync_jobs', $course_id, [ 'id', 'job_status' ], 'jobs' );
        }
        $this->gap( 'get_results', $sql );
    }

    private function course_rows( string $table, int $course_id, array $fields, string $shape ): array {
        $rows = [];
        foreach ( $this->tables[$table] as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) $rows[] = (object) array_intersect_key( $row, array_flip( $fields ) );
        $this->read_events[] = [ 'shape' => $shape, 'course_id' => $course_id, 'rows' => count( $rows ), 'diagnostic_present' => false ];
        return $rows;
    }

    public function get_var( string $query ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( 'SELECT @@session.autocommit' === $sql ) {
            if ( $this->fault( 'autocommit_read' ) ) $this->diagnostic();
            $this->transaction_state_events[] = [ 'shape' => 'autocommit', 'value' => $this->autocommit, 'diagnostic_present' => '' !== $this->last_error ];
            return $this->autocommit;
        }
        if ( "SHOW TABLES LIKE 'wp_iarf_lms_course_staff'" === $sql ) {
            if ( $this->fault( 'read_schema' ) ) {
                $this->diagnostic();
                $this->read_events[] = [ 'shape' => 'schema_course_staff', 'present' => null, 'diagnostic_present' => true ];
                return null;
            }
            $present = ! $this->fault( 'staff_table_absent' );
            $this->read_events[] = [ 'shape' => 'schema_course_staff', 'present' => $present, 'diagnostic_present' => false ];
            return $present ? 'wp_iarf_lms_course_staff' : null;
        }
		if ( preg_match( '/^SELECT library_sync_mode FROM `?wp_iarf_lms_courses`? WHERE id = (\d+) FOR UPDATE$/', $sql, $m ) ) {
			$course_id = (int) $m[1];
			if ( $this->fault( 'read_library_sync_mode_with_value_error' ) ) {
				$course = $this->tables['wp_iarf_lms_courses'][ $course_id ] ?? null;
				$mode   = is_array( $course ) && array_key_exists( 'library_sync_mode', $course ) ? $course['library_sync_mode'] : null;
				$this->diagnostic();
				$this->read_events[]                     = array(
					'shape'              => 'library_sync_mode',
					'course_id'          => $course_id,
					'value'              => $mode,
					'diagnostic_present' => true,
				);
				$GLOBALS['probe_course_update_events'][] = array(
					'kind'             => 'library_sync_mode',
					'course_id'        => $course_id,
					'transaction_open' => $this->transaction_open,
				);
				return $mode;
			}
			if ( $this->fault( 'read_library_sync_mode' ) ) {
				$this->diagnostic();
				$this->read_events[]                     = array(
					'shape'              => 'library_sync_mode',
					'course_id'          => $course_id,
					'value'              => null,
					'diagnostic_present' => true,
				);
				$GLOBALS['probe_course_update_events'][] = array(
					'kind'             => 'library_sync_mode',
					'course_id'        => $course_id,
					'transaction_open' => $this->transaction_open,
				);
				return null;
			}
			$course                                  = $this->tables['wp_iarf_lms_courses'][ $course_id ] ?? null;
			$mode                                    = is_array( $course ) && array_key_exists( 'library_sync_mode', $course ) ? $course['library_sync_mode'] : null;
			$this->read_events[]                     = array(
				'shape'              => 'library_sync_mode',
				'course_id'          => $course_id,
				'value'              => $mode,
				'diagnostic_present' => false,
			);
			$GLOBALS['probe_course_update_events'][] = array(
				'kind'             => 'library_sync_mode',
				'course_id'        => $course_id,
				'transaction_open' => $this->transaction_open,
			);
			return $mode;
		}
        if ( str_starts_with( $sql, "SELECT (CASE WHEN library_item_id > 0 AND NOT (CAST(library_sync_mode AS BINARY) <=> CAST('linked' AS BINARY)) THEN 1 ELSE 0 END)" ) ) {
            preg_match( '/FROM wp_iarf_lms_courses WHERE id = (\d+)$/', $sql, $m );
            $course_id = (int) ( $m[1] ?? 0 );
            if ( $this->fault( 'read_owned_refs' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'owned_refs', 'course_id' => $course_id, 'value' => null, 'diagnostic_present' => true ]; return null; }
            $count = 0;
            $course = $this->tables['wp_iarf_lms_courses'][$course_id] ?? [];
            if ( (int) ( $course['library_item_id'] ?? 0 ) > 0 && 'linked' !== (string) ( $course['library_sync_mode'] ?? 'owned' ) ) $count++;
            foreach ( [ 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments' ] as $table ) foreach ( $this->tables[$table] as $row ) {
                if ( (int) ( $row['course_id'] ?? 0 ) === $course_id && (int) ( $row['library_item_id'] ?? 0 ) > 0 && 'linked' !== (string) ( $row['library_sync_mode'] ?? 'owned' ) ) $count++;
            }
            $this->read_events[] = [ 'shape' => 'owned_refs', 'course_id' => $course_id, 'value' => $count, 'diagnostic_present' => false ];
            return $count;
        }
        if ( preg_match( "/^SELECT COUNT\(\*\) FROM wp_iarf_lms_syllabus WHERE course_id = (\d+) AND \(calendar_event_id > 0 OR \(zoom_mode = 'generated' AND COALESCE\(zoom_meeting_id, ''\) <> ''\)\)$/", $sql, $m ) ) {
            $course_id = (int) $m[1];
            if ( $this->fault( 'read_generated_refs' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'generated_provider_refs', 'course_id' => $course_id, 'value' => null, 'diagnostic_present' => true ]; return null; }
            $count = 0;
            foreach ( $this->tables['wp_iarf_lms_syllabus'] as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id && ( (int) ( $row['calendar_event_id'] ?? 0 ) > 0 || ( 'generated' === (string) ( $row['zoom_mode'] ?? '' ) && '' !== (string) ( $row['zoom_meeting_id'] ?? '' ) ) ) ) $count++;
            $this->read_events[] = [ 'shape' => 'generated_provider_refs', 'course_id' => $course_id, 'value' => $count, 'diagnostic_present' => false ];
            return $count;
        }
        // These cases run without the Pandrator tables; lms_pandrator_course_delete_test.php covers a course with bindings.
        if ( "SHOW TABLES LIKE 'wp_iarf_lms_pandrator_bindings'" === $sql ) return null;
        if ( preg_match( "/^SHOW TABLES LIKE '(wp_iarf_lms_registers|wp_iarf_lms_register_marks)'$/", $sql, $m ) ) return array_key_exists( $m[1], $this->tables ) ? $m[1] : null;
        if ( preg_match( '/^SHOW COLUMNS FROM `?(wp_iarf_lms_courses|wp_iarf_lms_syllabus)`? LIKE \'recording_plan\'$/', $sql ) ) {
            return 'recording_plan';
        }
        $this->gap( 'get_var', $sql );
    }

    public function get_col( string $query ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_media_tracks WHERE course_id = (\d+)$/', $sql, $m ) ) {
            $course_id = (int) $m[1];
            if ( $this->fault( 'read_tracks' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'tracks', 'course_id' => $course_id, 'values' => null, 'diagnostic_present' => true ]; return null; }
            return $this->course_values( 'wp_iarf_lms_media_tracks', $course_id, 'tracks' );
        }
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_assessment_attempts WHERE course_id = (\d+)$/', $sql, $m ) ) {
            if ( $this->fault( 'read_attempt_ids' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'attempt_ids', 'course_id' => (int) $m[1], 'values' => null, 'diagnostic_present' => true ]; return null; }
            return $this->course_values( 'wp_iarf_lms_assessment_attempts', (int) $m[1], 'attempt_ids' );
        }
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_assessments WHERE course_id = (\d+)$/', $sql, $m ) ) {
            if ( $this->fault( 'read_assessment_ids' ) ) { $this->diagnostic(); $this->read_events[] = [ 'shape' => 'assessment_ids', 'course_id' => (int) $m[1], 'values' => null, 'diagnostic_present' => true ]; return null; }
            return $this->course_values( 'wp_iarf_lms_assessments', (int) $m[1], 'assessment_ids' );
        }
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_assessment_items WHERE assessment_id IN \(([\d,]+)\)$/', $sql, $m ) ) {
            $ids = array_map( 'intval', explode( ',', $m[1] ) ); $values = [];
            foreach ( $this->tables['wp_iarf_lms_assessment_items'] as $row ) if ( in_array( (int) ( $row['assessment_id'] ?? 0 ), $ids, true ) ) $values[] = (int) $row['id'];
            $this->read_events[] = [ 'shape' => 'assessment_item_ids', 'values' => $values, 'diagnostic_present' => false ];
            return $values;
        }
        $this->gap( 'get_col', $sql );
    }

    private function course_values( string $table, int $course_id, string $shape ): array {
        $values = [];
        foreach ( $this->tables[$table] as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) $values[] = (int) $row['id'];
        $this->read_events[] = [ 'shape' => $shape, 'course_id' => $course_id, 'values' => $values, 'diagnostic_present' => false ];
        return $values;
    }

    public function insert( string $table, array $data, $format = null ) {
        $this->last_error = '';
        if ( 'wp_iarf_lms_courses' !== $table ) $this->gap( 'insert', $table );
        $this->event( 'insert_attempt', [ 'table' => 'iarf_lms_courses', 'transaction_open' => $this->transaction_open, 'configured_result' => $this->faults['insert_result'] ?? null, 'leave_insert_id' => $this->fault( 'leave_insert_id' ) ] );
        if ( $this->fault( 'insert_failure' ) ) { $this->diagnostic(); return false; }
        if ( array_key_exists( 'insert_result', $this->faults ) && false === $this->faults['insert_result'] ) return false;
        $id = $this->next_course_id++;
        if ( ! $this->fault( 'leave_insert_id' ) ) $this->insert_id = $id;
        $this->tables[$table][$id] = [ 'id' => $id ] + $data;
        $this->event( 'insert', [ 'table' => 'iarf_lms_courses', 'id' => $id, 'transaction_open' => $this->transaction_open ] );
        if ( $this->fault( 'insert_diagnostic' ) ) $this->diagnostic();
        return array_key_exists( 'insert_result', $this->faults ) ? $this->faults['insert_result'] : 1;
    }

	/**
	 * Apply a course update against the stateful fixture database.
	 *
	 * @param string $table        Table name.
	 * @param array  $data         Values to update.
	 * @param array  $where        Row selector.
	 * @param mixed  $format       Optional value formats.
	 * @param mixed  $where_format Optional selector formats.
	 * @return int|false
	 */
	public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
		$this->last_error = '';
		unset( $format, $where_format );
		if ( 'wp_iarf_lms_courses' !== $table ) {
			$this->gap( 'update', $table );
		}
		$course_id = (int) ( $where['id'] ?? 0 );
		$this->event(
			'update_attempt',
			array(
				'table'            => 'iarf_lms_courses',
				'id'               => $course_id,
				'data_keys'        => array_keys( $data ),
				'transaction_open' => $this->transaction_open,
			)
		);
		if ( $this->fault( 'update_course' ) ) {
			$this->diagnostic();
			return false;
		}
		if ( ! isset( $this->tables[ $table ][ $course_id ] ) ) {
			return 0;
		}
		foreach ( $data as $field => $value ) {
			$this->tables[ $table ][ $course_id ][ $field ] = $value;
		}
		$this->event(
			'update',
			array(
				'table'            => 'iarf_lms_courses',
				'id'               => $course_id,
				'data_keys'        => array_keys( $data ),
				'transaction_open' => $this->transaction_open,
			)
		);
		return 1;
	}

    public function delete( string $table, array $where, $where_format = null ) {
        $this->last_error = '';
        if ( ! array_key_exists( $table, $this->tables ) ) $this->gap( 'delete_table', $table );
        $suffix = substr( $table, strlen( $this->prefix ) );
        $this->event( 'delete_attempt', [ 'table' => $suffix, 'where' => $where, 'transaction_open' => $this->transaction_open ] );
        if ( ( $this->faults['delete_table'] ?? '' ) === $table ) { $this->diagnostic(); $this->control_events[] = [ 'kind' => 'delete_fault', 'table' => $suffix, 'result' => false, 'diagnostic_present' => true, 'transaction_open' => $this->transaction_open ]; return false; }
        $count = $this->delete_matching( $table, $where );
        if ( ( $this->faults['malformed_delete_result_table'] ?? '' ) === $table ) {
            $this->event( 'delete_malformed_result', [ 'adapter' => 'wpdb_delete', 'table' => $suffix, 'result' => (string) $count, 'result_type' => 'string', 'transaction_open' => $this->transaction_open ] );
            return (string) $count;
        }
        $this->event( 'delete', [ 'table' => $suffix, 'rows' => $count, 'transaction_open' => $this->transaction_open ] );
        return $count;
    }

    private function delete_matching( string $table, array $where ): int {
        $count = 0;
        foreach ( $this->tables[$table] as $id => $row ) {
            $matches = true;
            foreach ( $where as $column => $expected ) if ( (string) ( $row[$column] ?? '' ) !== (string) $expected ) { $matches = false; break; }
            if ( $matches ) { unset( $this->tables[$table][$id] ); $count++; }
        }
        return $count;
    }

    public function query( string $query ) {
        $this->last_error = '';
        $this->last_diagnostic_code = null;
        $sql = $this->norm( $query );
        if ( preg_match( '/^SAVEPOINT `?(iarf_course_lifecycle_probe_[a-f0-9]+)`?$/', $sql ) ) {
            $this->transaction_state_events[] = [ 'shape' => 'savepoint', 'transaction_open' => $this->transaction_open, 'result' => 0 ];
            return 0;
        }
        if ( preg_match( '/^RELEASE SAVEPOINT `?(iarf_course_lifecycle_probe_[a-f0-9]+)`?$/', $sql ) ) {
            if ( ! $this->transaction_open ) { $this->diagnostic( 1305 ); return false; }
            $this->transaction_state_events[] = [ 'shape' => 'release_savepoint', 'transaction_open' => $this->transaction_open, 'result' => 0 ];
            return 0;
        }
        if ( 1 === preg_match( '/^UPDATE wp_iarf_lms_courses SET updated_at = UTC_TIMESTAMP\(\) WHERE id = \d+$/', $sql ) ) return 1;
        if ( 'START TRANSACTION' === $sql ) {
            if ( $this->fault( 'start' ) ) { $this->diagnostic(); $this->control_events[] = [ 'kind' => 'start', 'result' => false, 'diagnostic_present' => true, 'transaction_open' => false ]; return false; }
            $this->snapshot = $this->tables; $this->transaction_open = true;
            $this->control_events[] = [ 'kind' => 'start', 'result' => true, 'diagnostic_present' => false, 'transaction_open' => true ];
            return 0;
        }
        if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
            if ( $this->fault( 'commit_false_after_idle' ) ) {
                $this->snapshot = null;
                $this->transaction_open = false;
                $this->control_events[] = [ 'kind' => 'commit', 'result' => false, 'diagnostic_present' => false, 'transaction_open' => false ];
                return false;
            }
            if ( $this->fault( 'commit' ) ) { $this->diagnostic(); $this->control_events[] = [ 'kind' => 'commit', 'result' => false, 'diagnostic_present' => true, 'transaction_open' => $this->transaction_open ]; return false; }
            $this->snapshot = null; $this->transaction_open = false;
            $this->control_events[] = [ 'kind' => 'commit', 'result' => true, 'diagnostic_present' => false, 'transaction_open' => false ];
            return 0;
        }
        if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
            if ( $this->fault( 'rollback' ) ) { $this->diagnostic(); $this->control_events[] = [ 'kind' => 'rollback', 'result' => false, 'diagnostic_present' => true, 'transaction_open' => $this->transaction_open ]; return false; }
            if ( $this->transaction_open && null !== $this->snapshot ) $this->tables = $this->snapshot;
            $this->snapshot = null; $this->transaction_open = false;
            $this->control_events[] = [ 'kind' => 'rollback', 'result' => true, 'diagnostic_present' => false, 'transaction_open' => false ];
            return 0;
        }
        if ( preg_match( '/^DELETE FROM (wp_iarf_lms_[a-z_]+) WHERE ([a-z_]+) IN \(([\d,]+)\)$/', $sql, $m ) ) {
            $table = $m[1]; $column = $m[2]; $ids = array_map( 'intval', explode( ',', $m[3] ) );
            if ( ! array_key_exists( $table, $this->tables ) ) $this->gap( 'delete_query_table', $sql );
            $suffix = substr( $table, strlen( $this->prefix ) );
            $this->event( 'delete_query_attempt', [ 'table' => $suffix, 'column' => $column, 'ids' => $ids, 'transaction_open' => $this->transaction_open ] );
            if ( ( $this->faults['delete_table'] ?? '' ) === $table ) { $this->diagnostic(); $this->control_events[] = [ 'kind' => 'delete_fault', 'table' => $suffix, 'result' => false, 'diagnostic_present' => true, 'transaction_open' => $this->transaction_open ]; return false; }
            $count = 0;
            foreach ( $this->tables[$table] as $id => $row ) if ( in_array( (int) ( $row[$column] ?? 0 ), $ids, true ) ) { unset( $this->tables[$table][$id] ); $count++; }
            if ( ( $this->faults['malformed_delete_query_result_table'] ?? '' ) === $table ) {
                $this->event( 'delete_query_malformed_result', [ 'adapter' => 'wpdb_query', 'table' => $suffix, 'column' => $column, 'rows' => $count, 'result' => (string) $count, 'result_type' => 'string', 'transaction_open' => $this->transaction_open ] );
                return (string) $count;
            }
            $this->event( 'delete_query', [ 'table' => $suffix, 'column' => $column, 'rows' => $count, 'transaction_open' => $this->transaction_open ] );
            return $count;
        }
        $this->gap( 'query', $sql );
    }

    public function state(): array {
        $tables = [];
        foreach ( $this->tables as $table => $rows ) { ksort( $rows ); $tables[substr( $table, strlen( $this->prefix ) )] = array_values( $rows ); }
        ksort( $tables);
        return [ 'transaction_open' => $this->transaction_open, 'tables' => $tables ];
    }
    public function operation_counts(): array {
        $counts = [ 'prepare' => 0, 'insert' => 0, 'delete_attempt' => 0, 'delete' => 0, 'delete_malformed_result' => 0, 'delete_query_attempt' => 0, 'delete_query' => 0, 'delete_query_malformed_result' => 0 ];
        foreach ( $this->operation_events as $event ) if ( array_key_exists( $event['kind'], $counts ) ) $counts[$event['kind']]++;
        $counts['reads'] = count( $this->read_events );
        $counts['admission_batches'] = count( $this->admission_events );
        $counts['transaction_state_probes'] = count( $this->transaction_state_events );
        $counts['controls'] = count( $this->control_events );
        return $counts;
    }
}

require_once $test_root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once $test_root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
require_once $test_root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';

function seed_row( IARF_Course_Lifecycle_Probe_DB $db, string $suffix, array $row ): void { $db->tables['wp_' . $suffix][(int) $row['id']] = $row; }
function course_row( int $id, array $extra = [] ): array {
    return $extra + [ 'id' => $id, 'source_language' => 'en', 'title' => 'Lifecycle probe', 'description' => '', 'type' => 'self-paced', 'status' => 'draft', 'publication_state' => 'draft', 'published_revision_id' => 0, 'library_sync_mode' => 'owned', 'library_item_id' => 0 ];
}
/**
 * Run a single draft-writer ownership-mode fixture case.
 *
 * @param string               $name             Case name.
 * @param array<string, mixed> $stored_fields    Stored course fields.
 * @param bool                 $omit_stored_mode Whether to remove the stored mode.
 * @param array<string, mixed> $request          Request fields.
 * @param array<string, mixed> $faults           Database fault configuration.
 * @return array<string, mixed>
 */
function course_writer_mode_case( string $name, array $stored_fields, bool $omit_stored_mode, array $request, array $faults = array() ): array {
	$course_id = 7401;
	$db        = new IARF_Course_Lifecycle_Probe_DB( $faults, $course_id );
	$row       = course_row( $course_id, $stored_fields );
	if ( $omit_stored_mode ) {
		unset( $row['library_sync_mode'] );
	}
	seed_row( $db, 'iarf_lms_courses', $row );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The isolated stateful fixture installs its database double.
	$GLOBALS['wpdb']                       = $db;
	$GLOBALS['probe_hooks']                = array();
	$GLOBALS['probe_course_update_events'] = array();
	$result                                = null;
	$thrown_class                          = null;
	try {
		$result = ( new IARF_LMS_Course_Draft_Write_Service() )->update_course( $course_id, array( 'expected_revision' => 8 ) + $request );
	} catch ( Throwable $error ) {
		$thrown_class = get_class( $error );
	}
	return array(
		'name'            => $name,
		'db'              => $db,
		'row'             => $db->tables['wp_iarf_lms_courses'][ $course_id ] ?? null,
		'result'          => $result,
		'thrown_class'    => $thrown_class,
		'events'          => $GLOBALS['probe_course_update_events'],
		'update_attempts' => array_values(
			array_filter(
				$db->operation_events,
				static function ( array $event ): bool {
					return 'update_attempt' === ( $event['kind'] ?? '' ); }
			)
		),
		'mode_reads'      => array_values(
			array_filter(
				$db->read_events,
				static function ( array $event ): bool {
					return 'library_sync_mode' === ( $event['shape'] ?? '' ); }
			)
		),
	);
}
function target_ownership( array $state, int $course_id ): array {
    $track_ids = array();
    $attempt_ids = array();
    $assessment_ids = array();
    $item_ids = array();
    foreach ( $state['tables']['iarf_lms_media_tracks'] ?? array() as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) $track_ids[] = (int) $row['id'];
    foreach ( $state['tables']['iarf_lms_assessment_attempts'] ?? array() as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) $attempt_ids[] = (int) $row['id'];
    foreach ( $state['tables']['iarf_lms_assessments'] ?? array() as $row ) if ( (int) ( $row['course_id'] ?? 0 ) === $course_id ) $assessment_ids[] = (int) $row['id'];
    foreach ( $state['tables']['iarf_lms_assessment_items'] ?? array() as $row ) if ( in_array( (int) ( $row['assessment_id'] ?? 0 ), $assessment_ids, true ) ) $item_ids[] = (int) $row['id'];
    return array( 'track_ids' => $track_ids, 'attempt_ids' => $attempt_ids, 'assessment_ids' => $assessment_ids, 'item_ids' => $item_ids );
}
function target_rows( array $state, int $course_id, array $ownership ): array {
    $out = [];
    foreach ( $state['tables'] as $suffix => $rows ) {
        foreach ( $rows as $row ) {
            $owned = ( 'iarf_lms_courses' === $suffix && (int) ( $row['id'] ?? 0 ) === $course_id ) || ( array_key_exists( 'course_id', $row ) && (int) $row['course_id'] === $course_id );
            if ( 'iarf_lms_media_sources' === $suffix && in_array( (int) ( $row['track_id'] ?? 0 ), $ownership['track_ids'], true ) ) $owned = true;
            if ( in_array( $suffix, array( 'iarf_lms_assessment_artifacts', 'iarf_lms_assessment_rubric_scores', 'iarf_lms_assessment_responses' ), true ) && in_array( (int) ( $row['attempt_id'] ?? 0 ), $ownership['attempt_ids'], true ) ) $owned = true;
            if ( in_array( $suffix, array( 'iarf_lms_assessment_items', 'iarf_lms_assessment_revisions' ), true ) && in_array( (int) ( $row['assessment_id'] ?? 0 ), $ownership['assessment_ids'], true ) ) $owned = true;
            if ( 'iarf_lms_assessment_item_options' === $suffix && in_array( (int) ( $row['item_id'] ?? 0 ), $ownership['item_ids'], true ) ) $owned = true;
            if ( $owned ) $out[$suffix][] = $row;
        }
    }
    ksort( $out ); return $out;
}
function foreign_rows( array $state ): array {
    $out = [];
    foreach ( $state['tables'] as $suffix => $rows ) foreach ( $rows as $row ) if ( ! empty( $row['foreign_sentinel'] ) ) $out[$suffix][] = $row;
    ksort( $out ); return $out;
}
function result_record( $result ): array {
    if ( is_wp_error( $result ) ) return [ 'kind' => 'wp_error', 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ];
    if ( is_bool( $result ) || is_int( $result ) || is_float( $result ) || is_string( $result ) || null === $result ) return [ 'kind' => 'value', 'value' => $result ];
    return [ 'kind' => get_debug_type( $result ) ];
}
function callback_tuples(): array {
    return array( 'hooks' => $GLOBALS['probe_hooks'] ?? array(), 'scheduler' => $GLOBALS['probe_scheduler'] ?? array(), 'activity_calls' => $GLOBALS['probe_activity_calls'] ?? array(), 'contributor_calls' => $GLOBALS['probe_contributor_calls'] ?? array(), 'permalink_calls' => $GLOBALS['probe_permalink_calls'] ?? array() );
}
function receipt_sha256( $value ): string {
    $encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( ! is_string( $encoded ) ) throw new RuntimeException( 'Could not serialize a fixture receipt.' );
    return hash( 'sha256', $encoded );
}
function event_counts(): array {
    return [ 'hooks' => count( $GLOBALS['probe_hooks'] ?? [] ), 'scheduler' => count( $GLOBALS['probe_scheduler'] ?? [] ), 'activity_calls' => count( $GLOBALS['probe_activity_calls'] ?? [] ), 'contributor_calls' => count( $GLOBALS['probe_contributor_calls'] ?? [] ), 'permalink_calls' => count( $GLOBALS['probe_permalink_calls'] ?? [] ) ];
}
function row_by_id( array $rows, int $id ): ?array {
    foreach ( $rows as $row ) if ( (int) ( $row['id'] ?? 0 ) === $id ) return $row;
    return null;
}

function lifecycle_case( string $name, string $kind, int $course_id, array $faults, array $options = array() ): array {
    return array_merge( array( 'name' => $name, 'kind' => $kind, 'course_id' => $course_id, 'faults' => $faults, 'expect_transaction_open' => false ), $options );
}

function seed_register_children( IARF_Course_Lifecycle_Probe_DB $db, int $course_id ): void {
    seed_row( $db, 'iarf_lms_registers', array( 'id' => 1501, 'course_id' => $course_id, 'session_id' => 77, 'title' => 'Seeded session', 'session_start' => '2030-01-10 18:00:00', 'planned_minutes' => 60, 'revision' => 1, 'taken_by' => 0, 'updated_by' => 0, 'created_at' => '2030-01-01 00:00:00', 'updated_at' => '2030-01-01 00:00:00' ) );
    seed_row( $db, 'iarf_lms_register_marks', array( 'id' => 1502, 'register_id' => 1501, 'course_id' => $course_id, 'user_id' => 1, 'present' => 1, 'minutes' => 60, 'updated_at' => '2030-01-01 00:00:00' ) );
    seed_row( $db, 'iarf_lms_register_marks', array( 'id' => 1503, 'register_id' => 1501, 'course_id' => $course_id, 'user_id' => 2, 'present' => 0, 'minutes' => 0, 'updated_at' => '2030-01-01 00:00:00' ) );
}

function seed_learning_children( IARF_Course_Lifecycle_Probe_DB $db, int $course_id ): void {
    seed_row( $db, 'iarf_lms_sync_jobs', array( 'id' => 1401, 'course_id' => $course_id, 'job_status' => 'completed' ) );
    seed_row( $db, 'iarf_lms_assessment_attempts', array( 'id' => 1402, 'course_id' => $course_id, 'attempt_status' => 'submitted' ) );
    seed_row( $db, 'iarf_lms_assessment_artifacts', array( 'id' => 1403, 'attempt_id' => 1402 ) );
    seed_row( $db, 'iarf_lms_assessment_rubric_scores', array( 'id' => 1404, 'attempt_id' => 1402 ) );
    seed_row( $db, 'iarf_lms_assessment_responses', array( 'id' => 1405, 'attempt_id' => 1402 ) );
    seed_row( $db, 'iarf_lms_assessments', array( 'id' => 1406, 'course_id' => $course_id ) );
    seed_row( $db, 'iarf_lms_assessment_items', array( 'id' => 1407, 'assessment_id' => 1406 ) );
    seed_row( $db, 'iarf_lms_assessment_item_options', array( 'id' => 1408, 'item_id' => 1407 ) );
    seed_row( $db, 'iarf_lms_assessment_revisions', array( 'id' => 1409, 'course_id' => $course_id, 'assessment_id' => 1406 ) );
    seed_row( $db, 'iarf_lms_learning_events', array( 'id' => 1410, 'course_id' => $course_id, 'event_type' => 'fixture' ) );
}

function observed_fault( array $expectation, IARF_Course_Lifecycle_Probe_DB $db ): bool {
    $kind = $expectation['kind'] ?? '';
    if ( 'read' === $kind ) {
        foreach ( $db->read_events as $event ) {
            if ( ( $event['shape'] ?? '' ) === ( $expectation['shape'] ?? '' ) && true === ( $event['diagnostic_present'] ?? false ) ) return true;
        }
        return false;
    }
    if ( 'control' === $kind ) {
        foreach ( $db->control_events as $event ) {
            if ( ( $event['kind'] ?? '' ) === ( $expectation['name'] ?? '' ) && false === ( $event['result'] ?? null ) ) return true;
        }
        return false;
    }
    if ( 'delete' === $kind ) {
        foreach ( $db->control_events as $event ) {
            if ( 'delete_fault' === ( $event['kind'] ?? '' ) && ( $event['table'] ?? '' ) === ( $expectation['table'] ?? '' ) ) return true;
        }
        return false;
    }
    if ( 'malformed_delete_result' === $kind ) {
        foreach ( $db->operation_events as $event ) {
            if ( ( $event['kind'] ?? '' ) !== ( $expectation['event_kind'] ?? '' ) ) continue;
            if ( ( $event['adapter'] ?? '' ) !== ( $expectation['adapter'] ?? '' ) || ( $event['table'] ?? '' ) !== ( $expectation['table'] ?? '' ) ) continue;
            if ( 'string' !== ( $event['result_type'] ?? '' ) || '1' !== ( $event['result'] ?? null ) || true !== ( $event['transaction_open'] ?? null ) ) continue;
            return true;
        }
        return false;
    }
    if ( 'insert' === $kind ) {
        foreach ( $db->operation_events as $event ) {
            if ( 'insert_attempt' !== ( $event['kind'] ?? '' ) ) continue;
            if ( array_key_exists( 'result', $expectation ) && $expectation['result'] !== ( $event['configured_result'] ?? null ) ) continue;
            if ( ! empty( $expectation['leave_insert_id'] ) && true !== ( $event['leave_insert_id'] ?? null ) ) continue;
            return true;
        }
        return false;
    }
    if ( 'contributor' === $kind ) return ! empty( $GLOBALS['probe_contributor_calls'] );
    return true;
}

$cases = array(
    lifecycle_case( 'healthy_create', 'create', 1001, array(), array( 'expected_value' => 1001, 'target_expectation' => 'contains_course', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 1, 'permalink_calls' => 1 ), 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'create_start_failure', 'create', 1101, array( 'start' => true ), array( 'expected_error' => array( 'code' => 'course_transaction_failed', 'status' => 503 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'fault_observation' => array( 'kind' => 'control', 'name' => 'start' ), 'no_business_reads' => true ) ),
    lifecycle_case( 'create_active_transaction_rejected', 'create', 1110, array( 'initial_transaction_open' => true ), array( 'expected_error' => array( 'code' => 'course_transaction_active', 'status' => 409, 'retryable' => false ), 'target_expectation' => 'same', 'expect_transaction_open' => true, 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'no_business_reads' => true, 'no_transaction_controls' => true ) ),
    lifecycle_case( 'create_storage_engine_rejected', 'create', 1111, array( 'schema_engines' => array( 'wp_iarf_lms_courses' => 'MyISAM' ) ), array( 'expected_error' => array( 'code' => 'course_transaction_schema_unavailable', 'status' => 503, 'retryable' => false ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'no_business_reads' => true, 'no_transaction_controls' => true ) ),
    lifecycle_case( 'create_commit_withheld', 'create', 1002, array( 'commit' => true ), array( 'expected_error' => array( 'code' => 'course_create_failed', 'status' => 503, 'reconciliation_required' => true ), 'expected_message' => 'Could not confirm the course creation.', 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 1, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'control', 'name' => 'commit' ), 'no_primary_delete' => true ) ),
    lifecycle_case( 'create_commit_false_after_idle_does_not_report_rollback_failure', 'create', 1016, array( 'commit_false_after_idle' => true ), array( 'expected_error' => array( 'code' => 'course_create_failed', 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'course_id' => 1016 ), 'expected_message' => 'Could not confirm the course creation.', 'target_expectation' => 'contains_course', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 1, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'control', 'name' => 'commit' ) ) ),
    lifecycle_case( 'create_insert_false', 'create', 1102, array( 'insert_result' => false ), array( 'expected_error' => array( 'code' => 'course_create_failed', 'status' => 500 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'insert', 'result' => false ) ) ),
    lifecycle_case( 'create_insert_malformed_result', 'create', 1103, array( 'insert_result' => '1' ), array( 'expected_error' => array( 'code' => 'course_create_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'insert', 'result' => '1' ) ) ),
    lifecycle_case( 'create_insert_id_stale', 'create', 1104, array( 'leave_insert_id' => true ), array( 'expected_error' => array( 'code' => 'course_create_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'insert', 'leave_insert_id' => true ), 'seed_stale_insert_id' => true ) ),
    lifecycle_case( 'create_relationship_error_rolls_back', 'create', 1105, array(), array( 'expected_error' => array( 'code' => 'relationship_save_failed', 'status' => 422 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 1, 'permalink_calls' => 1 ), 'fault_observation' => array( 'kind' => 'contributor' ), 'contributor_error' => true, 'no_primary_delete' => true ) ),
    lifecycle_case( 'healthy_delete_learning_absent', 'delete', 303, array( 'staff_table_absent' => true ), array( 'expected_value' => true, 'target_expectation' => 'empty', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 0, 'activity_calls' => 1, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'activity' => false, 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'healthy_delete_media_source', 'delete', 302, array(), array( 'expected_value' => true, 'target_expectation' => 'empty', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 0, 'activity_calls' => 1, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'source_seeded' => true, 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'healthy_delete_learning_children', 'delete', 404, array(), array( 'expected_value' => true, 'target_expectation' => 'empty', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 2, 'activity_calls' => 1, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'activity' => true, 'learning_children' => true, 'check_finished_job_schedule' => true, 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'healthy_delete_register_children', 'delete', 405, array(), array( 'expected_value' => true, 'target_expectation' => 'empty', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 0, 'activity_calls' => 1, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'activity' => false, 'register_children' => true, 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'healthy_delete_registers_absent', 'delete', 406, array( 'registers_absent' => true ), array( 'expected_value' => true, 'target_expectation' => 'empty', 'expected_callbacks' => array( 'hooks' => 1, 'scheduler' => 0, 'activity_calls' => 1, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'activity' => false, 'check_hook_after_commit' => true ) ),
    lifecycle_case( 'candidate_guard_healthy', 'delete', 505, array(), array( 'expected_error' => array( 'code' => 'course_publication_active', 'status' => 409 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'candidate' => true ) ),
    lifecycle_case( 'candidate_read_diagnostic', 'delete', 505, array( 'read_revisions' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'candidate' => true, 'fault_observation' => array( 'kind' => 'read', 'shape' => 'revisions' ) ) ),
    lifecycle_case( 'queued_job_guard_healthy', 'delete', 606, array(), array( 'expected_error' => array( 'code' => 'course_publication_active', 'status' => 409 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'queued_job' => true ) ),
    lifecycle_case( 'queued_job_read_diagnostic', 'delete', 606, array( 'read_jobs' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'queued_job' => true, 'fault_observation' => array( 'kind' => 'read', 'shape' => 'jobs' ) ) ),
    lifecycle_case( 'owned_reference_guard_healthy', 'delete', 707, array(), array( 'expected_error' => array( 'code' => 'course_external_cleanup_required', 'status' => 409 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'owned_ref' => true ) ),
    lifecycle_case( 'owned_reference_read_diagnostic', 'delete', 707, array( 'read_owned_refs' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'owned_ref' => true, 'fault_observation' => array( 'kind' => 'read', 'shape' => 'owned_refs' ) ) ),
    lifecycle_case( 'generated_reference_read_diagnostic', 'delete', 708, array( 'read_generated_refs' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'fault_observation' => array( 'kind' => 'read', 'shape' => 'generated_provider_refs' ) ) ),
    lifecycle_case( 'track_id_read_diagnostic_retains_source', 'delete', 808, array( 'read_tracks' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'source_seeded' => true, 'fault_observation' => array( 'kind' => 'read', 'shape' => 'tracks' ) ) ),
    lifecycle_case( 'start_failure_prevents_later_delete', 'delete', 909, array( 'start' => true, 'delete_table' => 'wp_iarf_lms_learning_audit_events' ), array( 'expected_error' => array( 'code' => 'course_transaction_failed', 'status' => 503 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'source_seeded' => true, 'fault_observation' => array( 'kind' => 'control', 'name' => 'start' ), 'no_business_reads' => true, 'no_deletes' => true ) ),
    lifecycle_case( 'delete_connection_state_rejected_with_course_id', 'delete', 1015, array( 'autocommit' => 0 ), array( 'expected_error' => array( 'code' => 'course_transaction_state_unknown', 'status' => 503, 'retryable' => false, 'course_id' => 1015 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'no_business_reads' => true, 'no_transaction_controls' => true ) ),
    lifecycle_case( 'primary_row_read_diagnostic', 'delete', 1005, array( 'read_course' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'fault_observation' => array( 'kind' => 'read', 'shape' => 'course_for_update' ) ) ),
    lifecycle_case( 'schema_read_diagnostic', 'delete', 1006, array( 'read_schema' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'fault_observation' => array( 'kind' => 'read', 'shape' => 'schema_course_staff' ) ) ),
    lifecycle_case( 'schema_admission_mismatch_rolls_back', 'delete', 1014, array( 'admitted_staff_absent' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'no_learning_writes' => true, 'require_rollback' => true ) ),
    lifecycle_case( 'assessment_id_read_diagnostic', 'delete', 1007, array( 'read_assessment_ids' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'learning_children' => true, 'fault_observation' => array( 'kind' => 'read', 'shape' => 'assessment_ids' ) ) ),
    lifecycle_case( 'checked_delete_failure_rolls_back', 'delete', 1008, array( 'delete_table' => 'wp_iarf_lms_learning_audit_events' ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'learning_children' => true, 'fault_observation' => array( 'kind' => 'delete', 'table' => 'iarf_lms_learning_audit_events' ) ) ),
    lifecycle_case( 'delete_string_result_rejected', 'delete', 1012, array( 'malformed_delete_result_table' => 'wp_iarf_lms_learning_events' ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'learning_children' => true, 'fault_observation' => array( 'kind' => 'malformed_delete_result', 'event_kind' => 'delete_malformed_result', 'adapter' => 'wpdb_delete', 'table' => 'iarf_lms_learning_events' ), 'require_rollback' => true ) ),
    lifecycle_case( 'delete_query_string_result_rejected', 'delete', 1013, array( 'malformed_delete_query_result_table' => 'wp_iarf_lms_assessment_artifacts' ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'learning_children' => true, 'fault_observation' => array( 'kind' => 'malformed_delete_result', 'event_kind' => 'delete_query_malformed_result', 'adapter' => 'wpdb_query', 'table' => 'iarf_lms_assessment_artifacts' ), 'require_rollback' => true ) ),
    lifecycle_case( 'checked_commit_failure_rolls_back', 'delete', 1009, array( 'commit' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'fault_observation' => array( 'kind' => 'control', 'name' => 'commit' ) ) ),
    lifecycle_case( 'checked_rollback_failure_is_reported', 'delete', 1010, array( 'delete_table' => 'wp_iarf_lms_learning_audit_events', 'rollback' => true ), array( 'expected_error' => array( 'code' => 'course_delete_failed', 'status' => 503, 'reconciliation_required' => true, 'rollback_failed' => true ), 'target_expectation' => 'changed_after_failed_rollback', 'expect_transaction_open' => true, 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ), 'learning_children' => true, 'fault_observation' => array( 'kind' => 'control', 'name' => 'rollback' ) ) ),
    lifecycle_case( 'missing_course_404', 'delete', 1011, array(), array( 'seed_course' => false, 'expected_error' => array( 'code' => 'not_found', 'status' => 404 ), 'target_expectation' => 'same', 'expected_callbacks' => array( 'hooks' => 0, 'scheduler' => 0, 'activity_calls' => 0, 'contributor_calls' => 0, 'permalink_calls' => 0 ) ) ),
);

$test_case = getenv( 'TEST_CASE' );
if ( false !== $test_case && '' !== $test_case ) {
    $cases = array_values( array_filter( $cases, static function( $case ) use ( $test_case ): bool { return $case['name'] === $test_case; } ) );
    if ( ! $cases ) {
        fwrite( STDERR, "Unknown TEST_CASE selector.\n" );
        exit( 2 );
    }
}

$service = new IARF_Course_Service();
$case_reports = array();
$all_passed = true;
foreach ( $cases as $case ) {
    $GLOBALS['probe_hooks'] = array();
    $GLOBALS['probe_scheduler'] = array();
    $GLOBALS['probe_activity_calls'] = array();
    $GLOBALS['probe_contributor_calls'] = array();
    $GLOBALS['probe_permalink_calls'] = array();
    $GLOBALS['probe_activity_markers'] = array();
    $GLOBALS['probe_contributor_error'] = ! empty( $case['contributor_error'] ) ? new WP_Error( 'relationship_save_failed', 'The contributor relationship save failed.', array( 'status' => 422 ) ) : null;

    $db = new IARF_Course_Lifecycle_Probe_DB( $case['faults'], $case['course_id'] );
    if ( ! empty( $case['seed_stale_insert_id'] ) ) $db->insert_id = 8777;
    $GLOBALS['wpdb'] = $db;
    $course_id = $case['course_id'];
    if ( 'create' !== $case['kind'] && ( $case['seed_course'] ?? true ) ) {
        seed_row( $db, 'iarf_lms_courses', course_row( $course_id, ! empty( $case['owned_ref'] ) ? array( 'library_item_id' => 444 ) : array() ) );
    }
    if ( 'delete' === $case['kind'] ) $GLOBALS['probe_activity_markers'][ $course_id ] = (bool) ( $case['activity'] ?? false );
    if ( ! empty( $case['candidate'] ) ) seed_row( $db, 'iarf_lms_course_revisions', array( 'id' => 1505, 'course_id' => $course_id, 'revision_state' => 'candidate', 'failure_code' => '' ) );
    if ( ! empty( $case['queued_job'] ) ) seed_row( $db, 'iarf_lms_sync_jobs', array( 'id' => 1606, 'course_id' => $course_id, 'job_status' => 'queued' ) );
    if ( ! empty( $case['owned_ref'] ) ) seed_row( $db, 'iarf_lms_syllabus', array( 'id' => 1707, 'course_id' => $course_id, 'library_item_id' => 444, 'library_sync_mode' => 'owned', 'calendar_event_id' => 0, 'zoom_mode' => 'none', 'zoom_meeting_id' => '' ) );
    if ( ! empty( $case['source_seeded'] ) ) {
        seed_row( $db, 'iarf_lms_media_tracks', array( 'id' => 1808, 'course_id' => $course_id, 'entity_type' => 'course', 'entity_id' => $course_id ) );
        seed_row( $db, 'iarf_lms_media_sources', array( 'id' => 1809, 'track_id' => 1808, 'source_value' => 'inert-fixture' ) );
    }
    if ( ! empty( $case['learning_children'] ) ) seed_learning_children( $db, $course_id );
    if ( ! empty( $case['register_children'] ) ) seed_register_children( $db, $course_id );

    $before_state = $db->state();
    $target_ownership = target_ownership( $before_state, $course_id );
    $before_target = target_rows( $before_state, $course_id, $target_ownership );
    $before_foreign = foreign_rows( $before_state );
    $result = null;
    $thrown_class = null;
    try {
        if ( 'create' === $case['kind'] ) {
            $result = $service->create_course( array( 'title' => 'Lifecycle probe', 'contributors' => array(), 'organisers' => array(), 'source_language' => 'en', 'type' => 'self-paced', 'status' => 'draft' ) );
            if ( is_int( $result ) ) $course_id = $result;
        } else {
            $result = $service->delete_course( $course_id );
        }
    } catch ( Throwable $error ) {
        $thrown_class = get_class( $error );
    }
    $after_state = $db->state();
	$after_target = target_rows( $after_state, $course_id, $target_ownership );
    $after_foreign = foreign_rows( $after_state );
    $record = result_record( $result );
    $callbacks = event_counts();
    $callback_receipt = callback_tuples();
    $operation_counts = $db->operation_counts();
    $case_failures = array();
    // A register case proves nothing unless its rows were there to delete.
    if ( ! empty( $case['register_children'] ) && ( empty( $before_target['iarf_lms_registers'] ) || empty( $before_target['iarf_lms_register_marks'] ) ) ) $case_failures[] = 'register_rows_not_seeded';
    $expect_error = $case['expected_error'] ?? null;

    if ( null !== $thrown_class ) $case_failures[] = 'unexpected_throwable:' . $thrown_class;
    if ( null !== $expect_error ) {
        if ( ! is_wp_error( $result ) || $expect_error['code'] !== $result->get_error_code() ) $case_failures[] = 'expected_error_code';
        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            foreach ( array( 'status', 'retryable', 'reconciliation_required', 'rollback_failed', 'course_id' ) as $key ) {
                if ( array_key_exists( $key, $expect_error ) && ( ! is_array( $data ) || $expect_error[ $key ] !== ( $data[ $key ] ?? null ) ) ) $case_failures[] = 'expected_error_data:' . $key;
            }
        }
    }
    if ( array_key_exists( 'expected_value', $case ) && $case['expected_value'] !== $result ) $case_failures[] = 'expected_value';
    if ( isset( $case['expected_message'] ) && ( ! is_wp_error( $result ) || $case['expected_message'] !== $result->get_error_message() ) ) $case_failures[] = 'expected_error_message';
    if ( $case['expected_callbacks'] !== $callbacks ) $case_failures[] = 'callback_counts';

    $target_expectation = $case['target_expectation'] ?? 'same';
    if ( 'same' === $target_expectation && $before_target !== $after_target ) $case_failures[] = 'target_rows_not_retained';
    if ( 'empty' === $target_expectation && array() !== $after_target ) $case_failures[] = 'target_rows_not_deleted';
    if ( 'contains_course' === $target_expectation && empty( $after_target['iarf_lms_courses'] ) ) $case_failures[] = 'created_course_missing';
    if ( 'changed_after_failed_rollback' === $target_expectation && $before_target === $after_target ) $case_failures[] = 'rollback_fault_not_observable';
    if ( ( empty( $case['faults']['registers_absent'] ) ? 37 : 35 ) !== array_sum( array_map( 'count', $before_foreign ) ) || $before_foreign !== $after_foreign ) $case_failures[] = 'foreign_sentinels_changed';
    if ( ! empty( $case['no_business_reads'] ) && $db->read_events ) $case_failures[] = 'business_read_after_start_failure';
    if ( ! empty( $case['no_transaction_controls'] ) && $db->control_events ) $case_failures[] = 'unexpected_transaction_control';
    if ( ! empty( $case['no_deletes'] ) && array_filter( $db->operation_events, static function( $event ): bool { return in_array( $event['kind'] ?? '', array( 'delete_attempt', 'delete_query_attempt' ), true ); } ) ) $case_failures[] = 'delete_attempt_after_start_failure';
    if ( ! empty( $case['no_learning_writes'] ) && array_filter( $db->operation_events, static function( $event ): bool { return in_array( $event['table'] ?? '', array( 'iarf_lms_assessment_artifacts', 'iarf_lms_assessment_rubric_scores', 'iarf_lms_assessment_responses', 'iarf_lms_assessment_item_options', 'iarf_lms_assessment_items', 'iarf_lms_assessment_revisions', 'iarf_lms_learning_audit_events', 'iarf_lms_certificate_awards', 'iarf_lms_completion_rule_sets', 'iarf_lms_assessment_attempts', 'iarf_lms_assessment_placements', 'iarf_lms_assessments', 'iarf_lms_course_daily_rollups', 'iarf_lms_participant_rollups', 'iarf_lms_learner_media_progress', 'iarf_lms_learner_item_progress', 'iarf_lms_learning_events', 'iarf_lms_learning_profiles', 'iarf_lms_course_staff' ), true ); } ) ) $case_failures[] = 'learning_write_before_schema_consistency_check';
    if ( ! empty( $case['no_primary_delete'] ) && array_filter( $db->operation_events, static function( $event ): bool { return 'delete_attempt' === ( $event['kind'] ?? '' ) && 'iarf_lms_courses' === ( $event['table'] ?? '' ); } ) ) $case_failures[] = 'primary_delete_compensation_attempted';
    if ( ! empty( $case['fault_observation'] ) && ! observed_fault( $case['fault_observation'], $db ) ) $case_failures[] = 'fault_not_observed';
    if ( ! empty( $case['require_rollback'] ) ) {
        $rollback_observed = false;
        foreach ( $db->control_events as $event ) if ( 'rollback' === ( $event['kind'] ?? '' ) && true === ( $event['result'] ?? null ) && empty( $event['diagnostic_present'] ) && false === ( $event['transaction_open'] ?? null ) ) $rollback_observed = true;
        if ( ! $rollback_observed ) $case_failures[] = 'rollback_not_observed';
    }
    if ( ! empty( $case['check_finished_job_schedule'] ) ) {
        $scheduled = $GLOBALS['probe_scheduler'] ?? array();
        $action = $scheduled[0] ?? array();
        $cron = $scheduled[1] ?? array();
        if ( 'iarf_lms_process_sync_job' !== ( $action['hook'] ?? '' ) || 'iarf-lms-publication' !== ( $action['group'] ?? '' ) || array( 'job_id' => 1401 ) !== ( $action['args'] ?? null ) || false !== ( $action['transaction_open'] ?? null ) ) $case_failures[] = 'finished_job_action_schedule';
        if ( 'iarf_lms_process_sync_job' !== ( $cron['hook'] ?? '' ) || array( 'job_id' => 1401 ) !== ( $cron['args'] ?? null ) || false !== ( $cron['transaction_open'] ?? null ) ) $case_failures[] = 'finished_job_cron_clear';
    }
    if ( ! empty( $case['check_hook_after_commit'] ) || 'delete' === $case['kind'] && 'empty' === $target_expectation ) {
        foreach ( $GLOBALS['probe_hooks'] ?? array() as $hook ) if ( false !== ( $hook['transaction_open'] ?? null ) ) $case_failures[] = 'hook_ran_before_commit';
        foreach ( $GLOBALS['probe_activity_calls'] ?? array() as $activity ) if ( false !== ( $activity['transaction_open'] ?? null ) ) $case_failures[] = 'activity_ran_before_commit';
        foreach ( $GLOBALS['probe_scheduler'] ?? array() as $scheduled ) if ( false !== ( $scheduled['transaction_open'] ?? null ) ) $case_failures[] = 'scheduler_ran_before_commit';
    }
    if ( is_wp_error( $result ) && 'course_delete_failed' === $result->get_error_code() ) {
        $error_data = $result->get_error_data();
        if ( 'Could not safely confirm the course deletion.' !== $result->get_error_message() ) $case_failures[] = 'unsafe_delete_error_copy';
        if ( ! is_array( $error_data ) || false !== ( $error_data['retryable'] ?? null ) || true !== ( $error_data['reconciliation_required'] ?? null ) || ( $course_id > 0 && $course_id !== ( $error_data['course_id'] ?? null ) ) ) $case_failures[] = 'missing_delete_reconciliation_context';
        if ( is_array( $error_data ) && array_key_exists( 'primary_deleted', $error_data ) ) $case_failures[] = 'unsupported_primary_deleted_claim';
    }
    if ( ! empty( $db->unknown_operations ) ) $case_failures[] = 'harness_gap';
    if ( $db->transaction_open !== (bool) $case['expect_transaction_open'] ) $case_failures[] = 'transaction_open_state';

    $case_reports[] = array(
        'name' => $case['name'],
        'status' => $case_failures ? 'failed' : 'passed',
        'failures' => $case_failures,
        'result' => $record,
        'target_row_count' => array( 'before' => array_sum( array_map( 'count', $before_target ) ), 'after' => array_sum( array_map( 'count', $after_target ) ) ),
        'foreign_sentinel_count' => array_sum( array_map( 'count', $after_foreign ) ),
        'foreign_sentinels_unchanged' => $before_foreign === $after_foreign,
        'callbacks' => $callbacks,
        'callback_tuples' => $callback_receipt,
        'operation_counts' => $operation_counts,
        'malformed_result_faults' => array_values( array_filter( $db->operation_events, static function( $event ): bool { return in_array( $event['kind'] ?? '', array( 'delete_malformed_result', 'delete_query_malformed_result' ), true ); } ) ),
        'receipt_hashes' => array(
            'before_tables_sha256' => receipt_sha256( $before_state['tables'] ),
            'after_tables_sha256' => receipt_sha256( $after_state['tables'] ),
            'before_target_rows_sha256' => receipt_sha256( $before_target ),
            'after_target_rows_sha256' => receipt_sha256( $after_target ),
            'before_foreign_sentinels_sha256' => receipt_sha256( $before_foreign ),
            'after_foreign_sentinels_sha256' => receipt_sha256( $after_foreign ),
            'exact_result_sha256' => receipt_sha256( $record ),
            'callback_tuples_sha256' => receipt_sha256( $callback_receipt ),
            'operation_counts_sha256' => receipt_sha256( $operation_counts ),
        ),
        'read_shapes' => array_values( array_map( static function( $event ): string { return (string) ( $event['shape'] ?? 'unknown' ) . ( ! empty( $event['diagnostic_present'] ) ? ':diagnostic' : '' ); }, $db->read_events ) ),
        'controls' => array_values( array_map( static function( $event ): array { return array( 'kind' => $event['kind'] ?? '', 'ok' => false !== ( $event['result'] ?? false ), 'diagnostic' => ! empty( $event['diagnostic_present'] ), 'transaction_open' => $event['transaction_open'] ?? null ); }, $db->control_events ) ),
        'delete_attempts' => count( array_filter( $db->operation_events, static function( $event ): bool { return in_array( $event['kind'] ?? '', array( 'delete_attempt', 'delete_query_attempt' ), true ); } ) ),
        'transaction_open' => $db->transaction_open,
    );
}

$course_mode_failures = array();
$course_mode_checks   = array();
$course_mode_cases    = array();
$check_course_mode    = static function ( string $case_name, bool $condition, string $message ) use ( &$course_mode_failures, &$course_mode_checks ): void {
	$course_mode_checks[] = array(
		'case'   => $case_name,
		'check'  => $message,
		'passed' => $condition,
	);
	if ( ! $condition ) {
		$course_mode_failures[] = $case_name . ':' . $message;
	}
};

$unknown_course_modes = array(
	array( 'absent', array(), true, null ),
	array( 'null', array( 'library_sync_mode' => null ), false, null ),
	array( 'empty', array( 'library_sync_mode' => '' ), false, '' ),
	array( 'junk', array( 'library_sync_mode' => 'invalid-current-mode' ), false, 'invalid-current-mode' ),
	array( 'non_string', array( 'library_sync_mode' => 7 ), false, null ),
);
foreach ( $unknown_course_modes as [ $case_name, $stored_fields, $omit_mode, $raw_mode ] ) {
	$case            = course_writer_mode_case( 'unknown_' . $case_name, $stored_fields, $omit_mode, array( 'title' => 'Should not write' ) );
	$mode_error      = $case['result'];
	$error_is_finite = is_wp_error( $mode_error )
		&& 'library_sync_mode_unavailable' === $mode_error->get_error_code()
		&& 503 === ( $mode_error->get_error_data()['status'] ?? null )
		&& 'Stored Library ownership mode is unavailable.' === $mode_error->get_error_message();
	if ( is_string( $raw_mode ) && '' !== $raw_mode ) {
		$mode_is_exposed = false;
		$mode_error_data = (array) $mode_error->get_error_data();
		array_walk_recursive(
			$mode_error_data,
			static function ( $value, $key ) use ( $raw_mode, &$mode_is_exposed ): void {
				if ( ( is_string( $key ) && str_contains( $key, $raw_mode ) ) || ( is_string( $value ) && str_contains( $value, $raw_mode ) ) ) {
					$mode_is_exposed = true;
				}
			}
		);
		$error_is_finite = $error_is_finite && ! str_contains( $mode_error->get_error_message(), $raw_mode ) && ! $mode_is_exposed;
	}
	$event_kinds                 = array_column( $case['events'], 'kind' );
	$mode_position               = array_search( 'library_sync_mode', $event_kinds, true );
	$revision_position           = array_search( 'expected_revision', $event_kinds, true );
	$course_mode_checks_for_case = array(
		array( 'finite_503', $error_is_finite ),
		array( 'revision_admitted_before_locked_mode_read', false !== $revision_position && false !== $mode_position && $revision_position < $mode_position && true === ( $case['events'][ $mode_position ]['transaction_open'] ?? false ) ),
		array( 'no_primary_dml', array() === $case['update_attempts'] ),
		array( 'rolled_back', ! $case['db']->transaction_open ),
		array( 'one_locked_mode_read', 1 === count( $case['mode_reads'] ) ),
	);
	foreach ( $course_mode_checks_for_case as [ $check, $passed ] ) {
		$check_course_mode( $case['name'], $passed, $check );
	}
	$course_mode_cases[] = array(
		'name'             => $case['name'],
		'error'            => 'library_sync_mode_unavailable',
		'update_attempts'  => count( $case['update_attempts'] ),
		'mode_reads'       => count( $case['mode_reads'] ),
		'transaction_open' => $case['db']->transaction_open,
	);
}

$read_failure = course_writer_mode_case( 'read_failure', array( 'library_sync_mode' => 'owned' ), false, array( 'title' => 'Should not write' ), array( 'read_library_sync_mode' => true ) );
$check_course_mode( $read_failure['name'], is_wp_error( $read_failure['result'] ) && 'library_sync_mode_unavailable' === $read_failure['result']->get_error_code() && 503 === ( $read_failure['result']->get_error_data()['status'] ?? null ), 'failed_locked_read_returns_unavailable' );
$check_course_mode( $read_failure['name'], array() === $read_failure['update_attempts'] && ! $read_failure['db']->transaction_open, 'failed_locked_read_rolls_back_before_dml' );
$course_mode_cases[] = array(
	'name'             => $read_failure['name'],
	'error'            => is_wp_error( $read_failure['result'] ) ? $read_failure['result']->get_error_code() : null,
	'update_attempts'  => count( $read_failure['update_attempts'] ),
	'mode_reads'       => count( $read_failure['mode_reads'] ),
	'transaction_open' => $read_failure['db']->transaction_open,
);

$diagnostic_with_mode = course_writer_mode_case( 'diagnostic_with_valid_mode', array( 'library_sync_mode' => 'owned' ), false, array( 'title' => 'Should not write' ), array( 'read_library_sync_mode_with_value_error' => true ) );
$diagnostic_mode_read = $diagnostic_with_mode['mode_reads'][0] ?? array();
$check_course_mode( $diagnostic_with_mode['name'], is_wp_error( $diagnostic_with_mode['result'] ) && 'library_sync_mode_unavailable' === $diagnostic_with_mode['result']->get_error_code() && 503 === ( $diagnostic_with_mode['result']->get_error_data()['status'] ?? null ), 'sql_error_overrides_valid_returned_mode' );
$diagnostic_mode_is_owned    = 'owned' === ( $diagnostic_mode_read['value'] ?? null );
$diagnostic_error_is_present = true === ( $diagnostic_mode_read['diagnostic_present'] ?? false );
$check_course_mode( $diagnostic_with_mode['name'], $diagnostic_mode_is_owned && $diagnostic_error_is_present, 'fake_returns_valid_mode_with_sql_error' );
$check_course_mode( $diagnostic_with_mode['name'], array() === $diagnostic_with_mode['update_attempts'] && ! $diagnostic_with_mode['db']->transaction_open, 'sql_error_rolls_back_before_dml' );
$course_mode_cases[] = array(
	'name'               => $diagnostic_with_mode['name'],
	'error'              => is_wp_error( $diagnostic_with_mode['result'] ) ? $diagnostic_with_mode['result']->get_error_code() : null,
	'returned_mode'      => $diagnostic_mode_read['value'] ?? null,
	'diagnostic_present' => ! empty( $diagnostic_mode_read['diagnostic_present'] ),
	'update_attempts'    => count( $diagnostic_with_mode['update_attempts'] ),
	'mode_reads'         => count( $diagnostic_with_mode['mode_reads'] ),
	'transaction_open'   => $diagnostic_with_mode['db']->transaction_open,
);

$exact_mode_edit = course_writer_mode_case(
	'exact_mode_edit',
	array( 'library_sync_mode' => 'linked' ),
	false,
	array(
		'title'             => 'Updated title',
		'library_sync_mode' => 'linked',
	)
);
$check_course_mode( $exact_mode_edit['name'], true === $exact_mode_edit['result'] && 'Updated title' === ( $exact_mode_edit['row']['title'] ?? null ) && 'linked' === ( $exact_mode_edit['row']['library_sync_mode'] ?? null ), 'exact_linked_mode_edit_succeeds' );
$mode_echo_has_expected_dml = 1 === count( $exact_mode_edit['update_attempts'] ) && array( 'title' ) === ( $exact_mode_edit['update_attempts'][0]['data_keys'] ?? null );
$check_course_mode( $exact_mode_edit['name'], $mode_echo_has_expected_dml, 'mode_echo_is_removed_from_edit_dml' );
$check_course_mode( $exact_mode_edit['name'], array( 'expected_revision', 'library_sync_mode', 'mark_stale', 'advance_revision' ) === array_column( $exact_mode_edit['events'], 'kind' ) && ! $exact_mode_edit['db']->transaction_open, 'content_edit_keeps_existing_revision_lifecycle' );
$course_mode_cases[] = array(
	'name'             => $exact_mode_edit['name'],
	'error'            => null,
	'update_attempts'  => count( $exact_mode_edit['update_attempts'] ),
	'mode_reads'       => count( $exact_mode_edit['mode_reads'] ),
	'transaction_open' => $exact_mode_edit['db']->transaction_open,
);

$mode_echo = course_writer_mode_case( 'mode_echo', array( 'library_sync_mode' => 'owned' ), false, array( 'library_sync_mode' => 'owned' ) );
$check_course_mode( $mode_echo['name'], true === $mode_echo['result'] && array() === $mode_echo['update_attempts'], 'same_mode_echo_succeeds_without_course_dml' );
$check_course_mode( $mode_echo['name'], array( 'expected_revision', 'library_sync_mode' ) === array_column( $mode_echo['events'], 'kind' ) && ! $mode_echo['db']->transaction_open, 'same_mode_echo_does_not_stale_or_advance_revision' );
$course_mode_cases[] = array(
	'name'             => $mode_echo['name'],
	'error'            => null,
	'update_attempts'  => count( $mode_echo['update_attempts'] ),
	'mode_reads'       => count( $mode_echo['mode_reads'] ),
	'transaction_open' => $mode_echo['db']->transaction_open,
);

$mode_change = course_writer_mode_case( 'mode_change', array( 'library_sync_mode' => 'owned' ), false, array( 'library_sync_mode' => 'linked' ) );
$check_course_mode( $mode_change['name'], is_wp_error( $mode_change['result'] ) && 'library_sync_mode_immutable' === $mode_change['result']->get_error_code() && 409 === ( $mode_change['result']->get_error_data()['status'] ?? null ) && 'owned' === ( $mode_change['result']->get_error_data()['current_mode'] ?? null ) && 'linked' === ( $mode_change['result']->get_error_data()['requested_mode'] ?? null ), 'ownership_change_keeps_existing_409' );
$check_course_mode( $mode_change['name'], array() === $mode_change['update_attempts'] && ! $mode_change['db']->transaction_open, 'ownership_change_rolls_back_before_dml' );
$course_mode_cases[] = array(
	'name'             => $mode_change['name'],
	'error'            => is_wp_error( $mode_change['result'] ) ? $mode_change['result']->get_error_code() : null,
	'update_attempts'  => count( $mode_change['update_attempts'] ),
	'mode_reads'       => count( $mode_change['mode_reads'] ),
	'transaction_open' => $mode_change['db']->transaction_open,
);

$explicit_null = course_writer_mode_case( 'explicit_null', array( 'library_sync_mode' => 'owned' ), false, array( 'library_sync_mode' => null ) );
$check_course_mode( $explicit_null['name'], is_wp_error( $explicit_null['result'] ) && 'invalid_library_sync_mode' === $explicit_null['result']->get_error_code() && 400 === ( $explicit_null['result']->get_error_data()['status'] ?? null ), 'explicit_null_request_keeps_existing_400' );
$check_course_mode( $explicit_null['name'], array() === $explicit_null['db']->control_events && array() === $explicit_null['mode_reads'] && array() === $explicit_null['update_attempts'], 'invalid_request_stops_before_transaction_or_dml' );
$course_mode_cases[] = array(
	'name'             => $explicit_null['name'],
	'error'            => is_wp_error( $explicit_null['result'] ) ? $explicit_null['result']->get_error_code() : null,
	'update_attempts'  => count( $explicit_null['update_attempts'] ),
	'mode_reads'       => count( $explicit_null['mode_reads'] ),
	'transaction_open' => $explicit_null['db']->transaction_open,
);

$course_mode_passed = array() === $course_mode_failures;
$all_passed         = ! empty( $case_reports ) && ! array_filter(
	$case_reports,
	static function ( $case_report ): bool {
		return 'failed' === $case_report['status'];
	}
) && $course_mode_passed;
$report             = array(
	'status'                              => $all_passed ? 'passed' : 'failed',
	'scope'                               => 'CourseService create/delete and bounded draft-course mode writes against a stateful in-memory wpdb double; no native database/provider claim.',
	'root'                                => $test_root,
	'runtime'                             => array(
		'php'  => PHP_VERSION,
		'sapi' => PHP_SAPI,
	),
	'preserved_characterization_receipts' => array(
		'original_nine_call_script_sha256'  => 'e43ea2d93493c1df8439fe2bf197df1326a54085f00d7cd5bf856986f856ecf4',
		'original_nine_call_summary_sha256' => '6914d4dd9781b77b3b2ec0c14cde4a2867ad1e576bcefbb8f7097632d5d82f57',
		'six_call_followup_script_sha256'   => '57c260189333d995e069fe2cbc8d5584f5da67be541ba9e01be82c98246dc9e9',
		'six_call_followup_summary_sha256'  => 'fda6480741bdc521828efde86e07c455eefa814284cc82af97585bd0d5d5826a',
	),
	'case_count'                          => count( $case_reports ),
	'cases'                               => $case_reports,
	'course_writer_mode_contract'         => array(
		'status'   => $course_mode_passed ? 'passed' : 'failed',
		'checks'   => $course_mode_checks,
		'cases'    => $course_mode_cases,
		'failures' => $course_mode_failures,
	),
);
if ( ! $all_passed ) $report['partial_receipt'] = array_values( array_filter( $case_reports, static function( $case ): bool { return 'failed' === $case['status']; } ) );
echo json_encode( $report, JSON_UNESCAPED_SLASHES ) . "\n";
if ( ! $all_passed ) exit( 1 );
