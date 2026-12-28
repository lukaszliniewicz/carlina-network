<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['share_actor'] = 7;
$GLOBALS['share_rows'] = [];
$GLOBALS['share_meta'] = [];
$GLOBALS['share_courses'] = [
    1 => (object) [ 'id' => 1, 'users' => [ 7, 99 ], 'managers' => [ 99 ] ],
    10 => (object) [ 'id' => 10, 'users' => [ 8, 99 ] ],
];
$GLOBALS['share_checks'] = 0;

final class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Response {
    public function __construct( private array $data ) {}
    public function get_data(): array { return $this->data; }
    public function set_data( array $data ): void { $this->data = $data; }
}
final class ShareRequest extends ArrayObject {
    public function get_param( string $name ): mixed { return $this[$name] ?? null; }
    public function get_json_params(): array { return $this->getArrayCopy(); }
}
#[AllowDynamicProperties]
final class BP_Activity_Activity {
    public int $id = 0;
    public function __construct( int $id ) {
        foreach ( $GLOBALS['share_rows'][$id] ?? [] as $key => $value ) $this->{$key} = $value;
    }
    public function save(): bool {
        if ( $this->id > 0 ) $GLOBALS['share_rows'][$this->id] = get_object_vars( $this );
        return true;
    }
}
final class ShareDatabase {
    public string $prefix = 'wp_';
    public function prepare( $sql, ...$args ): array { return [ 'sql' => $sql, 'args' => $args ]; }
    public function get_row( array $query ): ?object { return $GLOBALS['share_courses'][(int) $query['args'][0]] ?? null; }
    public function get_var( $query ) { return null; }
}
$GLOBALS['wpdb'] = new ShareDatabase();

