<?php
/**
 * Realtime invalidation bridge for BuddyPress notifications.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Publish only identifiers and a change kind. Notification presentation stays
 * authoritative in BuddyPress REST and is fetched by the receiving browser.
 */
function iarf_notifications_realtime_publish( $user_id, $notification_id, $change ) {
    $user_id = (int) $user_id;
    $notification_id = (int) $notification_id;
    $change = (string) $change;

    if (
        $user_id < 1
        || $notification_id < 0
        || ! in_array( $change, [ 'created', 'updated', 'deleted' ], true )
        || ! function_exists( 'iarf_publish_socket_event' )
    ) {
        return false;
    }

    return iarf_publish_socket_event( 'notification_changed', [
        'user_id'        => $user_id,
        'notification_id' => $notification_id,
        'change'         => $change,
    ] );
}

/**
 * Normalize BuddyPress' raw and bulk mutation hook arguments into get() args.
 */
function iarf_notifications_realtime_query_args( $where_args ) {
    if ( ! is_array( $where_args ) ) return [];

    if ( ! empty( $where_args['ids'] ) ) {
        return [ 'id' => wp_parse_id_list( $where_args['ids'] ) ];
    }

    if ( ! empty( $where_args['item_ids'] ) ) {
        $args = [ 'item_id' => wp_parse_id_list( $where_args['item_ids'] ) ];
        if ( ! empty( $where_args['user_id'] ) ) {
            $args['user_id'] = (int) $where_args['user_id'];
        }
        return $args;
    }

    $source = isset( $where_args['data'] ) && is_array( $where_args['data'] )
        ? $where_args['data']
        : $where_args;
    $allowed = [
        'id',
        'user_id',
        'item_id',
        'secondary_item_id',
        'component_name',
        'component_action',
        'is_new',
    ];
    $args = array_intersect_key( $source, array_flip( $allowed ) );

    return array_filter( $args, static function( $value ) {
        return $value !== null && $value !== '';
    } );
}

/**
 * Resolve the affected rows before BuddyPress mutates or removes them.
 */
function iarf_notifications_realtime_affected( $where_args ) {
    if ( ! class_exists( 'BP_Notifications_Notification' ) ) return [];

    $query_args = iarf_notifications_realtime_query_args( $where_args );
    if ( empty( $query_args ) ) return [];

    $notifications = BP_Notifications_Notification::get( $query_args );
    return is_array( $notifications ) ? $notifications : [];
}

/**
 * Collapse broad mutations to one invalidation per user and change kind.
 */
function iarf_notifications_realtime_queue( $user_id, $notification_id, $change ) {
    $user_id = (int) $user_id;
    $notification_id = (int) $notification_id;
    if ( $user_id < 1 || $notification_id < 0 ) return;

    if ( ! isset( $GLOBALS['iarf_notifications_realtime_queue'] ) ) {
        $GLOBALS['iarf_notifications_realtime_queue'] = [];
    }

    $key = (string) $change . ':' . $user_id;
    if ( isset( $GLOBALS['iarf_notifications_realtime_queue'][ $key ] ) ) {
        $queued_id = (int) $GLOBALS['iarf_notifications_realtime_queue'][ $key ]['notification_id'];
        if ( $queued_id !== $notification_id ) {
            $GLOBALS['iarf_notifications_realtime_queue'][ $key ]['notification_id'] = 0;
        }
    } else {
        $GLOBALS['iarf_notifications_realtime_queue'][ $key ] = [
            'user_id'         => $user_id,
            'notification_id' => $notification_id,
            'change'          => (string) $change,
        ];
    }

    if ( empty( $GLOBALS['iarf_notifications_realtime_shutdown_registered'] ) ) {
        $GLOBALS['iarf_notifications_realtime_shutdown_registered'] = true;
        register_shutdown_function( 'iarf_notifications_realtime_flush' );
    }
}

function iarf_notifications_realtime_flush() {
    $queue = isset( $GLOBALS['iarf_notifications_realtime_queue'] )
        && is_array( $GLOBALS['iarf_notifications_realtime_queue'] )
        ? $GLOBALS['iarf_notifications_realtime_queue']
        : [];
    $GLOBALS['iarf_notifications_realtime_queue'] = [];

    foreach ( $queue as $event ) {
        iarf_notifications_realtime_publish(
            (int) $event['user_id'],
            (int) $event['notification_id'],
            (string) $event['change']
        );
    }
}

