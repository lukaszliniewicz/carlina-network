<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$library_root = getenv( 'IARF_FREE_LIBRARY_ROOT' );
if ( ! is_string( $library_root ) || '' === $library_root ) {
    fwrite( STDERR, "LMS event type contract failed: IARF_FREE_LIBRARY_ROOT names no Library checkout.\n" );
    exit( 1 );
}

$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$course_import = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-library-import-service.php' );
$course_drafts = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$library_sync = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-sync-service.php' );
$types = file_get_contents( $root . '/frontend/src/types/index.ts' );
$wizard = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseWizard/CourseStep.tsx' );
$identity = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseWizard/components/CourseIdentityEditor.tsx' );
$catalogue = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseCatalog/index.tsx' );
$course_grid = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseCatalog/CourseGrid.tsx' );
$course_labels = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseView/courseItemLabels.ts' );
$projection = file_get_contents( $library_root . '/free-library/includes/services/class-free-library-lms-projection-service.php' );

function assert_lms_event_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS event type contract failed: {$message}\n" );
        exit( 1 );
    }
}

assert_lms_event_contract( str_contains( $routes, "'series', 'event'" ), 'REST schema rejects event items' );
assert_lms_event_contract( str_contains( $course_drafts, "'webinar', 'series', 'event'" ), 'course service rejects event items' );
assert_lms_event_contract( str_contains( $types, "| 'event'" ) && str_contains( $wizard, '<option value="event">' ), 'frontend course schema omits events' );
assert_lms_event_contract( str_contains( $wizard, 'Event (conference or congress recordings)' ), 'event creation purpose is unclear' );
assert_lms_event_contract( str_contains( $catalogue, 'showEvents' ) && str_contains( $course_grid, 'View Event' ), 'catalogue cannot filter or label events' );
assert_lms_event_contract( str_contains( $course_labels, "const isEvent = course?.type === 'event'" ) && str_contains( $course_labels, 'Event Recordings' ), 'event detail view lacks event-specific UX' );

assert_lms_event_contract( str_contains( $library_sync, "[ 'course', 'webinar', 'event-recording' ] as \$type" ), 'legacy Library sync/import flattens events to courses' );
assert_lms_event_contract( str_contains( $course_import, "=== 'event-recording'" ) && str_contains( $course_import, "\$type = 'event'" ), 'event recordings cannot round-trip from the Library' );
assert_lms_event_contract( 1 === preg_match( "/if \\( 'event' === \\\$type \\) \\{?\\s*return 'event-recording'/", $projection ), 'revisioned Library projection flattens events to courses' );
assert_lms_event_contract( str_contains( $projection, "\$course, \$course, 'course'" ), 'event root projection loses its LMS course entity identity' );

assert_lms_event_contract( str_contains( $identity, "['webinar', 'event'].includes(courseType || '')" ), 'new event contributors do not default to speakers' );
assert_lms_event_contract( str_contains( $controller, "[ 'webinar', 'event' ]" ), 'legacy event contributors do not default to speakers' );

echo "LMS event type contract test passed.\n";
