<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );

class IARF_Scheduling_Poll_Recipient_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $polls = [];
    public $meetings = [];
    public $participants = [];
    public $events = [];
    public $rollup_events = [];
    public $fail_poll_read = false;
    public $fail_meeting_read = false;
    public $updates = [];
    public $queries = [];
    public $poll_status_reads = 0;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $arg_index = 0;
        return preg_replace_callback( '/(?<!%)%([dsi])/', static function ( $matches ) use ( $args, &$arg_index ) {
            $value = $args[ $arg_index++ ] ?? '';
            if ( 'i' === $matches[1] ) return (string) $value;
            return 'd' === $matches[1] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $query );
    }

    public function get_row( $query ) {
        $this->last_error = '';
        if ( false !== strpos( $query, 'wp_iarf_polls' ) ) {
            if ( $this->fail_poll_read ) {
                $this->last_error = 'poll read failed';
                return null;
            }
            if ( ! preg_match( '/WHERE poll_id = (\d+)/', $query, $matches ) ) return null;
            $poll = $this->polls[ (int) $matches[1] ] ?? null;
            return $poll ? (object) $poll : null;
        }

        if ( false !== strpos( $query, 'wp_iarf_group_meetings' ) ) {
            if ( $this->fail_meeting_read ) {
                $this->last_error = 'meeting read failed';
                return null;
            }
            if ( ! preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) return null;
            $meeting = $this->meetings[ (int) $matches[1] ] ?? null;
            if ( ! $meeting ) return null;
            if ( preg_match( '/AND group_id = (\d+)/', $query, $group_match ) && (int) $meeting['group_id'] !== (int) $group_match[1] ) return null;
            return (object) $meeting;
        }

        if ( false !== strpos( $query, 'wp_iarf_scheduling_poll_response_events' ) ) {
            if ( ! preg_match( '/WHERE event_id = (\d+)/', $query, $matches ) ) return null;
            return $this->events[ (int) $matches[1] ] ?? null;
        }

        return null;
    }

    public function get_col( $query ) {
        $this->last_error = '';
        preg_match( '/meeting_id = (\d+)/', $query, $meeting_match );
        preg_match( '/group_id = (\d+)/', $query, $group_match );
        $meeting_id = (int) ( $meeting_match[1] ?? 0 );
        $group_id = (int) ( $group_match[1] ?? 0 );
        $eligible = [];
        foreach ( $this->participants as $participant ) {
            if ( (int) $participant['meeting_id'] !== $meeting_id || (int) $participant['group_id'] !== $group_id ) continue;
            if ( ! in_array( strtolower( (string) $participant['status'] ), [ 'invited', 'accepted', 'active' ], true ) ) continue;
            $eligible[] = $participant['user_id'];
        }
        return $eligible;
    }

    public function get_results( $query ) {
        return $this->rollup_events;
    }

    public function get_var( $query ) {
        if ( false !== strpos( $query, 'SELECT status FROM' ) ) {
            $this->poll_status_reads++;
            return 'open';
        }
        return null;
    }

    public function update( $table, $data, $where, $data_formats = [], $where_formats = [] ) {
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        return 1;
    }

    public function query( $query ) {
        $this->queries[] = $query;
        return 1;
    }
}

$GLOBALS['iarf_scheduling_poll_test_deliveries'] = [ 'preference_checks' => 0, 'push' => 0, 'in_app' => 0, 'email' => 0 ];

function current_time( $type, $gmt = false ) { return '2026-10-15 12:00:00'; }
function iarf_notification_scheduling_poll_organizer_channel_is_enabled( $user_id, $channel ) {
    $GLOBALS['iarf_scheduling_poll_test_deliveries']['preference_checks']++;
    return true;
}
function iarf_send_web_push( $user_id, $payload ) {
    $GLOBALS['iarf_scheduling_poll_test_deliveries']['push']++;
    return true;
}
function bp_notifications_add_notification( $notification ) {
    $GLOBALS['iarf_scheduling_poll_test_deliveries']['in_app']++;
    return 1;
}
function iarf_send_notification_email( $payload ) {
    $GLOBALS['iarf_scheduling_poll_test_deliveries']['email']++;
    return true;
}

