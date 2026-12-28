<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_policy_activity_meta'] = [];
$GLOBALS['iarf_policy_activities'] = [];

class IARF_Meeting_Notification_Policy_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $meetings = [];
    public $participants = [];
    public $fail_meeting_read = false;
    public $fail_participant_read = false;

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback( '/(?<!%)%([di])/', static function( $match ) use ( $args, &$index ) {
            $value = $args[ $index ] ?? null;
            $index++;
            return 'i' === $match[1] ? (string) $value : (string) (int) $value;
        }, $query );
    }

    public function get_row( $query ) {
        $this->last_error = '';
        if ( $this->fail_meeting_read ) {
            $this->last_error = 'meeting read failed';
            return null;
        }

        if ( ! preg_match( '/WHERE id = (\d+)/', $query, $meeting_match ) ) return null;
        $meeting_id = (int) $meeting_match[1];
        $meeting = $this->meetings[ $meeting_id ] ?? null;
        if ( ! $meeting ) return null;

        if ( preg_match( '/AND group_id = (\d+)/', $query, $group_match ) && (int) $meeting['group_id'] !== (int) $group_match[1] ) {
            return null;
        }
        return (object) $meeting;
    }

    public function get_col( $query ) {
        $this->last_error = '';
        if ( $this->fail_participant_read ) {
            $this->last_error = 'participant read failed';
            return null;
        }

        preg_match( '/meeting_id = (\d+)/', $query, $meeting_match );
        preg_match( '/group_id = (\d+)/', $query, $group_match );
        $meeting_id = (int) ( $meeting_match[1] ?? 0 );
        $group_id = (int) ( $group_match[1] ?? 0 );
        $eligible_statuses = [ 'invited', 'accepted', 'active' ];
        $user_ids = [];
        foreach ( $this->participants as $participant ) {
            if ( (int) $participant['meeting_id'] !== $meeting_id || (int) $participant['group_id'] !== $group_id ) continue;
            if ( ! in_array( strtolower( (string) $participant['status'] ), $eligible_statuses, true ) ) continue;
            $user_ids[] = $participant['user_id'];
        }
        return $user_ids;
    }
}

class BP_Activity_Activity {
    public $id = 0;
    public $item_id = 0;
    public $component = '';
    public $type = '';

    public function __construct( $activity_id ) {
        $activity_id = (int) $activity_id;
        $record = $GLOBALS['iarf_policy_activities'][ $activity_id ] ?? [];
        $this->id = $activity_id;
        $this->item_id = (int) ( $record['item_id'] ?? 0 );
        $this->component = (string) ( $record['component'] ?? '' );
        $this->type = (string) ( $record['type'] ?? '' );
    }
}

function bp_activity_get_meta( $activity_id, $key, $single = false ) {
    return $GLOBALS['iarf_policy_activity_meta'][ (int) $activity_id ][ $key ] ?? '';
}

function assert_meeting_notification_policy( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting notification policy test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new IARF_Meeting_Notification_Policy_WPDB();
$GLOBALS['wpdb']->meetings = [
    601 => [ 'id' => 601, 'group_id' => 20 ],
    602 => [ 'id' => 602, 'group_id' => 20, 'notification_audience' => 'selected' ],
    603 => [ 'id' => 603, 'group_id' => 20, 'notification_audience' => 'selected' ],
];
$GLOBALS['wpdb']->participants = [
    [ 'meeting_id' => 602, 'group_id' => 20, 'user_id' => 3, 'status' => 'active' ],
    [ 'meeting_id' => 602, 'group_id' => 20, 'user_id' => 4, 'status' => 'invited' ],
    [ 'meeting_id' => 602, 'group_id' => 20, 'user_id' => 5, 'status' => 'accepted' ],
    [ 'meeting_id' => 602, 'group_id' => 20, 'user_id' => 6, 'status' => 'declined' ],
    [ 'meeting_id' => 602, 'group_id' => 20, 'user_id' => 7, 'status' => 'removed' ],
];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/audience.php';

assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 601, [ 3, 2, 3, 0, -8 ] ) === [ 3, 2 ],
    'legacy meetings with no audience field must keep positive unique candidates'
);
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 602, [ 2, 3, 4, 5, 3, 6, 7, 0 ] ) === [ 3, 4, 5 ],
    'selected meetings must intersect candidates with invited, accepted, and active participant IDs'
);
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 603, [ 2, 3, 4 ] ) === [],
    'an empty selected participant set must fail closed'
);
assert_meeting_notification_policy(
    ! IARF_Meeting_Notification_Policy::allows( 602, 2 ) && IARF_Meeting_Notification_Policy::allows( 602, 3 ),
    'allows must reflect the canonical meeting audience'
);
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 602, [ 3, 4 ], 21 ) === [],
    'a group mismatch must fail closed'
);
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 999, [ 3, 4 ] ) === [],
    'a missing canonical meeting must fail closed'
);

$GLOBALS['wpdb']->fail_meeting_read = true;
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 602, [ 3, 4 ] ) === [],
    'an unreadable canonical meeting must fail closed'
);
$GLOBALS['wpdb']->fail_meeting_read = false;
$GLOBALS['wpdb']->fail_participant_read = true;
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter( 602, [ 3, 4 ] ) === [],
    'an unreadable participant set must fail closed'
);
$GLOBALS['wpdb']->fail_participant_read = false;

$GLOBALS['iarf_policy_activities'][700] = [ 'component' => 'groups', 'item_id' => 20, 'type' => 'activity_update' ];
$GLOBALS['iarf_policy_activities'][701] = [ 'item_id' => 700, 'type' => 'activity_comment' ];
$GLOBALS['iarf_policy_activity_meta'][700]['iarf_meeting_id'] = 602;
assert_meeting_notification_policy(
    IARF_Meeting_Notification_Policy::filter_for_activity( 701, [ 2, 3, 4, 5 ] ) === [ 3, 4, 5 ],
    'a reply must resolve the root activity meeting and group scope'
);

echo "Meeting notification policy test passed.\n";
