<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';

function upcoming_projection_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$service = new IARF_LMS_Course_Projection_Service();
$method = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'project_upcoming_sessions' );
$method->setAccessible( true );

$rows = [
    [ 'id' => 100, 'course_id' => 8, 'parent_id' => 0, 'title' => 'European perspectives', 'start_date' => null, 'duration_minutes' => 90, 'sort_order' => 1 ],
    [ 'id' => 101, 'course_id' => 8, 'parent_id' => 100, 'title' => 'Morning', 'start_date' => '2099-05-12 08:00:00', 'duration_minutes' => 90, 'sort_order' => 0 ],
    [ 'id' => 102, 'course_id' => 8, 'parent_id' => 100, 'title' => 'Europe', 'start_date' => '2099-05-11 18:00:00', 'duration_minutes' => 90, 'sort_order' => 1 ],
    [ 'id' => 200, 'course_id' => 8, 'parent_id' => 0, 'title' => 'Closing discussion', 'start_date' => '2099-05-10 16:30:00', 'duration_minutes' => 60, 'sort_order' => 2 ],
];

$result = $method->invoke( $service, $rows );
upcoming_projection_assert( count( $result ) === 2, 'expected one row per parent session, not one row per occurrence' );
upcoming_projection_assert( $result[0]['session_id'] === 200, 'standalone parent session was not sorted by its own time' );
upcoming_projection_assert( $result[0]['title'] === 'Closing discussion', 'standalone session title changed unexpectedly' );
upcoming_projection_assert( $result[1]['session_id'] === 100, 'repeated parent session identity was not retained' );
upcoming_projection_assert( $result[1]['title'] === 'European perspectives', 'occurrence title leaked into the parent-session display title' );
upcoming_projection_assert( $result[1]['occurrence_id'] === 102, 'earliest upcoming occurrence was not selected for timing' );
upcoming_projection_assert( $result[1]['start_time'] === '2099-05-11T18:00:00Z', 'earliest occurrence time was not projected as canonical UTC' );
upcoming_projection_assert( $result[1]['duration_minutes'] === 90, 'session duration projection changed unexpectedly' );

echo "LMS upcoming session projection test passed.\n";