function assert_scheduling_poll_recipient( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Scheduling poll recipient test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new IARF_Scheduling_Poll_Recipient_WPDB();
$GLOBALS['wpdb']->polls = [
    801 => [ 'poll_id' => 801, 'bp_group_id' => 20, 'meeting_id' => 501 ],
    802 => [ 'poll_id' => 802, 'bp_group_id' => 20, 'meeting_id' => 0 ],
    803 => [ 'poll_id' => 803, 'bp_group_id' => 20, 'meeting_id' => 502 ],
    804 => [ 'poll_id' => 804, 'bp_group_id' => 20, 'meeting_id' => 501 ],
];
$GLOBALS['wpdb']->meetings = [
    501 => [ 'id' => 501, 'group_id' => 20, 'notification_audience' => 'selected' ],
    502 => [ 'id' => 502, 'group_id' => 20, 'notification_audience' => 'group' ],
];
$GLOBALS['wpdb']->participants = [
    [ 'meeting_id' => 501, 'group_id' => 20, 'user_id' => 44, 'status' => 'active' ],
    [ 'meeting_id' => 501, 'group_id' => 20, 'user_id' => 99, 'status' => 'removed' ],
];
$GLOBALS['wpdb']->events = [
    71 => (object) [
        'event_id' => 71,
        'poll_id' => 801,
        'organizer_user_id' => 99,
        'actor_user_id' => 44,
        'participant_user_id' => 44,
        'participant_name' => 'Participant',
        'poll_title' => 'Poll',
        'bp_group_id' => 20,
        'meeting_id' => 501,
        'event_type' => 'created',
        'response_count' => 1,
    ],
];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-scheduling-poll-notification-service.php';

$eligibility = new ReflectionMethod( 'IARF_Scheduling_Poll_Notification_Service', 'organizer_is_eligible_for_poll' );
$eligibility->setAccessible( true );
assert_scheduling_poll_recipient( ! $eligibility->invoke( null, 801, 99 ), 'a removed organiser must be excluded from selected meeting notifications' );
assert_scheduling_poll_recipient( $eligibility->invoke( null, 801, 44 ), 'a current selected participant may receive organiser events' );
assert_scheduling_poll_recipient( $eligibility->invoke( null, 802, 99 ), 'standalone polls must bypass the meeting policy' );
assert_scheduling_poll_recipient( $eligibility->invoke( null, 803, 99 ), 'group-audience meetings must preserve organiser notifications' );
assert_scheduling_poll_recipient( ! $eligibility->invoke( null, 999, 99 ), 'a missing poll link must fail closed' );

$GLOBALS['wpdb']->fail_poll_read = true;
assert_scheduling_poll_recipient( ! $eligibility->invoke( null, 801, 99 ), 'an unreadable linked poll must fail closed' );
$GLOBALS['wpdb']->fail_poll_read = false;
$GLOBALS['wpdb']->fail_meeting_read = true;
assert_scheduling_poll_recipient( ! $eligibility->invoke( null, 801, 44 ), 'an unreadable canonical meeting must fail closed' );
$GLOBALS['wpdb']->fail_meeting_read = false;

IARF_Scheduling_Poll_Notification_Service::dispatch_event( 71 );
assert_scheduling_poll_recipient( $GLOBALS['iarf_scheduling_poll_test_deliveries'] === [ 'preference_checks' => 0, 'push' => 0, 'in_app' => 0, 'email' => 0 ], 'ineligible immediate events must stop before notification delivery setup' );
assert_scheduling_poll_recipient(
    count( $GLOBALS['wpdb']->updates ) === 1
        && isset( $GLOBALS['wpdb']->updates[0]['data']['immediate_dispatched_at'] ),
    'suppressed immediate events must be marked handled for the recovery sweep'
);

$GLOBALS['wpdb']->rollup_events = [ $GLOBALS['wpdb']->events[71] ];
IARF_Scheduling_Poll_Notification_Service::send_email_rollup( 99, 801 );
$batched_queries = array_values( array_filter(
    $GLOBALS['wpdb']->queries,
    static function ( $query ) { return false !== strpos( $query, 'SET email_batched_at' ); }
) );
assert_scheduling_poll_recipient( count( $batched_queries ) === 1, 'ineligible due rollups must be marked batched' );
assert_scheduling_poll_recipient( 0 === $GLOBALS['wpdb']->poll_status_reads, 'ineligible rollups must stop before email preparation' );
assert_scheduling_poll_recipient( 0 === $GLOBALS['iarf_scheduling_poll_test_deliveries']['email'], 'ineligible rollups must not send email' );

echo "Scheduling poll selected recipient test passed.\n";
