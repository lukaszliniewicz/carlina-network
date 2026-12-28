<?php
declare(strict_types=1);

// Reuse the finite transactional database and actual writer from its CLI fixture.
require_once __DIR__ . '/lms_course_writer_transaction_test.php';
iarf_course_writer_services( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services' );

function get_current_user_id() { return 0; }
function cover_writer_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); }
}

$GLOBALS['iarf_course_writer_hooks'] = [];
$GLOBALS['iarf_course_writer_throw_hook'] = '';
$GLOBALS['wpdb'] = new IARF_Course_Writer_DB();
$service = new IARF_Course_Service();
$revision = 123;
$saved = $service->update_course( 9, [ 'image_position' => [ 'x' => 25, 'y' => 75 ], 'expected_revision' => 8 ], $revision );
cover_writer_assert( true === $saved && 9 === $revision && 9 === (int) $GLOBALS['wpdb']->courses[9]['content_revision'],
    'course writer did not acknowledge its committed revision through wrapper' );

$revision = 123;
$conflict = $service->update_course( 9, [ 'image_position' => [ 'x' => 30, 'y' => 70 ], 'expected_revision' => 8 ], $revision );
cover_writer_assert( is_wp_error( $conflict ) && 'course_revision_conflict' === $conflict->get_error_code() && null === $revision,
    'revision conflict retained a stale commit acknowledgement' );

$GLOBALS['wpdb'] = new IARF_Course_Writer_DB( [ 'fail' => 'commit' ] );
$revision = 123;
$failed = $service->update_course( 9, [ 'image_position' => [ 'x' => 25, 'y' => 75 ], 'expected_revision' => 8 ], $revision );
cover_writer_assert( is_wp_error( $failed ) && 'course_commit_failed' === $failed->get_error_code() && null === $revision,
    'failed commit retained a stale acknowledgement' );

$GLOBALS['wpdb'] = new IARF_Course_Writer_DB();
$revision = 123;
$noop = $service->update_course( 9, [ 'expected_revision' => 8 ], $revision );
cover_writer_assert( true === $noop && null === $revision, 'no-op reported a revision it did not commit' );
echo "LMS cover writer acknowledgement passed.\n";
