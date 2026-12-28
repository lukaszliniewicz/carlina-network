<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['notification_realtime_actions'] = [];
$GLOBALS['notification_realtime_published'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['notification_realtime_actions'][ $hook ][] = compact( 'callback', 'priority', 'accepted_args' );
}

function wp_parse_id_list( $value ): array {
    return array_values( array_unique( array_filter( array_map( 'intval', (array) $value ) ) ) );
}

function iarf_publish_socket_event( $type, $data ): bool {
    $GLOBALS['notification_realtime_published'][] = compact( 'type', 'data' );
    return true;
}

final class BP_Notifications_Notification {
    public static array $items = [];
    public static int $get_calls = 0;

    public static function get( array $args ): array {
        ++self::$get_calls;
        return array_values( array_filter( self::$items, static function( $item ) use ( $args ): bool {
            foreach ( $args as $field => $expected ) {
                $expected_values = array_map( 'strval', (array) $expected );
                if ( ! in_array( (string) ( $item->{$field} ?? '' ), $expected_values, true ) ) {
                    return false;
                }
            }
            return true;
        } ) );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/realtime.php';

function notification_realtime_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['notification_realtime_passes'] = ++$passes;
}

notification_realtime_assert(
    isset( $GLOBALS['notification_realtime_actions']['bp_notification_before_save'] )
    && isset( $GLOBALS['notification_realtime_actions']['bp_notification_after_save'] )
    && isset( $GLOBALS['notification_realtime_actions']['bp_notification_before_update'] )
    && isset( $GLOBALS['notification_realtime_actions']['bp_notification_before_delete'] ),
    'BuddyPress create, update, and delete lifecycle hooks are registered'
);

$created_notification = (object) [
    'id'      => 0,
    'user_id' => 42,
    'is_new'  => 1,
];
iarf_notifications_realtime_before_save( $created_notification );
$created_notification->id = 91;
iarf_notifications_realtime_after_save( $created_notification );
notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][0] === [
        'type' => 'notification_changed',
        'data' => [
            'user_id' => 42,
            'notification_id' => 91,
            'change' => 'created',
        ],
    ],
    'a persisted new notification publishes an immediate created event'
);

$updated_notification = (object) [
    'id'      => 91,
    'user_id' => 42,
    'is_new'  => 1,
];
iarf_notifications_realtime_before_save( $updated_notification );
iarf_notifications_realtime_after_save( $updated_notification );
notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][1] === [
        'type' => 'notification_changed',
        'data' => [
            'user_id' => 42,
            'notification_id' => 91,
            'change' => 'updated',
        ],
    ],
    'saving an existing unread notification does not generate a duplicate created event'
);

BP_Notifications_Notification::$items = [
    (object) [ 'id' => 91, 'user_id' => 42, 'is_new' => 1 ],
    (object) [ 'id' => 92, 'user_id' => 42, 'is_new' => 1 ],
    (object) [ 'id' => 93, 'user_id' => 77, 'is_new' => 1 ],
];

iarf_notifications_realtime_before_update(
    [ 'is_new' => 0 ],
    [ 'ids' => [ 91, 92 ] ]
);
iarf_notifications_realtime_before_delete( [ 'id' => 93 ] );
iarf_notifications_realtime_flush();

notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][2]['data'] === [
        'user_id' => 42,
        'notification_id' => 0,
        'change' => 'updated',
    ],
    'a bulk mutation collapses to one post-write user invalidation'
);
notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][3]['data'] === [
        'user_id' => 77,
        'notification_id' => 93,
        'change' => 'deleted',
    ],
    'a delete preserves the affected user and exact notification identifier'
);
notification_realtime_assert(
    iarf_notifications_realtime_query_args( [
        'item_ids' => [ 7, 8 ],
        'user_id'  => 42,
    ] ) === [
        'item_id' => [ 7, 8 ],
        'user_id' => 42,
    ],
    'BuddyPress bulk item arguments are normalized without widening the query'
);
notification_realtime_assert(
    iarf_notifications_realtime_affected( [] ) === [],
    'an empty mutation scope fails closed instead of querying every notification'
);

$GLOBALS['iarf_notifications_realtime_queue'] = [];
$GLOBALS['iarf_notifications_realtime_shutdown_registered'] = false;
$before_scoped_get_calls = BP_Notifications_Notification::$get_calls;
iarf_notifications_realtime_before_update( [ 'is_new' => 0 ], [ 'user_id' => 42 ] );
iarf_notifications_realtime_before_update( [ 'is_new' => 0 ], [ 'user_id' => '42' ] );
iarf_notifications_realtime_before_delete( [ 'user_id' => 42 ] );
iarf_notifications_realtime_flush();

notification_realtime_assert(
    BP_Notifications_Notification::$get_calls === $before_scoped_get_calls,
    'an explicit scalar user scope queues invalidation without loading notifications'
);
notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][4]['data'] === [
        'user_id' => 42,
        'notification_id' => 0,
        'change' => 'updated',
    ],
    'a user-scoped update emits one broad user invalidation'
);
notification_realtime_assert(
    $GLOBALS['notification_realtime_published'][5]['data'] === [
        'user_id' => 42,
        'notification_id' => 0,
        'change' => 'deleted',
    ],
    'a user-scoped delete emits one broad user invalidation'
);

echo 'Notification realtime tests passed (' . (int) $GLOBALS['notification_realtime_passes'] . " assertions).\n";