function iarf_notifications_realtime_before_save( $notification ) {
    if ( ! is_object( $notification ) ) return;

    if ( ! isset( $GLOBALS['iarf_notifications_realtime_save_context'] ) ) {
        $GLOBALS['iarf_notifications_realtime_save_context'] = [];
    }

    $object_id = spl_object_id( $notification );
    $GLOBALS['iarf_notifications_realtime_save_context'][ $object_id ] = [
        'change'          => empty( $notification->id ) ? 'created' : 'updated',
        'notification_id' => (int) ( $notification->id ?? 0 ),
        'user_id'         => (int) ( $notification->user_id ?? 0 ),
    ];
}

function iarf_notifications_realtime_after_save( $notification ) {
    if ( ! is_object( $notification ) ) return;

    $object_id = spl_object_id( $notification );
    $context = isset( $GLOBALS['iarf_notifications_realtime_save_context'][ $object_id ] )
        && is_array( $GLOBALS['iarf_notifications_realtime_save_context'][ $object_id ] )
        ? $GLOBALS['iarf_notifications_realtime_save_context'][ $object_id ]
        : [];
    unset( $GLOBALS['iarf_notifications_realtime_save_context'][ $object_id ] );

    $notification_id = (int) ( $notification->id ?? 0 );
    if ( $notification_id < 1 ) {
        $notification_id = (int) ( $context['notification_id'] ?? 0 );
    }
    $user_id = (int) ( $notification->user_id ?? 0 );
    if ( $user_id < 1 ) {
        $user_id = (int) ( $context['user_id'] ?? 0 );
    }
    if ( $notification_id < 1 || $user_id < 1 ) return;

    $change = (string) ( $context['change'] ?? 'created' );
    iarf_notifications_realtime_publish( $user_id, $notification_id, $change );
}

/**
 * Return a raw, unambiguous user_id scope when BuddyPress supplied one.
 */
function iarf_notifications_realtime_explicit_user_id( $where_args ) {
    if ( ! is_array( $where_args ) || ! array_key_exists( 'user_id', $where_args ) ) {
        return 0;
    }

    $raw_user_id = $where_args['user_id'];
    if ( is_int( $raw_user_id ) ) {
        return $raw_user_id > 0 ? $raw_user_id : 0;
    }

    if ( ! is_string( $raw_user_id ) || ! preg_match( '/^[1-9][0-9]*$/D', $raw_user_id ) ) {
        return 0;
    }

    $user_id = filter_var( $raw_user_id, FILTER_VALIDATE_INT );
    return false !== $user_id && $user_id > 0 ? (int) $user_id : 0;
}

function iarf_notifications_realtime_before_update( $update_args, $where_args ) {
    $user_id = iarf_notifications_realtime_explicit_user_id( $where_args );
    if ( $user_id > 0 ) {
        iarf_notifications_realtime_queue( $user_id, 0, 'updated' );
        return;
    }

    foreach ( iarf_notifications_realtime_affected( $where_args ) as $notification ) {
        iarf_notifications_realtime_queue(
            (int) ( $notification->user_id ?? 0 ),
            (int) ( $notification->id ?? 0 ),
            'updated'
        );
    }
}

function iarf_notifications_realtime_before_delete( $where_args ) {
    $user_id = iarf_notifications_realtime_explicit_user_id( $where_args );
    if ( $user_id > 0 ) {
        iarf_notifications_realtime_queue( $user_id, 0, 'deleted' );
        return;
    }

    foreach ( iarf_notifications_realtime_affected( $where_args ) as $notification ) {
        iarf_notifications_realtime_queue(
            (int) ( $notification->user_id ?? 0 ),
            (int) ( $notification->id ?? 0 ),
            'deleted'
        );
    }
}

add_action( 'bp_notification_before_save', 'iarf_notifications_realtime_before_save', 20 );
add_action( 'bp_notification_after_save', 'iarf_notifications_realtime_after_save', 20 );
add_action( 'bp_notification_before_update', 'iarf_notifications_realtime_before_update', 20, 2 );
add_action( 'bp_notification_before_delete', 'iarf_notifications_realtime_before_delete', 20 );