// Course policy fixtures isolate the activity boundary; the real policy has its own suite.
final class IARF_LMS_Access_Policy {
    public static function course( $id ): ?object { return $GLOBALS['share_courses'][(int) $id] ?? null; }
    public static function can_read_discussion( $course, $user ): bool { return in_array( (int) $user, $course->readers ?? $course->users, true ); }
    public static function can_join_discussion( $course, $user ): bool { return in_array( (int) $user, $course->posters ?? $course->users, true ); }
    public static function can_manage_course_id( $course_id, $user ): bool { return in_array( (int) $user, $GLOBALS['share_courses'][(int) $course_id]->managers ?? [], true ); }
}
function absint( $value ): int { return abs( (int) $value ); }
function __( $text, $domain = '' ): string { return $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function get_current_user_id(): int { return $GLOBALS['share_actor']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_user_can( $capability ): bool { return get_current_user_id() === 99; }
function user_can( $user, $capability ): bool { return (int) $user === 99; }
function is_super_admin( $user = null ): bool { return (int) $user === 99; }
function iarf_user_is_approved( $user ): bool { return (int) $user > 0; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function get_option( $key, $default = false ) { return $default; }
function apply_filters( $name, $value, ...$args ) { return str_replace( '[card]', '<strong>Card</strong>', $value ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ): string { return json_encode( $value, $flags ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function groups_get_group( $args ): object { return (object) [ 'id' => $args['group_id'], 'status' => 'private', 'slug' => 'private-group', 'name' => 'Faith &amp; Reason' ]; }
function wp_specialchars_decode( $text, $quote_style = ENT_QUOTES ): string { return html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function groups_get_groupmeta( ...$args ) { return ''; }
function groups_is_user_member( $user, $group ): bool { return (int) $user === 7 && (int) $group === 20; }
function groups_is_user_admin( ...$args ): bool { return false; }
function groups_is_user_mod( ...$args ): bool { return false; }
function bp_activity_get_meta( $id, $key, $single = true ) { return $GLOBALS['share_meta'][(int) $id][$key] ?? ''; }
function bp_activity_update_meta( $id, $key, $value ): bool { $GLOBALS['share_meta'][(int) $id][$key] = $value; return true; }
function bp_activity_delete_meta( $id, $key ): bool { unset( $GLOBALS['share_meta'][(int) $id][$key] ); return true; }
function delete_transient( $key ): bool { unset( $key ); return true; }
function remove_filter( ...$args ): void {}
function bp_activity_get_user_favorites( $user ): array { return []; }
function get_userdata( $user ): object { return (object) [ 'display_name' => "Member {$user}", 'user_nicename' => "member-{$user}" ]; }
function bp_core_get_user_displayname( $user ): string { return "Member {$user}"; }
function bp_core_fetch_avatar( $args ): string { return '/avatar/' . $args['item_id']; }
function get_avatar_url( $id, $args = [] ): string { return '/avatar/' . $id; }
function iarf_get_activity_attachments( $id ): array { return [ [ 'id' => (int) $id + 1000, 'name' => 'Attachment' ] ]; }
function iarf_authorize_activity_inline_media_html( $html ): string { return str_replace( 'protected-media', 'redacted-media', $html ); }
function bp_activity_get_permalink( $activity_id, $activity = null ): string { unset( $activity ); return 'https://example.test/network/activity/' . (int) $activity_id . '/'; }
function rest_ensure_response( $data ) { return $data; }
function bp_activity_get( array $args ): array {
    $GLOBALS['share_feed_query'] = $args;
    $filter = $args['meta_query'][0];
    $rows = [];
    foreach ( $GLOBALS['share_rows'] as $id => $row ) {
        $tags = bp_activity_get_meta( $id, 'iarf_activity_tags' );
        if ( is_array( $tags ) ) $tags = implode( ',', $tags );
        $matches = 'REGEXP' === $filter['compare']
            ? preg_match( '~' . $filter['value'] . '~', $tags ) === 1
            : str_contains( $tags, $filter['value'] );
        if ( $matches ) $rows[] = new BP_Activity_Activity( $id );
    }
    return [ 'activities' => $rows ];
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $plugin . 'topic-access-core.php';
require $plugin . 'class-activity-write-contract.php';
require $plugin . 'services/class-activity-service.php';
require $plugin . 'api/class-api-enrichment.php';
require $plugin . 'lms/api/class-lms-api-controller.php';

/**
 * The reply gate of the activity service, through its real permission check: a reply under a private group
 * discussion is allowed to the group, to the topic's guests, and to people invited to the discussion's meeting.
 */
$GLOBALS['share_checks'] = 0;
function share_assert( bool $condition, string $message ): void {
    ++$GLOBALS['share_checks'];
    if ( ! $condition ) throw new RuntimeException( $message );
}
$GLOBALS['share_rows'][300] = [
    'id' => 300, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 20, 'user_id' => 7,
    'secondary_item_id' => 0, 'hide_sitewide' => 1, 'is_spam' => 0, 'content' => 'Planning', 'action' => 'Posted an update',
    'date_recorded' => '2026-12-25 10:00:00', 'children' => [],
];
$GLOBALS['share_meta'][300] = [ 'iarf_topic_title' => 'Planning', 'iarf_meeting_id' => 9 ];

/** Meeting 9 has one invited person who is not in the group. */
function iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ): bool {
    return (int) $user_id === 44 && (int) $meeting_id === 9 && (int) $group_id === 20;
}

/** No topic grant exists here, so the topic check finds no guest. Only the (group, person) pairs in banned_members are banned. */
$GLOBALS['banned_members'] = [];
$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_';
    public function prepare( string $sql, ...$args ): string { return vsprintf( $sql, $args ); }
    public function get_var( $sql ) {
        if ( ! preg_match( '/group_id = (\d+) AND user_id = (\d+) AND is_banned = 1/', $sql, $match ) ) return null;
        return in_array( [ (int) $match[1], (int) $match[2] ], $GLOBALS['banned_members'], true ) ? '1' : null;
    }
    public function get_col( $sql ) { return []; }
    public function get_results( $sql ) { return []; }
};

$service = new IARF_Activity_Service();
$may_reply = static function ( int $user_id ) use ( $service ): bool {
    $GLOBALS['share_actor'] = $user_id;
    return true === $service->check_create_activity_permissions( [
        'type' => 'activity_comment',
        'primary_item_id' => 300,
        'secondary_item_id' => 300,
        'content' => 'A reply',
    ] );
};

share_assert( $may_reply( 7 ), 'A member of the group could not reply under its discussion' );
share_assert( $may_reply( 44 ), 'A person invited to the discussion\'s meeting could not reply in it' );
share_assert( ! $may_reply( 45 ), 'An outsider could reply under a private group discussion' );
$GLOBALS['banned_members'] = [ [ 20, 44 ] ];
share_assert( ! $may_reply( 44 ), 'A person invited to the meeting who is banned from the group could still reply in its discussion' );

echo "Activity discussion reply permission test passed ({$GLOBALS['share_checks']} assertions).\n";
