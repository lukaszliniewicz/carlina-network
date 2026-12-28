<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class IARF_LMS_Zoom_Service {
    public function preflight() {
        return new WP_Error( 'zoom_auth_required', 'Zoom credentials are invalid.', [
            'status' => 409,
            'retryable' => false,
            'integration' => 'zoom',
        ] );
    }
}

$GLOBALS['zoom_defer_published_snapshot'] = [];
final class IARF_LMS_Publication_Service {
    public function get_last_published_snapshot( $course_id ) {
        return $GLOBALS['zoom_defer_published_snapshot'];
    }
}

function assert_zoom_defer_safety( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS Zoom defer safety test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';

$GLOBALS['zoom_defer_published_snapshot'] = [
    'syllabus' => [
        [
            'id' => 135,
            'parent_id' => 0,
            'zoom_mode' => 'generated',
            'zoom_meeting_id' => '9988',
            'start_date' => '2030-09-01 16:00:00',
        ],
    ],
];

$service = new IARF_Course_Service();
$disabled = $service->validate_publication_integrations( 74, [
    'course' => [ 'id' => 74 ],
    'syllabus' => [
        [
            'id' => 135,
            'parent_id' => 0,
            'zoom_mode' => 'none',
            'zoom_meeting_id' => '',
            'start_date' => '2030-09-01 16:00:00',
        ],
    ],
], 'defer' );
assert_zoom_defer_safety( is_wp_error( $disabled ) && 'zoom_defer_unsafe' === $disabled->get_error_code(), 'disabling an owned meeting was accepted while Zoom cleanup was unavailable' );
assert_zoom_defer_safety( 'none' === ( $disabled->get_error_data()['requested_zoom_mode'] ?? '' ), 'unsafe disablement did not identify the requested Zoom mode' );

$deleted = $service->validate_publication_integrations( 74, [
    'course' => [ 'id' => 74 ],
    'syllabus' => [],
], 'defer' );
assert_zoom_defer_safety( is_wp_error( $deleted ) && 'zoom_defer_unsafe' === $deleted->get_error_code(), 'deleting an owned meeting was accepted while Zoom cleanup was unavailable' );
assert_zoom_defer_safety( 'deleted' === ( $deleted->get_error_data()['requested_zoom_mode'] ?? '' ), 'unsafe deletion did not identify the missing candidate row' );

$retained = $service->validate_publication_integrations( 74, [
    'course' => [ 'id' => 74 ],
    'syllabus' => [
        [
            'id' => 135,
            'parent_id' => 0,
            'zoom_mode' => 'generated',
            'zoom_meeting_id' => '9988',
            'start_date' => '2030-09-01 16:00:00',
        ],
    ],
], 'defer' );
assert_zoom_defer_safety( is_array( $retained ) && ! empty( $retained['zoom']['deferred'] ), 'retaining generated-meeting intent was not allowed under explicit deferral' );

$required = $service->validate_publication_integrations( 74, [
    'course' => [ 'id' => 74 ],
    'syllabus' => [
        [
            'id' => 135,
            'parent_id' => 0,
            'zoom_mode' => 'generated',
            'zoom_meeting_id' => '9988',
            'start_date' => '2030-09-01 16:00:00',
        ],
    ],
], 'required' );
assert_zoom_defer_safety( is_wp_error( $required ) && 'zoom_auth_required' === $required->get_error_code(), 'required policy did not reject failed Zoom authentication' );

echo "LMS Zoom defer safety test passed.\n";
