<?php
/** The picture of an event for search engines: a library picture by its address, an uploaded one by its attachment, and only while it is public. */
define( 'ABSPATH', __DIR__ . '/' );
function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function apply_filters( $tag, $value, ...$args ) { return $value; }
function wp_get_attachment_url( $id ) { return 7 === (int) $id ? 'https://example.test/uploads/retreat.jpg' : false; }

$includes = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/';
require_once $includes . 'class-iarf-cal-helpers.php';
require_once $includes . 'class-iarf-cal-seo.php';

$checks = 0;
function seo_image_check( array $event, string $url, int $attachment, string $message ): void {
    global $checks;
    $checks++;
    $got = iarf_cal_event_seo_image( (object) ( $event + [ 'id' => 1, 'status' => 'approved', 'working_group_id' => 0, 'allowed_users' => '' ] ) );
    if ( [ 'url' => $url, 'attachment_id' => $attachment ] !== $got ) {
        fwrite( STDERR, "FAIL: {$message} " . json_encode( $got ) . "\n" );
        exit( 1 );
    }
}

seo_image_check( [ 'image_url' => 'https://example.test/library.jpg', 'image_id' => 0 ], 'https://example.test/library.jpg', 0, 'A library picture is given by its address.' );
seo_image_check( [ 'image_url' => '', 'image_id' => 7 ], 'https://example.test/uploads/retreat.jpg', 7, 'An uploaded picture of a public event is given by its attachment.' );
seo_image_check( [ 'image_url' => '', 'image_id' => 7, 'working_group_id' => 42 ], '', 0, 'The picture of a group event stays out.' );
seo_image_check( [ 'image_url' => '', 'image_id' => 7, 'status' => 'pending' ], '', 0, 'The picture of a waiting event stays out.' );
seo_image_check( [ 'image_url' => '', 'image_id' => 7, 'allowed_users' => '3,4' ], '', 0, 'The picture of a restricted event stays out.' );
seo_image_check( [ 'image_url' => '', 'image_id' => 9 ], '', 0, 'A missing attachment gives no picture.' );
seo_image_check( [], '', 0, 'An event without a picture has none.' );

echo "Event picture for search engines checks passed ({$checks} assertions).\n";
