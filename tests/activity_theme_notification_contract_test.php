<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['activity_contract_groups'] = [
    12 => (object) [
        'id' => 12,
        'name' => 'Garden Working Group',
        'slug' => 'garden-working-group',
        'status' => 'private',
    ],
];
$GLOBALS['activity_contract_group_meta'] = [
    12 => [
        'iarf_forum_themes' => [
            [
                'slug' => 'governance',
                'label' => 'Governance',
                'description' => 'Constitutional and organisational governance.',
                'color' => '#246FBD',
            ],
        ],
        'iarf_notify_all_topics' => [ 'Required reading' ],
    ],
];
$GLOBALS['activity_contract_options'] = [
    'iarf_global_forum_themes' => [
        [
            'slug' => 'social-action',
            'label' => 'Social Action',
            'description' => 'Public witness and action.',
            'color' => '#A13C5A',
        ],
    ],
];
$GLOBALS['activity_contract_activity_meta'] = [
    4294 => [
        'iarf_topic_title' => 'Welcome to the Garden Working Group',
        'iarf_theme_slug' => 'governance',
    ],
    4300 => [
        'iarf_topic_title' => 'Required reading',
        'iarf_theme_slug' => 'governance',
    ],
];

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code, string $message, array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class ActivityContractRequest implements ArrayAccess {
    private array $route;
    private array $body;

    public function __construct( int $id, array $body ) {
        $this->route = [ 'id' => $id ];
        $this->body = $body;
    }

    public function get_json_params(): array { return $this->body; }
    public function offsetExists( mixed $offset ): bool { return array_key_exists( $offset, $this->route ); }
    public function offsetGet( mixed $offset ): mixed { return $this->route[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void { $this->route[ $offset ] = $value; }
    public function offsetUnset( mixed $offset ): void { unset( $this->route[ $offset ] ); }
}

final class BP_Activity_Activity {
    public int $id = 0;
    public string $component = '';
    public int $item_id = 0;
    public string $type = '';
    public int $user_id = 7;

    public function __construct( int $id ) {
        $rows = $GLOBALS['activity_contract_rows'];
        if ( ! isset( $rows[ $id ] ) ) return;
        $this->id = $id;
        $this->component = $rows[ $id ]['component'];
        $this->item_id = $rows[ $id ]['item_id'];
        $this->type = $rows[ $id ]['type'];
        $this->user_id = (int) ( $rows[ $id ]['user_id'] ?? 7 );
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_hex_color( $value ) {
    $value = (string) $value;
    return preg_match( '/^#[A-Fa-f0-9]{6}$/', $value ) ? $value : null;
}
function wp_json_encode( $value, $flags = 0 ): string { return (string) json_encode( $value, (int) $flags ); }
function groups_get_group( array $args ) { return $GLOBALS['activity_contract_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_get_groupmeta( $group_id, $key, $single = true ) {
    return $GLOBALS['activity_contract_group_meta'][ (int) $group_id ][ (string) $key ] ?? '';
}
function get_option( $key, $default = false ) { return $GLOBALS['activity_contract_options'][ (string) $key ] ?? $default; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    return $GLOBALS['activity_contract_activity_meta'][ (int) $activity_id ][ (string) $key ] ?? '';
}
function bp_activity_update_meta( $activity_id, $key, $value ) {
    $GLOBALS['activity_contract_activity_meta'][ (int) $activity_id ][ (string) $key ] = $value;
    return true;
}
function bp_activity_delete_meta( $activity_id, $key ) {
    unset( $GLOBALS['activity_contract_activity_meta'][ (int) $activity_id ][ (string) $key ] );
    return true;
}
function current_user_can( $capability ): bool { return false; }
function groups_is_user_admin( $user_id, $group_id ): bool { return ( $GLOBALS['activity_contract_admin'] ?? true ) && (int) $user_id === 7 && (int) $group_id === 12; }
function get_current_user_id(): int { return 7; }
function is_user_logged_in(): bool { return true; }
function wp_cache_delete( $id, string $group ): bool { unset( $id, $group ); return true; }
function buddypress(): object {
    return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}

function activity_policy_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Activity theme/notification contract test failed: {$message}\n" );
        exit( 1 );
    }
}

function activity_private_call( object $service, string $method, array $args ) {
    $reflection = new ReflectionMethod( $service, $method );
    $reflection->setAccessible( true );
    return $reflection->invokeArgs( $service, $args );
}

require __DIR__ . '/fixtures/activity_mutation_database.php';
$GLOBALS['activity_contract_rows'] = [
    4294 => [ 'id' => 4294, 'component' => 'groups', 'item_id' => 12, 'secondary_item_id' => 0, 'type' => 'activity_update', 'hide_sitewide' => 1 ],
    4300 => [ 'id' => 4300, 'component' => 'groups', 'item_id' => 12, 'secondary_item_id' => 0, 'type' => 'activity_update', 'hide_sitewide' => 1 ],
    5000 => [ 'id' => 5000, 'component' => 'activity', 'item_id' => 0, 'secondary_item_id' => 0, 'type' => 'activity_update', 'hide_sitewide' => 0 ],
    6000 => [ 'id' => 6000, 'component' => 'activity', 'item_id' => 4294, 'secondary_item_id' => 4294, 'type' => 'activity_comment', 'hide_sitewide' => 1 ],
    6001 => [ 'id' => 6001, 'component' => 'activity', 'item_id' => 4300, 'secondary_item_id' => 4300, 'type' => 'activity_comment', 'hide_sitewide' => 1 ],
];
$activity_contract_db_state = new ActivityMutationDatabaseState();
$activity_contract_db_state->bind( $GLOBALS['activity_contract_rows'], $GLOBALS['activity_contract_activity_meta'] );
$GLOBALS['wpdb'] = new ActivityMutationDatabase( $activity_contract_db_state, 101 );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-activity-service.php';

$service = new IARF_Activity_Service();

$context = activity_private_call(
    $service,
    'activity_notification_context',
    [ [
        'type' => 'activity_update',
        'component' => 'groups',
        'group_id' => 12,
        'item_id' => 12,
        'title' => 'Welcome',
    ] ]
);
activity_policy_assert( is_array( $context ) && $context['group_id'] === 12, 'canonical group destination was not resolved' );

$theme = activity_private_call(
    $service,
    'resolve_activity_theme',
    [ [ 'type' => 'activity_update', 'theme' => 'governance' ], $context ]
);
activity_policy_assert( $theme['slug'] === 'governance' && $theme['label'] === 'Governance', 'configured group theme did not resolve' );
activity_policy_assert( $theme['description'] !== '' && $theme['color'] === '#246FBD' && $theme['scope'] === 'group', 'resolved theme omitted editorial metadata' );

$invalid_theme = activity_private_call(
    $service,
    'resolve_activity_theme',
    [ [ 'type' => 'activity_update', 'theme' => 'invented-theme' ], $context ]
);
activity_policy_assert( $invalid_theme instanceof WP_Error && $invalid_theme->get_error_code() === 'invalid_activity_theme', 'invented theme was accepted' );
activity_policy_assert( $invalid_theme->get_error_data()['available_themes'][0]['slug'] === 'governance', 'invalid-theme response omitted available choices' );

$sitewide_theme = activity_private_call(
    $service,
    'resolve_activity_theme',
    [
        [ 'type' => 'activity_update', 'theme' => 'social-action' ],
        [ 'group_id' => 0, 'root_activity' => null ],
    ]
);
activity_policy_assert( $sitewide_theme['slug'] === 'social-action' && $sitewide_theme['scope'] === 'sitewide', 'global theme did not resolve' );

$reply_context = activity_private_call(
    $service,
    'activity_notification_context',
    [ [
        'type' => 'activity_comment',
        'primary_item_id' => 4294,
        'component' => 'groups',
        'title' => '',
    ] ]
);
activity_policy_assert( is_array( $reply_context ) && $reply_context['topic_title'] === 'Welcome to the Garden Working Group', 'reply did not inherit root topic' );
$reply_theme = activity_private_call(
    $service,
    'resolve_activity_theme',
    [ [ 'type' => 'activity_comment', 'theme' => '' ], $reply_context ]
);
activity_policy_assert( $reply_theme['slug'] === 'governance', 'reply did not inherit root theme' );

$bad_reply_context = activity_private_call(
    $service,
    'activity_notification_context',
    [ [
        'type' => 'activity_comment',
        'primary_item_id' => 4294,
        'component' => 'activity',
        'title' => '',
    ] ]
);
activity_policy_assert( $bad_reply_context instanceof WP_Error && $bad_reply_context->get_error_code() === 'conflicting_reply_context', 'conflicting legacy reply component was ignored' );

$reply_as_root = activity_private_call(
    $service,
    'activity_notification_context',
    [ [
        'type' => 'activity_comment',
        'primary_item_id' => 6000,
        'component' => '',
        'title' => '',
    ] ]
);
activity_policy_assert( $reply_as_root instanceof WP_Error && $reply_as_root->get_error_code() === 'primary_item_id_not_root', 'a reply was accepted as primary_item_id' );

$foreign_parent = activity_private_call(
    $service,
    'activity_notification_context',
    [ [
        'type' => 'activity_comment',
        'primary_item_id' => 4294,
        'secondary_item_id' => 6001,
        'component' => '',
        'title' => '',
    ] ]
);
activity_policy_assert( $foreign_parent instanceof WP_Error && $foreign_parent->get_error_code() === 'invalid_reply_parent', 'a reply from another root was accepted as secondary_item_id' );

$normal_policy = activity_private_call(
    $service,
    'validate_activity_notification_policy',
    [
        [ 'type' => 'activity_update', 'notification_mode' => 'normal', 'notification_audience' => [] ],
        [ 'group_id' => 12, 'topic_title' => 'Required reading' ],
        7,
    ]
);
activity_policy_assert( $normal_policy['requested'] === 'normal' && $normal_policy['resolved'] === 'notify_all', 'topic notify-all escalation was not exposed' );

$selective_conflict = activity_private_call(
    $service,
    'validate_activity_notification_policy',
    [
        [
            'type' => 'activity_update',
            'notification_mode' => 'normal',
            'notification_audience' => [ 'mode' => 'only', 'user_ids' => [ 8 ] ],
        ],
        [ 'group_id' => 12, 'topic_title' => 'Required reading' ],
        7,
    ]
);
activity_policy_assert( $selective_conflict instanceof WP_Error && $selective_conflict->get_error_code() === 'notification_audience_overridden', 'selective audience was silently overridden by notify-all' );

$none_policy = activity_private_call(
    $service,
    'validate_activity_notification_policy',
    [
        [ 'type' => 'activity_update', 'notification_mode' => 'none', 'notification_audience' => [] ],
        [ 'group_id' => 12, 'topic_title' => 'Ordinary topic' ],
        7,
    ]
);
activity_policy_assert( $none_policy['requested'] === 'none' && $none_policy['resolved'] === 'none', 'notification suppression did not remain explicit' );

$notify_all_policy = activity_private_call(
    $service,
    'validate_activity_notification_policy',
    [
        [ 'type' => 'activity_update', 'notification_mode' => 'notify_all', 'notification_audience' => [] ],
        [ 'group_id' => 12, 'topic_title' => 'Ordinary topic' ],
        7,
    ]
);
activity_policy_assert( $notify_all_policy['resolved'] === 'notify_all', 'authorized group notify-all was rejected' );

$set_notify_all = $service->set_activity_notify_all( new ActivityContractRequest( 4294, [ 'enabled' => true ] ) );
activity_policy_assert( $set_notify_all['root_id'] === 4294 && $set_notify_all['before']['effective'] === false, 'notify-all setter did not report the prior root state' );
activity_policy_assert( $set_notify_all['after']['explicit'] === true && $set_notify_all['is_notify_all'] === true, 'notify-all setter did not enable the root policy' );
activity_policy_assert( $set_notify_all['notifications_sent'] === 0, 'changing notification policy unexpectedly sent notifications' );

$repeat_notify_all = $service->set_activity_notify_all( new ActivityContractRequest( 4294, [ 'enabled' => true ] ) );
activity_policy_assert( $repeat_notify_all['before']['explicit'] === true && $repeat_notify_all['after']['explicit'] === true, 'repeating the notify-all setter was not idempotent' );

$disable_from_reply = $service->set_activity_notify_all( new ActivityContractRequest( 6000, [ 'enabled' => false ] ) );
activity_policy_assert( $disable_from_reply['requested_id'] === 6000 && $disable_from_reply['root_id'] === 4294 && $disable_from_reply['resolved_from_reply'] === true, 'reply notification policy did not resolve explicitly to its root' );
activity_policy_assert( $disable_from_reply['after']['effective'] === false && $disable_from_reply['requested_mode'] === 'normal', 'notify-all root override was not disabled' );

$topic_forced = $service->set_activity_notify_all( new ActivityContractRequest( 6001, [ 'enabled' => false ] ) );
activity_policy_assert( $topic_forced['root_id'] === 4300 && $topic_forced['after']['explicit'] === false && $topic_forced['after']['topic_forced'] === true, 'topic-level notify-all escalation was not distinguished from the root override' );
activity_policy_assert( $topic_forced['is_notify_all'] === true, 'effective notify-all state disagrees with topic policy after disabling the root override' );

$missing_enabled = $service->set_activity_notify_all( new ActivityContractRequest( 4294, [] ) );
activity_policy_assert( $missing_enabled instanceof WP_Error && $missing_enabled->get_error_code() === 'notify_all_enabled_required', 'notify-all setter accepted an ambiguous request without enabled' );

$GLOBALS['activity_contract_rows'][6000]['user_id'] = 9;
activity_policy_assert( $service->check_update_activity_permissions( new ActivityContractRequest( 6000, [] ) ) === true, 'reply edit authorization used a root activity ID instead of its owning group' );
$GLOBALS['activity_contract_admin'] = false;
activity_policy_assert( $service->check_update_activity_permissions( new ActivityContractRequest( 6000, [] ) ) === false, 'reply edit authorization ignored revoked group administration' );

echo "Activity theme/notification contract test passed.\n";
