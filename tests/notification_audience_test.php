<?php

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_activity_meta'] = [];
$GLOBALS['iarf_test_group_members'] = [ 25 => [ 2, 3, 4, 5 ] ];
$GLOBALS['iarf_test_activities'] = [];

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code, $message, $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}

class IARF_Notification_Audience_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $meetings = [
        61 => [ 'id' => 61, 'group_id' => 25, 'notification_audience' => 'selected' ],
        62 => [ 'id' => 62, 'group_id' => 25, 'notification_audience' => 'selected' ],
    ];
    public $participants = [
        [ 'meeting_id' => 61, 'group_id' => 25, 'user_id' => 3, 'status' => 'invited' ],
        [ 'meeting_id' => 62, 'group_id' => 25, 'user_id' => 3, 'status' => 'active' ],
        [ 'meeting_id' => 62, 'group_id' => 25, 'user_id' => 4, 'status' => 'accepted' ],
    ];
    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback( '/(?<!%)%([di])/', static function( $match ) use ( $args, &$index ) {
            $value = $args[ $index ] ?? null;
            $index++;
            return 'i' === $match[1] ? (string) $value : (string) (int) $value;
        }, $query );
    }
    public function get_row( $query ) {
        if ( strpos( $query, 'wp_iarf_group_meetings' ) !== false ) {
            $this->last_error = '';
            if ( ! preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) return null;
            $meeting = $this->meetings[ (int) $matches[1] ] ?? null;
            if ( ! $meeting ) return null;
            if ( preg_match( '/AND group_id = (\d+)/', $query, $group_match ) && (int) $meeting['group_id'] !== (int) $group_match[1] ) return null;
            return (object) $meeting;
        }
        return strpos( $query, 'WHERE id = 77' ) !== false ? (object) [ 'id' => 77, 'status' => 'published', 'published_revision_id' => 1, 'access_mode' => 'enrollment', 'manager_user_id' => 0, 'instructor_id' => 2 ] : null;
    }
    public function get_col( $query ) {
        $this->last_error = '';
        preg_match( '/meeting_id = (\d+)/', $query, $meeting_match );
        preg_match( '/group_id = (\d+)/', $query, $group_match );
        $meeting_id = (int) ( $meeting_match[1] ?? 0 );
        $group_id = (int) ( $group_match[1] ?? 0 );
        $user_ids = [];
        foreach ( $this->participants as $participant ) {
            if ( (int) $participant['meeting_id'] !== $meeting_id || (int) $participant['group_id'] !== $group_id ) continue;
            if ( ! in_array( strtolower( (string) $participant['status'] ), [ 'invited', 'accepted', 'active' ], true ) ) continue;
            $user_ids[] = $participant['user_id'];
        }
        return $user_ids;
    }
    public function get_var( $query ) {
        return strpos( $query, 'course_id = 77' ) !== false && strpos( $query, 'user_id = 3' ) !== false ? 'active' : null;
    }
}

class BP_Activity_Activity {
    public $id = 0;
    public $item_id = 0;
    public $component = '';
    public $type = '';

    public function __construct( $activity_id ) {
        $activity_id = (int) $activity_id;
        $activity = $GLOBALS['iarf_test_activities'][ $activity_id ] ?? [];
        $this->id = $activity_id;
        $this->item_id = (int) ( $activity['item_id'] ?? 0 );
        $this->component = (string) ( $activity['component'] ?? '' );
        $this->type = (string) ( $activity['type'] ?? '' );
    }
}

function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function get_userdata( $user_id ) {
    if ( (int) $user_id === 99 ) return false;
    return (object) [ 'ID' => (int) $user_id, 'user_status' => 0, 'spam' => 0, 'deleted' => 0 ];
}
function user_can( $user_id, $capability ) { return false; }
function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['iarf_test_group_members'][ (int) $group_id ] ?? [], true );
}
function groups_is_user_admin( $user_id, $group_id ) { return false; }
function groups_is_user_mod( $user_id, $group_id ) { return false; }
function bp_activity_get_meta( $activity_id, $key, $single = false ) {
    return $GLOBALS['iarf_test_activity_meta'][ (int) $activity_id ][ $key ] ?? '';
}
function bp_activity_update_meta( $activity_id, $key, $value ) {
    $GLOBALS['iarf_test_activity_meta'][ (int) $activity_id ][ $key ] = $value;
    return true;
}
function bp_activity_delete_meta( $activity_id, $key ) {
    unset( $GLOBALS['iarf_test_activity_meta'][ (int) $activity_id ][ $key ] );
    return true;
}

