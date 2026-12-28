<?php
/**
 * The dates of a placed quiz or assignment. null and an empty string clear a
 * date, a date that is not sent keeps the stored one, and when the availability
 * mode is not sent the dates decide it: absolute while either date is set.
 * Every answer names the time zone of its dates; the fixture it is compared with
 * is the one the editor's own test reads, so the two cannot drift apart.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-placement-service.php';

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

/** The course revision and the transaction that the placement writes go through. */
final class Placement_Dates_Wpdb {
	public $prefix = 'wp_';
	public int $content_revision = 7;

	public function prepare( $query, ...$args ) {
		unset( $args );
		return $query;
	}

	public function query( $sql ) {
		if ( str_contains( (string) $sql, 'content_revision+1' ) ) ++$this->content_revision;
		return 1;
	}

	public function get_var( $sql ) {
		unset( $sql );
		return $this->content_revision;
	}
}

/** Placement rows in the shape the service reads, and the writes it makes; the repository turns an empty date into no date. */
final class Placement_Dates_Repository {
	/** @var array<string,mixed> */
	public array $placement = [];

	public function get_assessment( $course_id, $assessment_id, $for_update = false ) {
		unset( $course_id, $assessment_id, $for_update );
		return [ 'id' => 20, 'status' => 'active' ];
	}

	public function get_placement( $course_id, $placement_id, $for_update = false ) {
		unset( $course_id, $placement_id, $for_update );
		return $this->placement ?: null;
	}

	public function list_placements( $course_id, $include_retired = false ) {
		unset( $course_id, $include_retired );
		return $this->placement ? [ $this->placement ] : [];
	}

	public function insert_placement( $course_id, array $placement, $actor_user_id ) {
		unset( $actor_user_id );
		$this->placement = $this->stored( $placement ) + [ 'id' => 3, 'course_id' => (int) $course_id, 'status' => 'active', 'config_revision' => 1 ];
		return 3;
	}

	public function update_placement( $placement_id, array $placement, $expected_config_revision ) {
		unset( $placement_id );
		if ( (int) $this->placement['config_revision'] !== (int) $expected_config_revision ) return false;
		$this->placement = array_merge( $this->placement, $this->stored( $placement ), [ 'config_revision' => (int) $expected_config_revision + 1 ] );
		return true;
	}

	private function stored( array $placement ): array {
		foreach ( [ 'available_at', 'due_at' ] as $key ) {
			if ( array_key_exists( $key, $placement ) && '' === (string) $placement[ $key ] ) $placement[ $key ] = null;
		}
		return $placement;
	}
}

$wpdb            = new Placement_Dates_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$repository      = new Placement_Dates_Repository();
$service         = new IARF_LMS_Assessment_Placement_Service( $repository, new IARF_LMS_Assessment_Service( $repository ) );

$reset = static function ( array $dates, string $mode ) use ( $repository ): void {
	$repository->placement = [
		'id'                      => 3,
		'course_id'               => 74,
		'assessment_id'           => 20,
		'status'                  => 'active',
		'scope_type'              => 'course',
		'scope_id'                => 0,
		'required'                => 1,
		'sort_order'              => 1,
		'availability_mode'       => $mode,
		'available_at'            => $dates['available_at'] ?? null,
		'due_at'                  => $dates['due_at'] ?? null,
		'attempt_policy_override' => [],
		'completion_contribution' => 'none',
		'config_revision'         => 4,
	];
};
$patch = static function ( array $params ) use ( $service, $repository, $wpdb ) {
	return $service->update( 74, 3, $params + [
		'expected_config_revision' => (int) $repository->placement['config_revision'],
		'expected_revision'        => $wpdb->content_revision,
	], 8 );
};
$both  = [ 'available_at' => '2027-01-10 09:00:00', 'due_at' => '2027-01-20 18:00:00' ];

// A null due date clears it; the availability date that was not sent stays, so the placement is still absolute.
$reset( $both, 'absolute' );
$saved = $patch( [ 'due_at' => null ] );
$assert( ! is_wp_error( $saved ), 'A placement update that sends only a null due date is saved.' );
$assert( null === $repository->placement['due_at'] && '2027-01-10 09:00:00' === $repository->placement['available_at'], 'A null due date clears the due date and keeps the availability date.' );
$assert( 'absolute' === $repository->placement['availability_mode'], 'A placement with an availability date left is absolute.' );

// An empty string clears a date, as it always has.
$reset( $both, 'absolute' );
$patch( [ 'due_at' => '' ] );
$assert( null === $repository->placement['due_at'], 'An empty due date clears it.' );

// A change that sends neither date keeps both dates and the mode.
$reset( $both, 'absolute' );
$patch( [ 'required' => false ] );
$assert( '2027-01-10 09:00:00' === $repository->placement['available_at'] && '2027-01-20 18:00:00' === $repository->placement['due_at'], 'A change that sends neither date keeps both dates.' );
$assert( 'absolute' === $repository->placement['availability_mode'], 'A change that sends neither date keeps the mode.' );
$assert( false === (bool) $repository->placement['required'], 'The field that was sent is saved with it.' );

