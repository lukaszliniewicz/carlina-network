<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php' );
$course = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$course_drafts = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$course_deletion = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );
$projection = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$import = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php' );
$access = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
if ( false === $service || false === $course || false === $course_drafts || false === $course_deletion || false === $projection || false === $import || false === $access || false === $loader ) {
    fwrite( STDERR, "Cannot read LMS course-image media sources.\n" );
    exit( 1 );
}

function assert_course_image_media_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS course-image media contract failed: {$message}\n" );
        exit( 1 );
    }
}

$checks = [
    'loader registers the course-image lifecycle' => str_contains( $loader, 'IARF_LMS_Course_Image_Media_Service::register_hooks()' ),
    'working and published images use distinct roles' => str_contains( $service, "const WORKING_ROLE = 'image_working'" )
        && str_contains( $service, "const PUBLISHED_ROLE = 'image_published'" ),
    'working image grants remain private' => preg_match( "/WORKING_ROLE,[\\s\\S]{0,180}'visibility'\\s*=>\\s*'user_private'/", $service ) === 1,
    'published snapshot image grants are public' => preg_match( "/PUBLISHED_ROLE,[\\s\\S]{0,180}'visibility'\\s*=>\\s*'public'/", $service ) === 1,
    'published identity comes from the immutable revision payload' => str_contains( $service, "\$payload['course']['image_attachment_id']" )
        && str_contains( $service, "'published' === (string) \$revision->revision_state" ),
    'stale course references are revoked' => str_contains( $service, 'IARF_Media_Registry::delete_reference' ),
    'future course writes trigger reconciliation' => str_contains( $course, "do_action( 'iarf_lms_course_created'" )
        && str_contains( $course_drafts, "do_action( 'iarf_lms_course_updated'" )
        && str_contains( $course_deletion, "do_action( 'iarf_lms_course_deleted'" ),
    'publication promotion triggers reconciliation' => str_contains( $service, "'iarf_lms_course_revision_published'" ),
    'managed images use canonical opaque delivery' => str_contains( $service, "IARF_Media_Delivery_Service::url_for( \$object, 'original' )" ),
    'managed delivery refuses raw-path downgrade' => str_contains( $service, 'downgrade to a raw protected upload URL' ),
    'course hydration delegates to canonical delivery' => str_contains( $projection, 'IARF_LMS_Course_Image_Media_Service::delivery_fields' ),
    'course hydration clears inaccessible protected URLs' => str_contains( $projection, "Never expose a protected app-media upload path" ),
    'import responses delegate to canonical delivery' => substr_count( $import, 'IARF_LMS_Course_Image_Media_Service::delivery_fields' ) >= 2,
    'working references authorize only LMS collaborators' => str_contains( $access, 'IARF_LMS_Access_Policy::can_work_with_course_id' ),
    'reconciliation is operable through an explicit write command' => str_contains( $service, "WP_CLI::add_command( 'iarf-lms course-image-media'" )
        && str_contains( $service, "\$write = ! empty( \$assoc_args['write'] )" ),
];

foreach ( $checks as $message => $passed ) {
    assert_course_image_media_contract( (bool) $passed, $message );
}

echo 'LMS course-image media contract passed (' . count( $checks ) . " checks).\n";
