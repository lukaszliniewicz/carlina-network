<?php
/** Behaviour contract for a meeting whose feed card has been deleted: the meeting is unlinked, so an edit does not post the card again. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

/** Applies updates to the meeting rows it holds, selected by activity id as the database would. */
final class Deleted_Card_Test_WPDB {
    public string $prefix = 'wp_';
    public array $meetings = [];

    public function update( string $table, array $data, array $where ): int|false {
        if ( 'wp_iarf_group_meetings' !== $table ) return false;
        $changed = 0;
        foreach ( $this->meetings as $id => $row ) {
            if ( (int) $row['activity_id'] !== (int) $where['activity_id'] ) continue;
            $this->meetings[ $id ] = array_merge( $row, $data );
            $changed++;
        }
        return $changed;
    }
}

$GLOBALS['wpdb'] = new Deleted_Card_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-service.php';

function deleted_card_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Deleted meeting card test failed: {$message}\n" );
        exit( 1 );
    }
}

function deleted_card_activity( int $id, string $type ): object {
    return (object) [ 'id' => $id, 'type' => $type, 'component' => 'groups' ];
}

deleted_card_assert( method_exists( IARF_Meeting_Activity_Service::class, 'forget_deleted_activities' ), 'deleted feed cards have a handler' );

$GLOBALS['wpdb']->meetings = [
    7 => [ 'id' => 7, 'activity_id' => 555, 'publish_activity' => 1 ],
    8 => [ 'id' => 8, 'activity_id' => 556, 'publish_activity' => 1 ],
    9 => [ 'id' => 9, 'activity_id' => 0, 'publish_activity' => 0 ],
];

// A discussion post that is not a meeting card changes no meeting.
IARF_Meeting_Activity_Service::forget_deleted_activities( [ deleted_card_activity( 900, 'activity_update' ) ] );
deleted_card_assert( 555 === $GLOBALS['wpdb']->meetings[7]['activity_id'] && 1 === $GLOBALS['wpdb']->meetings[7]['publish_activity'], 'deleting another activity leaves the meeting linked' );

// The deleted card unlinks its own meeting: the next edit must not post it again.
IARF_Meeting_Activity_Service::forget_deleted_activities( [ deleted_card_activity( 555, 'new_group_meeting' ), 'not an activity', null ] );
deleted_card_assert( 0 === $GLOBALS['wpdb']->meetings[7]['activity_id'] && 0 === $GLOBALS['wpdb']->meetings[7]['publish_activity'], 'a deleted card unlinks its meeting and stops its publication' );
deleted_card_assert( 556 === $GLOBALS['wpdb']->meetings[8]['activity_id'] && 1 === $GLOBALS['wpdb']->meetings[8]['publish_activity'], 'the card of another meeting stays linked' );

IARF_Meeting_Activity_Service::forget_deleted_activities( 'not a list' );
deleted_card_assert( 556 === $GLOBALS['wpdb']->meetings[8]['activity_id'], 'a value that is not a list of activities changes nothing' );

echo "Deleted meeting card tests passed.\n";
