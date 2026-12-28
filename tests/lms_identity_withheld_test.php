<?php
/**
 * A grader who may not see participant identities gets no identifier of the participant.
 *
 * The single attempt keeps no user or enrolment id, as the grading queue already does, and the
 * certificate list keeps no public code, which the public verifier answers with the name.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-service.php';

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) { unset( $scheme ); return 'identity-test-salt'; }
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$wpdb             = new Quiz_Fake_Wpdb();
$wpdb->course_row = [ 'id' => 74, 'status' => 'published', 'published_revision_id' => 12, 'slug' => 'course', 'title' => 'Course' ];
$GLOBALS['wpdb']  = $wpdb;
$attempts         = new Quiz_Fake_Attempts();
$assessments      = new Quiz_Fake_Assessments();
$learning         = new Quiz_Fake_Learning();
$artifacts        = new Quiz_Fake_Artifacts();
$service          = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );
$grading          = new IARF_LMS_Assessment_Grading_Service( $attempts, $learning, $artifacts );

$first     = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'short_answer', 5 );
$second    = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'long_answer', 5 );
$published = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ],
	[ $first, $second ]
);
$assessments->revisions[9] = $published['revision'];

$started    = $service->start( 74, 3, [ 'idempotency_key' => 'identity-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$service->save_response( 74, $attempt_id, $first['item_uuid'], [ 'response' => [ 'text' => 'First answer.' ], 'expected_attempt_revision' => 1 ], 8 );
$service->save_response( 74, $attempt_id, $second['item_uuid'], [ 'response' => [ 'text' => 'Second answer.' ], 'expected_attempt_revision' => 2 ], 8 );
$submitted = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 3 ], 8 );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'The attempt awaits grading.' );

// A grader who may see identities still gets the participant's ids with the attempt.
IARF_LMS_Access_Policy::$may_view_identity = true;
$visible = $grading->attempt( 74, $attempt_id, 99 );
$assert( ! is_wp_error( $visible ) && 8 === (int) ( $visible['user_id'] ?? 0 ) && array_key_exists( 'enrollment_id', $visible ), 'A grader who may see identities no longer receives the participant ids.' );

// The course team added this participant, so their address stays with them and with site administrators.
$GLOBALS['quiz_fake_users'][8] = (object) [ 'ID' => 8, 'display_name' => 'Ann Lee', 'user_email' => 'ann@example.test' ];
$assert( 'ann@example.test' === $grading->attempt( 74, $attempt_id, 99 )['participant']['email'], 'A grader no longer receives the address of somebody who enrolled.' );
$wpdb->added = [ 8 ];
$assert( '' === $grading->attempt( 74, $attempt_id, 99 )['participant']['email'], 'A grader receives the address of somebody the team added.' );

// A grader who may not see identities receives neither id, and the attempt is otherwise the same.
IARF_LMS_Access_Policy::$may_view_identity = false;
$hidden = $grading->attempt( 74, $attempt_id, 99 );
$assert( ! is_wp_error( $hidden ), 'The attempt is refused to a grader who may not see identities.' );
$assert( ! array_key_exists( 'user_id', $hidden ) && ! array_key_exists( 'enrollment_id', $hidden ), 'A grader who may not see identities still receives the participant user id or enrolment id.' );
$assert( null === $hidden['participant']['id'] && str_starts_with( (string) $hidden['participant']['display_name'], 'Participant ' ), 'The participant panel shows more than the pseudonym.' );
$assert( $attempt_id === (int) $hidden['id'] && 'needs_grading' === $hidden['status'], 'The attempt itself is no longer returned to a grader who may not see identities.' );

// The certificate list: the public code is the way from a name-free list back to the name, so it goes with the name.
final class Identity_Certificate_Repository {
	public function list_awards( $course_id, array $params ): array {
		unset( $course_id, $params );
		return [
			[
				'id'                      => 1,
				'user_id'                 => 8,
				'public_code'             => str_repeat( 'a', 32 ),
				'display_name'            => 'Ann Lee',
				'recipient_name_snapshot' => 'Ann Lee',
				'course_title_snapshot'   => 'Course',
				'credential_mode'         => 'verified',
				'status'                  => 'issued',
				'revoked_at'              => null,
				'issued_at'               => '2026-12-01 10:00:00',
				'expires_at'              => null,
			],
		];
	}
}
$certificates = new IARF_LMS_Certificate_Service( new Identity_Certificate_Repository(), $learning );

IARF_LMS_Access_Policy::$may_view_identity = true;
$shown = $certificates->list_management( 74, [], 99 );
$assert( str_repeat( 'a', 32 ) === ( $shown['awards'][0]['public_code'] ?? null ), 'A grader who may see identities no longer receives the public code.' );
$assert( ! array_key_exists( 'user_email', $shown['awards'][0] ), 'The certificate list answers an address no screen asks for.' );
$wpdb->added = [];

IARF_LMS_Access_Policy::$may_view_identity = false;
$withheld = $certificates->list_management( 74, [], 99 );
$assert( ! array_key_exists( 'public_code', $withheld['awards'][0] ) && ! array_key_exists( 'user_id', $withheld['awards'][0] ), 'A certificate list without identities still names the public code or the user id.' );
$assert( str_starts_with( (string) $withheld['awards'][0]['recipient_name_snapshot'], 'Participant ' ), 'The recipient name is no longer hidden from a grader who may not see identities.' );

echo "LMS identity withheld checks passed: {$assertion_count}\n";
