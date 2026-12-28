<?php

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['iarf_test_site_timezone'] = 'Europe/Warsaw';

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code, $message, $data = array() ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function get_current_user_id() {
    return 7;
}

function groups_get_group( $args ) {
    return (object) array( 'id' => (int) ( $args['group_id'] ?? 0 ) );
}

function wp_timezone_string() {
    return $GLOBALS['iarf_test_site_timezone'];
}

function add_filter() {
    return true;
}

function assert_timezone_validation( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $plugin_root . '/inc/helpers.php';
require_once $plugin_root . '/inc/services/class-polls-service.php';
require_once $plugin_root . '/inc/services/class-meetings-service.php';

assert_timezone_validation( iarf_is_valid_iana_timezone( 'UTC' ), 'UTC should be valid' );
assert_timezone_validation( iarf_is_valid_iana_timezone( 'Europe/Warsaw' ), 'canonical IANA identifiers should be valid' );
// Some systems keep the older names in a package of their own, and PHP does not know them without it.
assert_timezone_validation( iarf_is_valid_iana_timezone( 'US/Eastern' ) === ( false !== @timezone_open( 'US/Eastern' ) ), 'a stored older name should remain valid wherever PHP knows it' );
assert_timezone_validation( iarf_is_valid_iana_timezone( 'Etc/GMT+5' ), 'IANA Etc zones should remain valid' );
assert_timezone_validation( ! iarf_is_valid_iana_timezone( '+02:00' ), 'fixed offsets must not satisfy the IANA contract' );
assert_timezone_validation( ! iarf_is_valid_iana_timezone( 'Made/Up' ), 'arbitrary timezone text must be rejected' );

assert_timezone_validation( 'Europe/Warsaw' === iarf_default_iana_timezone(), 'valid site timezone should be the default' );
$GLOBALS['iarf_test_site_timezone'] = '+02:00';
assert_timezone_validation( 'UTC' === iarf_default_iana_timezone(), 'fixed-offset site setting should safely fall back to UTC' );

$polls = new IARF_Polls_Service();
$poll_result = $polls->create_scheduler_poll(
    array(
        'title' => 'Timezone validation',
        'settings' => array( 'timezone' => '+02:00' ),
        'poll_options' => array( array( 'date' => '2026-08-10', 'time' => '10:00' ) ),
    ),
    7
);
assert_timezone_validation( $poll_result instanceof WP_Error, 'poll service should reject an invalid timezone before writing' );
assert_timezone_validation( 'invalid_timezone' === $poll_result->get_error_code(), 'poll service should return the timezone error code' );
assert_timezone_validation( 400 === $poll_result->get_error_data()['status'], 'poll service should return HTTP 400 metadata' );

class IARF_Test_Meetings_Service extends IARF_Meetings_Service {
    public function can_manage_group_meetings( $group_id, $user_id = null ) {
        return true;
    }
}

$meetings = new IARF_Test_Meetings_Service();
$meeting_result = $meetings->create_meeting(
    12,
    array(
        'title' => 'Timezone validation',
        'start_at' => '2026-08-10T10:00:00Z',
        'timezone' => '+02:00',
    )
);
assert_timezone_validation( $meeting_result instanceof WP_Error, 'meeting service should reject an invalid timezone before writing' );
assert_timezone_validation( 'invalid_timezone' === $meeting_result->get_error_code(), 'meeting service should return the timezone error code' );
assert_timezone_validation( 400 === $meeting_result->get_error_data()['status'], 'meeting service should return HTTP 400 metadata' );

$meeting_source = file_get_contents( $plugin_root . '/inc/services/class-meetings-service.php' );
$poll_source = file_get_contents( $plugin_root . '/inc/services/class-polls-service.php' );
assert_timezone_validation(
    substr_count( $meeting_source, "iarf_is_valid_iana_timezone( \$timezone )" ) >= 2,
    'meeting create and update writes should both validate timezone'
);
assert_timezone_validation(
    substr_count( $poll_source, "iarf_is_valid_iana_timezone( \$timezone )" ) >= 2,
    'poll create and update writes should both validate timezone'
);

fwrite( STDOUT, "Timezone validation tests passed.\n" );
