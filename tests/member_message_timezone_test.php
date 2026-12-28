<?php
/**
 * The time zone used for times in a member's emails and push messages:
 * canonical names, Calendar > legacy meta > last visit > UTC, and clearing the
 * Calendar zone.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['message_timezone_meta'] = array();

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
}

function add_filter() {
    return true;
}

function absint( $value ) {
    return abs( (int) $value );
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function wp_list_pluck( $list, $field ) {
    return array_map( static function ( $item ) use ( $field ) {
        return $item[ $field ];
    }, $list );
}

function rest_sanitize_boolean( $value ) {
    return (bool) $value;
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function get_userdata( $user_id ) {
    return false;
}

function get_user_meta( $user_id, $key, $single = false ) {
    return $GLOBALS['message_timezone_meta'][ (int) $user_id ][ $key ] ?? '';
}

function update_user_meta( $user_id, $key, $value ) {
    $GLOBALS['message_timezone_meta'][ (int) $user_id ][ $key ] = $value;
    return true;
}

function delete_user_meta( $user_id, $key ) {
    unset( $GLOBALS['message_timezone_meta'][ (int) $user_id ][ $key ] );
    return true;
}

function assert_message_timezone( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function saved_calendar( $timezone, $revision = 1 ) {
    return array( 'schema_version' => 1, 'revision' => $revision, 'timezone' => $timezone );
}

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $plugin_root . '/inc/helpers.php';
require_once $plugin_root . '/inc/services/class-personal-calendar-reminder-service.php';
require_once $plugin_root . '/inc/services/class-personal-calendar-preferences-service.php';

// --- Canonical names ---
$canonical = array(
    'Asia/Calcutta' => 'Asia/Kolkata',
    'Europe/London' => 'Europe/London',
    ' Europe/London ' => 'Europe/London',
    'UTC' => 'UTC',
    'Etc/UTC' => 'UTC',
    '+02:00' => '',
    'UTC+2' => '',
    'GMT-5' => '',
    'Not/AZone' => '',
    '' => '',
    str_repeat( 'A', 65 ) => '',
);
foreach ( $canonical as $given => $expected ) {
    $actual = iarf_canonical_iana_timezone( (string) $given );
    assert_message_timezone( $expected === $actual, "'{$given}' should canonicalise to '{$expected}', got '{$actual}'" );
}

// --- Aliases PHP does not know ---
// PHP on the system time zone database refuses retired
// aliases that browsers still send; ICU's alias group supplies the listed name.
$equivalents = array(
    'Asia/Calcutta' => 'Asia/Kolkata',
    'Europe/Kiev' => 'Europe/Kyiv',
    'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
    'Europe/London' => 'Europe/London',
    'Not/AZone' => '',
    'GMT+02:00' => '',
);
foreach ( $equivalents as $given => $expected ) {
    $actual = iarf_listed_timezone_equivalent( $given );
    assert_message_timezone( $expected === $actual, "'{$given}' should resolve through ICU to '{$expected}', got '{$actual}'" );
}

// --- Precedence: saved Calendar zone > legacy meta (unsaved Calendar) > device > UTC ---
$meta_key = IARF_Personal_Calendar_Preferences_Service::META_KEY;
$GLOBALS['message_timezone_meta'] = array(
    1 => array( $meta_key => saved_calendar( 'Asia/Tokyo' ), 'timezone_string' => 'Europe/Paris', 'iarf_network_device_timezone' => 'Europe/London' ),
    2 => array( 'timezone_string' => 'Asia/Calcutta', 'iarf_network_device_timezone' => 'Europe/London' ),
    3 => array( $meta_key => saved_calendar( '', 0 ), 'timezone_string' => 'America/New_York', 'iarf_network_device_timezone' => 'Europe/London' ),
    4 => array( 'iarf_network_device_timezone' => 'Europe/London' ),
    5 => array( $meta_key => saved_calendar( '' ), 'timezone_string' => 'Asia/Tokyo', 'iarf_network_device_timezone' => 'Europe/London' ),
    6 => array( $meta_key => saved_calendar( '' ), 'timezone_string' => 'Asia/Tokyo' ),
    7 => array( 'timezone_string' => '+02:00', 'iarf_network_device_timezone' => 'Asia/Calcutta' ),
    8 => array( 'iarf_network_device_timezone' => 'Not/AZone' ),
);
$expectations = array(
    1 => array( 'zone' => 'Asia/Tokyo', 'source' => 'calendar' ),
    2 => array( 'zone' => 'Asia/Kolkata', 'source' => 'calendar' ),
    3 => array( 'zone' => 'America/New_York', 'source' => 'calendar' ),
    4 => array( 'zone' => 'Europe/London', 'source' => 'device' ),
    5 => array( 'zone' => 'Europe/London', 'source' => 'device' ),
    6 => array( 'zone' => 'UTC', 'source' => 'utc' ),
    7 => array( 'zone' => 'Asia/Kolkata', 'source' => 'device' ),
    8 => array( 'zone' => 'UTC', 'source' => 'utc' ),
    0 => array( 'zone' => 'UTC', 'source' => 'utc' ),
);
$reasons = array(
    1 => 'a saved Calendar zone wins over legacy and device zones',
    2 => 'legacy timezone_string counts while the Calendar has never been saved',
    3 => 'a revision-0 Calendar document counts as never saved',
    4 => 'the device zone applies without a Calendar zone',
    5 => 'a Calendar saved without a zone ignores a stale timezone_string',
    6 => 'with no usable zone, messages use UTC',
    7 => 'invalid legacy values are skipped and device aliases canonicalised',
    8 => 'an invalid device zone falls back to UTC',
    0 => 'a signed-out recipient uses UTC',
);
foreach ( $expectations as $user_id => $expected ) {
    $actual = iarf_member_message_timezone( $user_id );
    assert_message_timezone( $expected === $actual, $reasons[ $user_id ] . ' (user ' . $user_id . ': ' . json_encode( $actual ) . ')' );
}

// --- Clearing the Calendar zone deletes timezone_string; the device zone stays ---
$service = new IARF_Personal_Calendar_Preferences_Service();
$GLOBALS['message_timezone_meta'][20] = array( 'iarf_network_device_timezone' => 'Europe/London' );
$saved = $service->update_preferences( 20, array( 'expected_revision' => 0, 'timezone' => 'Asia/Tokyo' ) );
assert_message_timezone( is_array( $saved ) && 'Asia/Tokyo' === $saved['timezone'], 'saving a Calendar zone should succeed' );
assert_message_timezone( 'Asia/Tokyo' === get_user_meta( 20, 'timezone_string', true ), 'saving a Calendar zone still writes timezone_string' );
assert_message_timezone( array( 'zone' => 'Asia/Tokyo', 'source' => 'calendar' ) === iarf_member_message_timezone( 20 ), 'the saved Calendar zone is used for messages' );

$cleared = $service->update_preferences( 20, array( 'expected_revision' => 1, 'timezone' => '' ) );
assert_message_timezone( is_array( $cleared ) && '' === $cleared['timezone'], 'clearing the Calendar zone should succeed' );
assert_message_timezone( ! array_key_exists( 'timezone_string', $GLOBALS['message_timezone_meta'][20] ), 'clearing the Calendar zone deletes timezone_string' );
assert_message_timezone( 'Europe/London' === get_user_meta( 20, 'iarf_network_device_timezone', true ), 'clearing the Calendar zone leaves the device zone alone' );
assert_message_timezone( array( 'zone' => 'Europe/London', 'source' => 'device' ) === iarf_member_message_timezone( 20 ), 'after clearing, messages use the device zone' );

$GLOBALS['message_timezone_meta'][20]['timezone_string'] = 'Asia/Tokyo';
$service->update_preferences( 20, array( 'expected_revision' => 2, 'conflict_warnings' => false ) );
assert_message_timezone( 'Asia/Tokyo' === get_user_meta( 20, 'timezone_string', true ), 'saving other preferences with no zone change leaves timezone_string alone' );

fwrite( STDOUT, "Member message timezone tests passed.\n" );
