<?php
/**
 * My Progress for a rule-controlled course must report rule progress.
 *
 * A pass/fail course completed by its rules (a passed quiz, no sessions
 * marked) used to report "Completed" beside "0%, 0 of 4 sessions": the
 * overall percent was the session share. Now the percent follows the rules
 * (100 when completed, otherwise the share of satisfied rule conditions),
 * the summary states its `progress_basis`, and rule-controlled summaries
 * carry `rules_met`/`rules_total`. Session counts stay as their own fields,
 * and a sessions course is unchanged.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress parity signatures in the doubles below.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		/**
		 * @param string $code Code.
		 * @param string $message Message.
		 * @param array<string,mixed> $data Data.
		 */
		public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
		/**
		 * @return string
		 */
		public function get_error_message(): string { return $this->message; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return bool
	 */
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'absint' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return int
	 */
	function absint( $value ): int { return abs( (int) $value ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return string
	 */
	function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return string
	 */
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'current_time' ) ) {
	/**
	 * @param string $type Type.
	 * @param bool $gmt GMT.
	 * @return string
	 */
	function current_time( $type, $gmt = false ): string { return '2026-12-09 12:00:00'; } // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress parity.
}
if ( ! function_exists( 'wp_list_pluck' ) ) {
	/**
	 * @param array<int,mixed> $list List.
	 * @param string $field Field.
	 * @return array<int,mixed>
	 */
	function wp_list_pluck( $list, $field ): array {
		$values = array();
		foreach ( (array) $list as $row ) $values[] = is_array( $row ) ? ( $row[ $field ] ?? null ) : null;
		return $values;
	}
}

/** Published snapshots by course, standing in for the publication service. */
final class IARF_LMS_Publication_Service {
	/** @var array<int,array<string,mixed>|null> */
	public static array $snapshots = array();
	/** @var int[] Archived courses: left out unless the caller asks for them. */
	public static array $archived = array();

	/**
	 * @param int $course_id Course id.
	 * @return array<string,mixed>|null
	 */
	public function get_published_snapshots( array $course_ids, $include_archived = false ) {
		$found = [];
		foreach ( $course_ids as $course_id ) {
			if ( ! $include_archived && in_array( (int) $course_id, self::$archived, true ) ) continue;
			$found[ (int) $course_id ] = $this->snapshot( $course_id );
		}
		return $found;
	}

	public function get_published_snapshot( $course_id ) {
		return $this->get_published_snapshots( array( $course_id ) )[ (int) $course_id ] ?? null;
	}

	private function snapshot( $course_id ) {
		$snapshot = self::$snapshots[ (int) $course_id ] ?? null;
		// Counts follow the published syllabus; these scenarios publish every row the course holds.
		if ( is_array( $snapshot ) && ! isset( $snapshot['syllabus'] ) ) {
			$snapshot['syllabus'] = (array) $GLOBALS['wpdb']->get_results( 'SELECT id,parent_id,title,sort_order FROM wp_iarf_lms_syllabus WHERE course_id = ' . (int) $course_id, ARRAY_A );
		}
		return $snapshot;
	}
}

/**
 * In-memory tables answering the repository's and rule service's selects by
 * table name with simple equality/status filters, and capturing updates.
 */
final class Rules_Progress_Fake_Wpdb {
	public string $prefix = 'wp_';
	/** @var array<int,array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var array<string,array<int,array<string,mixed>>> */
	public array $tables = array();

	/**
	 * @param string $query SQL.
	 * @param mixed ...$args Bindings.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		foreach ( $args as $arg ) {
			$query = (string) preg_replace( '/%[dsf]/', is_numeric( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 );
		}
		return $query;
	}

	/**
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( $query ) {
		if ( str_starts_with( ltrim( $query ), 'INSERT' ) ) return 1;
		throw new RuntimeException( 'Unexpected query: ' . $query ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI fixture diagnostic.
	}

	/**
	 * @param string $query SQL.
	 * @return mixed
	 */
	public function get_var( $query ) {
		if ( str_contains( $query, 'SELECT CONCAT( published_revision_id' ) ) return null; // No version: nothing is remembered between reads.
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", trim( $query ), $match ) ) return $match[1];
		if ( preg_match( '/SELECT\s+COUNT\(\*\)/i', $query ) ) return (string) count( $this->select( $query ) );
		if ( preg_match( '/SELECT\s+MAX\(last_activity_at\)/i', $query ) ) {
			$values = array_filter( array_column( $this->select( $query ), 'last_activity_at' ) );
			return $values ? max( $values ) : null;
		}
		if ( preg_match( '/SELECT\s+MAX\((\w+)\)/i', $query, $aggregate ) ) {
			$values = array_filter( array_column( $this->select( $query ), $aggregate[1] ) );
			return $values ? max( $values ) : null;
		}
		if ( preg_match( '/SUM\((\w+)\)/i', $query, $aggregate ) ) {
			return (string) array_sum( array_map( 'intval', array_column( $this->select( $query ), $aggregate[1] ) ) );
		}
		throw new RuntimeException( 'Unexpected get_var: ' . $query ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI fixture diagnostic.
	}

	/**
	 * @param string $query SQL.
	 * @param mixed $output Output format.
	 * @return array<string,string>|null
	 */
	public function get_row( $query, $output = null ) {
		$rows = $this->select( $query );
		return $rows[0] ?? null;
	}

	/**
	 * @param string $query SQL.
	 * @param mixed $output Output format.
	 * @return array<int,array<string,string>>
	 */
	public function get_results( $query, $output = null ) {
		return $this->select( $query );
	}

	/**
	 * @param string $query SQL.
	 * @param mixed $output Output format.
	 * @return array<int,string>
	 */
	public function get_col( $query, $output = null ) {
		if ( ! preg_match( '/SELECT\s+(?:\w+\.)?(\w+)/i', $query, $match ) ) {
			throw new RuntimeException( 'Unexpected get_col: ' . $query ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI fixture diagnostic.
		}
		return array_map( static fn( $row ) => (string) ( $row[ $match[1] ] ?? '' ), $this->select( $query ) );
	}

	/**
	 * @param string $table Table.
	 * @param array<string,mixed> $data Data.
	 * @param array<string,mixed> $where Where.
	 * @return int
	 */
	public function update( $table, $data, $where ) {
		$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
		// Apply the write, so a later read in the same recompute sees it
		// (the lag scenarios depend on totals landing before progress).
		$suffix = preg_replace( '/^' . preg_quote( $this->prefix, '/' ) . '/', '', (string) $table );
		if ( is_string( $suffix ) && isset( $this->tables[ $suffix ] ) ) {
			foreach ( $this->tables[ $suffix ] as &$row ) {
				$matches = true;
				foreach ( $where as $column => $value ) {
					if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) $matches = false;
				}
				if ( $matches ) $row = array_merge( $row, $data );
			}
			unset( $row );
		}
		return 1;
	}

	/**
	 * @param string $query SQL.
	 * @return array<int,array<string,string>>
	 */
	private function select( string $query ): array {
		if ( preg_match( '/\bJOIN\b/i', $query ) ) return array();
		if ( ! preg_match( '/FROM\s+wp_(iarf_lms_\w+)/', $query, $match ) ) {
			throw new RuntimeException( 'Unexpected select: ' . $query ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI fixture diagnostic.
		}
		$rows = $this->tables[ $match[1] ] ?? array();
		foreach ( array( 'course_id', 'enrollment_id', 'user_id' ) as $column ) {
			if ( preg_match( '/\b' . $column . '\s*=\s*(\d+)/', $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn( $row ) => (int) $row[ $column ] === (int) $filter[1] ) );
			}
		}
		if ( preg_match( '/status\s+IN\s*\(([^)]*)\)/i', $query, $filter ) ) {
			$statuses = array_map( static fn( $s ) => trim( $s, " '" ), explode( ',', $filter[1] ) );
			$rows = array_values( array_filter( $rows, static fn( $row ) => in_array( (string) $row['status'], $statuses, true ) ) );
		}
		return array_map( static fn( $row ) => array_map( 'strval', $row ), $rows );
	}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/';
require_once $plugin . 'learning/class-learning-repository.php';
require_once $plugin . 'completion/class-completion-rule-repository.php';
require_once $plugin . 'completion/class-completion-rule-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};

$passed_attempt = static function ( int $enrollment_id ): array {
	return array(
		'id' => 31,
		'enrollment_id' => $enrollment_id,
		'assessment_placement_id' => 3,
		'attempt_number' => 1,
		'status' => 'graded',
		'points_earned' => '12.0000',
		'points_possible' => '15.0000',
		'passed' => '1',
		'attempt_snapshot' => (string) json_encode(
			array(
				'assessment' => array( 'evaluation_mode' => 'pass_fail', 'items' => array() ),
				'policy' => array( 'scoring_strategy' => 'highest' ),
			)
		),
	);
};

$graded_attempt = static function ( int $enrollment_id ): array {
	return array(
		'id' => 32,
		'enrollment_id' => $enrollment_id,
		'assessment_placement_id' => 3,
		'attempt_number' => 1,
		'status' => 'graded',
		'points_earned' => '12.0000',
		'points_possible' => '15.0000',
		'passed' => '1',
		'updated_at' => '2026-12-09 11:30:00',
		'attempt_snapshot' => (string) json_encode(
			array(
				'assessment' => array( 'evaluation_mode' => 'graded', 'items' => array() ),
				'policy' => array( 'scoring_strategy' => 'highest' ),
			)
		),
	);
};

// Course 74: pass/fail, one rule (placement 3 passed), four unmarked sessions.
// Course 75: pass/fail, two rules (placement 3 passed; session 91 completed).
// Course 8: informational progress, two sessions, one marked complete.
IARF_LMS_Publication_Service::$snapshots = array(
	74 => array(
		'learning_operations' => array(
			'profile' => array( 'progress_mode' => 'pass_fail' ),
			'completion_rule_set' => array(
				'rules' => array(
					'version' => 1,
					'operator' => 'all',
					'rules' => array( array( 'type' => 'assessment_placement_passed', 'placement_id' => 3 ) ),
				),
			),
		),
	),
	75 => array(
		'learning_operations' => array(
			'profile' => array( 'progress_mode' => 'pass_fail' ),
			'completion_rule_set' => array(
				'rules' => array(
					'version' => 1,
					'operator' => 'all',
					'rules' => array(
						array( 'type' => 'assessment_placement_passed', 'placement_id' => 3 ),
						array( 'type' => 'syllabus_item_completed', 'syllabus_id' => 91 ),
					),
				),
			),
		),
	),
	8 => array(
		'learning_operations' => array(
			'profile' => array( 'progress_mode' => 'informational' ),
		),
	),
	// Course 76: overall-points rule over one graded placement (80% scored).
	76 => array(
		'learning_operations' => array(
			'profile' => array( 'progress_mode' => 'pass_fail' ),
			'completion_rule_set' => array(
				'rules' => array(
					'version' => 1,
					'operator' => 'all',
					'rules' => array( array( 'type' => 'overall_points', 'minimum_percent' => 50 ) ),
				),
			),
			'placements' => array(
				array( 'id' => 3, 'assessment_type' => 'quiz', 'required' => true ),
			),
		),
	),
	// Course 77: an "any" rule set the learner already passes on one of two.
	77 => array(
		'learning_operations' => array(
			'profile' => array( 'progress_mode' => 'pass_fail' ),
			'completion_rule_set' => array(
				'rules' => array(
					'version' => 1,
					'operator' => 'any',
					'rules' => array(
						array( 'type' => 'assessment_placement_passed', 'placement_id' => 3 ),
						array( 'type' => 'syllabus_item_completed', 'syllabus_id' => 91 ),
					),
				),
			),
		),
	),
);

$make_wpdb = static function () use ( $passed_attempt, $graded_attempt ): Rules_Progress_Fake_Wpdb {
	$wpdb                   = new Rules_Progress_Fake_Wpdb();
	$wpdb->tables           = array(
		'iarf_lms_enrollment' => array(
			array( 'id' => 5, 'course_id' => 74, 'user_id' => 9, 'status' => 'active' ),
			array( 'id' => 6, 'course_id' => 75, 'user_id' => 9, 'status' => 'active' ),
			array( 'id' => 7, 'course_id' => 8, 'user_id' => 9, 'status' => 'active' ),
			array( 'id' => 8, 'course_id' => 77, 'user_id' => 9, 'status' => 'active' ),
			array( 'id' => 10, 'course_id' => 76, 'user_id' => 9, 'status' => 'active' ),
		),
		'iarf_lms_participant_rollups' => array(
			array(
				'enrollment_id' => 5, 'course_id' => 74, 'user_id' => 9,
				'required_items' => 4, 'completed_required_items' => 0,
				'progress_percent' => '0.0000', 'completion_status' => 'completed',
				'completion_decided_at' => '2026-12-09 11:00:00',
				'live_minutes_attended' => 0, 'assessment_points_earned' => '0.0000', 'assessment_points_possible' => '0.0000',
				'last_activity_at' => '2026-12-09 11:00:00',
			),
			array(
				'enrollment_id' => 6, 'course_id' => 75, 'user_id' => 9,
				'required_items' => 3, 'completed_required_items' => 0,
				'progress_percent' => '0.0000', 'completion_status' => 'in_progress',
				'completion_decided_at' => null,
				'live_minutes_attended' => 0, 'assessment_points_earned' => '0.0000', 'assessment_points_possible' => '0.0000',
				'last_activity_at' => '2026-12-09 11:00:00',
			),
			array(
				'enrollment_id' => 7, 'course_id' => 8, 'user_id' => 9,
				'required_items' => 2, 'completed_required_items' => 1,
				'progress_percent' => '50.0000', 'completion_status' => 'in_progress',
				'completion_decided_at' => null,
				'live_minutes_attended' => 0, 'assessment_points_earned' => '0.0000', 'assessment_points_possible' => '0.0000',
				'last_activity_at' => '2026-12-09 11:00:00',
			),
			array(
				'enrollment_id' => 8, 'course_id' => 77, 'user_id' => 9,
				'required_items' => 2, 'completed_required_items' => 0,
				'progress_percent' => '50.0000', 'completion_status' => 'in_progress',
				'completion_decided_at' => null,
				'live_minutes_attended' => 0, 'assessment_points_earned' => '0.0000', 'assessment_points_possible' => '0.0000',
				'last_activity_at' => '2026-12-09 11:00:00',
			),
			array(
				'enrollment_id' => 10, 'course_id' => 76, 'user_id' => 9,
				'required_items' => 1, 'completed_required_items' => 0,
				'progress_percent' => '0.0000', 'completion_status' => 'in_progress',
				'completion_decided_at' => null,
				'live_minutes_attended' => 0, 'assessment_points_earned' => '0.0000', 'assessment_points_possible' => '0.0000',
				'last_activity_at' => '2026-12-09 11:00:00',
			),
		),
		'iarf_lms_syllabus' => array(
			array( 'id' => 41, 'parent_id' => 0, 'course_id' => 74 ),
			array( 'id' => 42, 'parent_id' => 0, 'course_id' => 74 ),
			array( 'id' => 43, 'parent_id' => 0, 'course_id' => 74 ),
			array( 'id' => 44, 'parent_id' => 0, 'course_id' => 74 ),
			array( 'id' => 91, 'parent_id' => 0, 'course_id' => 75 ),
			array( 'id' => 92, 'parent_id' => 0, 'course_id' => 75 ),
			array( 'id' => 93, 'parent_id' => 0, 'course_id' => 75 ),
			array( 'id' => 51, 'parent_id' => 0, 'course_id' => 8 ),
			array( 'id' => 52, 'parent_id' => 0, 'course_id' => 8 ),
			array( 'id' => 95, 'parent_id' => 0, 'course_id' => 77 ),
			array( 'id' => 96, 'parent_id' => 0, 'course_id' => 77 ),
			array( 'id' => 97, 'parent_id' => 0, 'course_id' => 76 ),
		),
		'iarf_lms_learner_item_progress' => array(
			array( 'enrollment_id' => 7, 'course_id' => 8, 'user_id' => 9, 'syllabus_id' => 51, 'status' => 'completed', 'last_activity_at' => '2026-12-09 10:00:00' ),
		),
		'iarf_lms_learner_media_progress' => array(),
		'iarf_lms_assessment_attempts' => array( $passed_attempt( 5 ), $passed_attempt( 6 ), $passed_attempt( 8 ), $graded_attempt( 10 ) ),
	);
	$GLOBALS['wpdb'] = $wpdb;
	return $wpdb;
};

$failure = null;
try {
	$make_wpdb();
	$record = ( new IARF_LMS_Learning_Repository() )->learning_record( 74, 9 );
	$assert( is_array( $record ), 'A rules course record must load.' );
	$summary = $record['summary'];
	$assert_same( 'rules', $summary['progress_basis'] ?? null, 'A completed-by-rules course must report the rules basis.' );
	$assert_same( 100.0, $summary['progress_percent'] ?? null, 'A rules course completed by a passed quiz must report 100%.' );
	$assert_same( 1, $summary['rules_met'] ?? null, 'The single satisfied rule must be counted as met.' );
	$assert_same( 1, $summary['rules_total'] ?? null, 'The single rule must be counted in the total.' );
	$assert_same( 4, $summary['required_items'] ?? null, 'Session counts must stay their own fields on a rules course.' );
	$assert_same( 0, $summary['completed_required_items'] ?? null, 'Unmarked sessions must still read as zero completed sessions.' );
	$assert_same( 'completed', $summary['completion_status'] ?? null, 'The rule-decided completed status must survive.' );

	$make_wpdb();
	$record = ( new IARF_LMS_Learning_Repository() )->learning_record( 75, 9 );
	$summary = $record['summary'];
	$assert_same( 'rules', $summary['progress_basis'] ?? null, 'An in-progress rules course must report the rules basis.' );
	$assert_same( 1, $summary['rules_met'] ?? null, 'One of two rules is satisfied.' );
	$assert_same( 2, $summary['rules_total'] ?? null, 'Both rules must be counted.' );
	$assert_same( 50.0, $summary['progress_percent'] ?? null, 'Rule progress must be the share of satisfied rules.' );

	$make_wpdb();
	$record = ( new IARF_LMS_Learning_Repository() )->learning_record( 8, 9 );
	$summary = $record['summary'];
	$assert_same( 'sessions', $summary['progress_basis'] ?? null, 'A sessions course must report the sessions basis.' );
	$assert_same( 50.0, $summary['progress_percent'] ?? null, 'A sessions course percent must be unchanged.' );
	$assert( ! isset( $summary['rules_met'] ), 'A sessions course must not carry rule counts.' );
	$assert_same( 2, $summary['required_items'] ?? null, 'A sessions course required count must be unchanged.' );
	$assert_same( 1, $summary['completed_required_items'] ?? null, 'A sessions course completed count must be unchanged.' );

	// The stored rollup percent follows the rules too, without the recompute
	// overwriting the engine's completion status.
	$wpdb = $make_wpdb();
	$result = ( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 5, 'course_id' => 74, 'user_id' => 9 ) );
	$assert_same( true, $result, 'The rules rollup recompute must save.' );
	$data = $wpdb->updates[0]['data'] ?? array();
	$assert_same( '100.0000', $data['progress_percent'] ?? null, 'A completed rules course must store 100%.' );
	$assert_same( 4, $data['required_items'] ?? null, 'Session counts must still be stored.' );
	$assert( ! isset( $data['completion_status'] ), 'The recompute must not overwrite the rule engine status.' );

	$wpdb = $make_wpdb();
	$result = ( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 6, 'course_id' => 75, 'user_id' => 9 ) );
	$assert_same( true, $result, 'The in-progress rules recompute must save.' );
	$data = $wpdb->updates[0]['data'] ?? array();
	$assert_same( '50.0000', $data['progress_percent'] ?? null, 'An in-progress rules course must store its rule share.' );

	// Archiving a course changes nothing about who completed it.
	IARF_LMS_Publication_Service::$archived = array( 74, 75 );
	$wpdb = $make_wpdb();
	( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 5, 'course_id' => 74, 'user_id' => 9 ) );
	$data = $wpdb->updates[0]['data'] ?? array();
	$assert_same( '100.0000', $data['progress_percent'] ?? null, 'A completed learner of an archived course must keep 100%.' );
	$assert( ! array_key_exists( 'completion_status', $data ) && ! array_key_exists( 'completion_decided_at', $data ), 'The session count must not reset the completion of an archived course.' );
	$wpdb = $make_wpdb();
	( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 6, 'course_id' => 75, 'user_id' => 9 ) );
	$assert_same( '50.0000', $wpdb->updates[0]['data']['progress_percent'] ?? null, 'An archived course keeps the share of its rules.' );
	IARF_LMS_Publication_Service::$archived = array();

	$wpdb = $make_wpdb();
	$result = ( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 7, 'course_id' => 8, 'user_id' => 9 ) );
	$assert_same( true, $result, 'The sessions recompute must save.' );
	$data = $wpdb->updates[0]['data'] ?? array();
	$assert_same( '50.0000', $data['progress_percent'] ?? null, 'A sessions course stored percent must be unchanged.' );
	$assert_same( 'in_progress', $data['completion_status'] ?? null, 'A sessions course status must be unchanged.' );

	// Lag one: a passed "any" evaluation must store 100% in the recompute
	// that first sees it, not the pre-completion share (the stored status
	// only becomes completed afterwards, in the rule engine).
	$wpdb = $make_wpdb();
	$result = ( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( array( 'id' => 8, 'course_id' => 77, 'user_id' => 9 ) );
	$assert_same( true, $result, 'The passed-any rules recompute must save.' );
	$data = $wpdb->updates[0]['data'] ?? array();
	$assert_same( '100.0000', $data['progress_percent'] ?? null, 'A passed any-rule evaluation must store 100% without waiting for the status to catch up.' );

	// Lag two: the overall-points rule reads assessment points from the
	// rollup row, so the evidence totals must land before the percent is
	// computed within the same recompute.
	$wpdb = $make_wpdb();
	$result = ( new IARF_LMS_Learning_Repository() )->recompute_evidence_rollup( array( 'id' => 10, 'course_id' => 76, 'user_id' => 9 ) );
	$assert_same( true, $result, 'The evidence recompute must save.' );
	$totals = null;
	$progress = null;
	foreach ( $wpdb->updates as $update ) {
		if ( isset( $update['data']['assessment_points_possible'] ) ) $totals = $update['data'];
		if ( isset( $update['data']['progress_percent'] ) ) $progress = $update['data'];
	}
	$assert_same( '15.0000', $totals['assessment_points_possible'] ?? null, 'The evidence totals must carry the graded placement points.' );
	$assert_same( '100.0000', $progress['progress_percent'] ?? null, 'The overall-points percent must use this recompute totals, not the previous ones.' );
	$assert_same( '2026-12-09 11:30:00', $progress['last_activity_at'] ?? null, 'The progress recompute must keep the evidence activity time.' );
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL LMS rules progress: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS LMS rules progress ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
