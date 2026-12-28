<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function assert_library_sync( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS/library sync contract test failed: {$message}\n" );
        exit( 1 );
    }
}

$course_service = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$snapshot = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-write-snapshot.php' );
$course_import = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-library-import-service.php' );
$installer = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );

assert_library_sync( preg_match( "/'sort_order'\\s*=>\\s*\\(int\\)\\s*\\\$occurrence_index/", $course_import ) === 1, 'imported occurrences need deterministic sort_order values' );
assert_library_sync( preg_match( "/\\\$occ\\['auxiliary'\\]\\s*\\?\\?\\s*(?:\\[\\]|array\\(\\s*\\))/", $course_import ) === 1, 'occurrence materials are not imported' );
assert_library_sync( preg_match( '/ORDER BY syllabus_id ASC, sort_order ASC, id ASC/', $snapshot ) === 1, 'material reads do not preserve replacement order' );
assert_library_sync( preg_match( '/sort_order int\(11\) DEFAULT 0/', $installer ) === 1, 'attachment order is not persisted in the LMS schema' );

echo "LMS/library sync contract test passed.\n";