// Clearing only the availability date leaves the due date, so the placement stays absolute.
$reset( $both, 'absolute' );
$patch( [ 'available_at' => null ] );
$assert( null === $repository->placement['available_at'] && '2027-01-20 18:00:00' === $repository->placement['due_at'], 'A null availability date clears only that date.' );
$assert( 'absolute' === $repository->placement['availability_mode'], 'With a due date left, the placement stays absolute.' );

// Clearing both dates, with no mode sent, makes the placement inherited again.
$reset( $both, 'absolute' );
$patch( [ 'available_at' => null, 'due_at' => null ] );
$assert( 'inherited' === $repository->placement['availability_mode'], 'Clearing both dates, with no mode sent, makes the placement inherited.' );

// A due date sent to an inherited placement, with no mode sent, makes it absolute.
$reset( [], 'inherited' );
$patch( [ 'due_at' => '2027-01-20 18:00:00' ] );
$assert( 'absolute' === $repository->placement['availability_mode'], 'A due date sent without a mode makes the placement absolute.' );

// A mode that is sent wins over the dates.
$reset( [], 'inherited' );
$patch( [ 'due_at' => '2027-01-20 18:00:00', 'availability_mode' => 'inherited' ] );
$assert( 'inherited' === $repository->placement['availability_mode'] && '2027-01-20 18:00:00' === $repository->placement['due_at'], 'A mode that is sent is kept, and the date is saved with it.' );

// A due date before the stored availability date is refused when it is the only date sent, and nothing changes.
$reset( $both, 'absolute' );
$refused = $patch( [ 'due_at' => '2027-01-09 08:00:00' ] );
$assert( is_wp_error( $refused ) && 'invalid_placement_schedule' === $refused->get_error_code(), 'A due date before the stored availability date is refused.' );
$assert( '2027-01-20 18:00:00' === $repository->placement['due_at'], 'A refused due date is not stored.' );

// An availability date after the stored due date is refused the same way.
$reset( $both, 'absolute' );
$refused = $patch( [ 'available_at' => '2027-01-21 09:00:00' ] );
$assert( is_wp_error( $refused ) && 'invalid_placement_schedule' === $refused->get_error_code(), 'An availability date after the stored due date is refused.' );

// A new placement follows the same rule: a due date with no mode sent is absolute.
$repository->placement = [];
$created               = $service->create( 74, [ 'assessment_id' => 20, 'scope_type' => 'course', 'due_at' => '2027-01-20 18:00:00', 'expected_revision' => $wpdb->content_revision ], 8 );
$assert( ! is_wp_error( $created ) && 'absolute' === $created['availability_mode'], 'A new placement with a due date and no mode is absolute.' );

// What the editor is sent: stored dates are UTC without saying so, and an answer says so.
$answer = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/lms-assessment-placement-answer.json' ), true );
$reset( [ 'available_at' => '2035-03-01 09:00:00', 'due_at' => '2035-03-10 15:00:42' ], 'absolute' );
$repository->placement['required']                = true;
$repository->placement['completion_contribution'] = 'passed';
$assert( [ $answer ] === json_decode( (string) json_encode( $service->list_management( 74 )['placements'] ), true ), 'The list is the answer the editor is built on, with the time zone of its dates.' );
$listed_dates = [ $answer['available_at'], $answer['due_at'] ];
$saved        = $patch( [ 'required' => false ] );
$assert( [ $saved['available_at'], $saved['due_at'] ] === $listed_dates, 'A saved placement is answered with the time zone of its dates.' );
$assert( $wpdb->content_revision === $saved['content_revision'], 'A saved placement is answered with the new course revision.' );
$assert( '2035-03-10 15:00:42' === $repository->placement['due_at'], 'The stored date keeps its form.' );
$saved = $patch( [ 'due_at' => $answer['due_at'] ] );
$assert( $answer['due_at'] === $saved['due_at'], 'A date sent back as it was read is the same date.' );
$stale = $patch( [ 'expected_config_revision' => 1, 'required' => true ] );
$assert( is_wp_error( $stale ) && $answer['due_at'] === ( $stale->get_error_data()['current']['due_at'] ?? null ), 'A conflict shows the current placement with the time zone of its dates.' );
$repository->placement = [];
$created               = $service->create( 74, [ 'assessment_id' => 20, 'scope_type' => 'course', 'due_at' => $answer['due_at'], 'expected_revision' => $wpdb->content_revision ], 8 );
$assert( $answer['due_at'] === $created['due_at'] && null === $created['available_at'], 'A new placement is answered the same way, and no date is none.' );

fwrite( STDOUT, "lms_assessment_placement_dates_test: {$assertion_count} assertions passed\n" );