function assert_notification_audience( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Notification audience test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new IARF_Notification_Audience_WPDB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/audience.php';

$normalized = iarf_notification_normalize_audience( [ 'mode' => 'only', 'user_ids' => [ '4', 3, 4, 0 ] ] );
assert_notification_audience( $normalized['mode'] === 'only' && $normalized['user_ids'] === [ 3, 4 ], 'audience IDs must be unique, numeric, sorted, and nonzero' );

$validated = iarf_notification_validate_audience( [ 'mode' => 'only', 'user_ids' => [ 2, 3 ] ], 2, 25, 'Topic' );
assert_notification_audience( ! ( $validated instanceof WP_Error ), 'valid group members must be accepted' );
assert_notification_audience( $validated['user_ids'] === [ 3 ], 'the actor must be removed from the selected audience' );

$invalid = iarf_notification_validate_audience( [ 'mode' => 'except', 'user_ids' => [ 99 ] ], 2, 25, 'Topic' );
assert_notification_audience( $invalid instanceof WP_Error && $invalid->code === 'invalid_notification_audience_members', 'inactive or inaccessible users must be rejected' );

$course_valid = iarf_notification_validate_audience( [ 'mode' => 'only', 'user_ids' => [ 3 ] ], 2, 0, '', 0, 77 );
assert_notification_audience( ! ( $course_valid instanceof WP_Error ), 'enrolled course recipients must be accepted' );
$course_invalid = iarf_notification_validate_audience( [ 'mode' => 'only', 'user_ids' => [ 4 ] ], 2, 0, '', 0, 77 );
assert_notification_audience( $course_invalid instanceof WP_Error, 'non-enrolled course recipients must be rejected' );

$GLOBALS['iarf_test_activities'][51] = [ 'component' => 'groups', 'item_id' => 25, 'type' => 'activity_update' ];
$GLOBALS['iarf_test_activities'][52] = [ 'component' => 'groups', 'item_id' => 25, 'type' => 'activity_update' ];
$GLOBALS['iarf_test_activity_meta'][51]['iarf_meeting_id'] = 61;
$GLOBALS['iarf_test_activity_meta'][52]['iarf_meeting_id'] = 62;
assert_notification_audience(
    iarf_notification_filter_audience_candidates( 51, [ 2, 3, 4 ], true, true ) === [ 3 ],
    'force-notify-all must still respect selected meeting participants'
);
iarf_notification_save_activity_audience( 52, [ 'mode' => 'only', 'user_ids' => [ 3, 4, 5 ] ], 2 );
assert_notification_audience(
    iarf_notification_filter_audience_candidates( 52, [ 2 ], false, true ) === [ 3, 4 ],
    '@only replacement must be intersected with selected meeting participants'
);
assert_notification_audience(
    iarf_notification_filter_audience_candidates( 53, [ 2, 3, 2, 0 ], true, true ) === [ 2, 3 ],
    'non-meeting force-notify-all must retain its existing bypass behavior'
);

iarf_notification_save_activity_audience( 41, [ 'mode' => 'only', 'user_ids' => [ 3, 5 ] ], 2 );
assert_notification_audience( iarf_notification_filter_audience_candidates( 41, [ 2, 3, 4 ], false, true ) === [ 3, 5 ], '@only must replace the natural audience for main deliveries' );
assert_notification_audience( iarf_notification_filter_audience_candidates( 41, [ 2, 3, 4 ], false, false ) === [ 3 ], '@only must intersect mention candidates' );
assert_notification_audience( iarf_notification_filter_audience_candidates( 41, [ 2, 3, 4 ], true, true ) === [ 2, 3, 4 ], 'Notify All must bypass selective audience rules' );

iarf_notification_save_activity_audience( 42, [ 'mode' => 'except', 'user_ids' => [ 3, 5 ] ], 2 );
assert_notification_audience( iarf_notification_filter_audience_candidates( 42, [ 2, 3, 4, 5 ], true, true ) === [ 2, 3, 4, 5 ], 'Notify All must bypass non-meeting @except rules' );
assert_notification_audience( iarf_notification_filter_audience_candidates( 42, [ 2, 3, 4, 5 ], false, true ) === [ 2, 4 ], '@except must remove selected users' );

echo "Notification audience test passed.\n";
