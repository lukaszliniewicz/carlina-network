<?php
/**
 * A resource write reports the syllabus token from just before and just after
 * its own change, both taken inside its transaction.
 *
 * Runs the draft-writer suite's in-memory fixtures (real writer, real
 * transaction, real syllabus contract), then checks the token pair of a
 * create, an update after another writable change landed outside the held
 * token, and a detach. Expected tokens are computed through the read path
 * itself (the course service's write snapshot plus the contract revision),
 * never a test-local copy of the rows, so a drift between the writer's
 * snapshot and the read's would fail here. The fake's syllabus rows carry
 * no library_sync_mode, so the contract's stable-records fallback hashes
 * them; what matters is that before/after track the rows exactly.
 *
 *   php ../tests/lms_resource_revision_tokens_test.php     (from frontend/)
 */

declare(strict_types=1);

require __DIR__ . '/lms_resource_draft_writer_test.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';

$GLOBALS['rtok_checks'] = 0;
function rtok_check( bool $condition, string $message ): void {
	$GLOBALS['rtok_checks']++;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

/**
 * The token a reader computes right now, through the read path itself: the
 * course service's write snapshot hashed by the syllabus contract. This is
 * the token the plan step holds, so the writer's before/after must match it.
 */
function rtok_expected_token(): string {
	$snapshot = ( new IARF_Course_Service() )->get_syllabus_write_snapshot( 5 );
	rtok_check( ! is_wp_error( $snapshot ), 'the read-path snapshot failed' );
	return IARF_LMS_Syllabus_Contract::revision( $snapshot['items'], $snapshot['revision_attachments'] );
}

function rtok_check_pair( $result, string $label ): void {
	rtok_check( ! is_wp_error( $result ), "{$label} failed" );
	$before = $result['syllabus_revision_before'] ?? null;
	$after  = $result['syllabus_revision_after'] ?? null;
	rtok_check( is_string( $before ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $before ), "{$label} reports no valid syllabus_revision_before" );
	rtok_check( is_string( $after ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $after ), "{$label} reports no valid syllabus_revision_after" );
	rtok_check( $before !== $after, "{$label} reports the same token before and after a change" );
}

// Create: before is the token of the rows as they stood, after is the next one.
$db     = resource_writer_database();
$before = rtok_expected_token();
$created = $writer->mutate_resource( 5, 'create', 0, 10, [
	'title' => 'Token pair create',
	'url'   => 'https://example.org/token-pair',
], 8 );
rtok_check_pair( $created, 'create' );
rtok_check( $before === $created['syllabus_revision_before'], 'create before token differs from the pre-write snapshot' );
rtok_check( rtok_expected_token() === $created['syllabus_revision_after'], 'create after token differs from the post-write snapshot' );
$held = $created['syllabus_revision_after'];

// Another writable change lands without going through this writer (a meeting
// id a publication wrote back, in the real world). The next write's own
// revision fence lets it through on the refreshed content revision, and its
// before token reports the moved-on syllabus, not the held one.
$db->attachments[102]['custom_title'] = 'Changed elsewhere';
$before_update = rtok_expected_token();
rtok_check( $before_update !== $held, 'the elsewhere change did not move the snapshot token' );
$updated = $writer->mutate_resource( 5, 'update', 101, 10, [ 'title' => 'Updated by tokens test' ], $db->content_revision );
rtok_check_pair( $updated, 'update' );
rtok_check( $before_update === $updated['syllabus_revision_before'], 'update before token differs from the snapshot it actually started from' );
rtok_check( $before_update !== $held, 'update before token still equals the stale held token' );
rtok_check( rtok_expected_token() === $updated['syllabus_revision_after'], 'update after token differs from the post-write snapshot' );

// Detach: the pair brackets the removal.
$before_detach = rtok_expected_token();
$detached = $writer->mutate_resource( 5, 'detach', 101, 10, [], $db->content_revision );
rtok_check_pair( $detached, 'detach' );
rtok_check( $before_detach === $detached['syllabus_revision_before'], 'detach before token differs from the pre-write snapshot' );
rtok_check( rtok_expected_token() === $detached['syllabus_revision_after'], 'detach after token differs from the post-write snapshot' );

echo "LMS resource revision tokens: {$GLOBALS['rtok_checks']} checks passed.\n";
