<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['pinned_activity_actor'] = 7;
$GLOBALS['pinned_activity_records'] = [];
$GLOBALS['pinned_activity_meta'] = [];
$GLOBALS['pinned_activity_feed'] = [];
$GLOBALS['pinned_activity_groups'] = [
    12 => (object) [ 'id' => 12, 'slug' => 'group-twelve' ],
    13 => (object) [ 'id' => 13, 'slug' => 'group-thirteen' ],
];
$GLOBALS['pinned_activity_group_meta'] = [
    12 => [ 'iarf_pinned_activity_id' => 100 ],
    13 => [ 'iarf_pinned_activity_id' => 0 ],
];
$GLOBALS['pinned_activity_group_access'] = [ 7 => [ 12 => true, 13 => true ] ];
$GLOBALS['pinned_activity_visibility'] = [];
$GLOBALS['pinned_activity_card_calls'] = [];
$GLOBALS['pinned_activity_cards'] = [];

#[AllowDynamicProperties]
final class BP_Activity_Activity {
    public int $id = 0;

    public function __construct( int $id ) {
        foreach ( $GLOBALS['pinned_activity_records'][ $id ] ?? [] as $key => $value ) {
            $this->{$key} = $value;
        }
    }
}

final class Pinned_Meeting_Request {
    public function __construct( private array $params ) {}
    public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
}

final class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function get_current_user_id(): int { return (int) $GLOBALS['pinned_activity_actor']; }
function absint( $value ): int { return abs( (int) $value ); }
function apply_filters( $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
function get_userdata( $user_id ): object { return (object) [ 'display_name' => 'Member ' . (int) $user_id, 'user_nicename' => 'member-' . (int) $user_id ]; }
function bp_core_fetch_avatar( $args ): string { return '/avatar/' . (int) $args['item_id']; }
function get_avatar_url( $user_id, $args = [] ): string { unset( $args ); return '/avatar/' . (int) $user_id; }
function bp_activity_get_user_favorites( $user_id ): array { unset( $user_id ); return []; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['pinned_activity_meta'][ (int) $activity_id ][ (string) $key ] ?? '';
}
function groups_get_group( array $args ): ?object {
    return $GLOBALS['pinned_activity_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
function groups_get_groupmeta( $group_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['pinned_activity_group_meta'][ (int) $group_id ][ (string) $key ] ?? '';
}
function iarf_user_has_full_group_access( $user_id, $group_id ): bool {
    return ! empty( $GLOBALS['pinned_activity_group_access'][ (int) $user_id ][ (int) $group_id ] );
}
function iarf_user_can_view_activity( $activity, $user_id = null ): bool {
    unset( $user_id );
    return ! empty( $activity->id )
        && ( $GLOBALS['pinned_activity_visibility'][ (int) $activity->id ] ?? true );
}
function iarf_activity_liker_identities_visible( $activity, $user_id = null ): bool { unset( $activity, $user_id ); return true; }
function bp_activity_get( array $args ): array {
    $id = (int) ( $args['in'][0] ?? 0 );
    return [ 'activities' => isset( $GLOBALS['pinned_activity_feed'][ $id ] ) ? [ $GLOBALS['pinned_activity_feed'][ $id ] ] : [] ];
}
function bp_activity_get_permalink( $activity_id, $activity = null ): string { unset( $activity ); return 'https://example.test/network/activity/' . (int) $activity_id . '/'; }
function rest_ensure_response( $data ) { return $data; }
function iarf_meetings_get_activity_card_data( $meeting_id ) {
    $meeting_id = (int) $meeting_id;
    $GLOBALS['pinned_activity_card_calls'][] = $meeting_id;
    return $GLOBALS['pinned_activity_cards'][ $meeting_id ] ?? null;
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin . 'class-activity-write-contract.php';
require_once $plugin . 'services/class-activity-service.php';

function pinned_activity_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Pinned meeting response test failed: {$message}\n" );
        exit( 1 );
    }
}

function pinned_activity_row( int $id, array $fields = [] ): object {
    $row = array_replace( [
        'id' => $id,
        'type' => 'activity_update',
        'component' => 'groups',
        'item_id' => 12,
        'secondary_item_id' => 0,
        'user_id' => 7,
        'is_spam' => 0,
        'action' => 'Posted an update',
        'content' => 'Activity content',
        'date_recorded' => '2026-10-18 12:30:00',
        'children' => [],
    ], $fields );
    $GLOBALS['pinned_activity_records'][ $id ] = $row;
    $GLOBALS['pinned_activity_feed'][ $id ] = (object) $row;
    return (object) $row;
}

function pinned_activity_request( int $group_id = 12 ): Pinned_Meeting_Request {
    return new Pinned_Meeting_Request( [ 'context' => 'group', 'group_id' => $group_id ] );
}

$canonical_card = [
    'id' => 501,
    'group_id' => 12,
    'title' => 'Monthly meeting',
    'start_at' => '2026-10-25T14:00:00+00:00',
    'timezone' => 'Europe/Warsaw',
    'duration_minutes' => 75,
    'description' => 'Canonical meeting description.',
    'announcement' => 'The meeting is scheduled.',
    'zoom_join_url' => 'https://zoom.example.test/j/501',
    'artifacts' => [ [ 'id' => 91, 'title' => 'Agenda', 'url' => 'https://files.example.test/agenda' ] ],
];
$GLOBALS['pinned_activity_cards'][501] = $canonical_card;

$child = pinned_activity_row( 101, [
    'type' => 'activity_comment',
    'component' => 'activity',
    'item_id' => 100,
    'content' => 'A retained reply.',
] );
$grandchild = pinned_activity_row( 102, [
    'type' => 'activity_comment',
    'component' => 'activity',
    'item_id' => 101,
    'content' => 'A nested reply.',
] );
$child->children = [ $grandchild ];
$GLOBALS['pinned_activity_feed'][101]->children = [ $grandchild ];
pinned_activity_row( 100, [ 'children' => [ $child ] ] );
$GLOBALS['pinned_activity_meta'][100]['iarf_meeting_id'] = 501;
$GLOBALS['pinned_activity_meta'][100]['iarf_poll_id'] = 71;
$GLOBALS['pinned_activity_meta'][101]['iarf_meeting_id'] = '';
$GLOBALS['pinned_activity_meta'][102]['iarf_meeting_id'] = '';

$service = new IARF_Activity_Service();
$response = $service->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( is_array( $response ) && $response['id'] === 100, 'authorized group pin still returns the pinned activity' );
pinned_activity_assert( $response['link'] === 'https://example.test/network/activity/100/', 'a pinned post carries its own address for the title and Copy link' );
pinned_activity_assert( $response['iarf_meeting_id'] === 501, 'meeting metadata is projected as an integer ID' );
pinned_activity_assert( $response['meeting'] === $canonical_card, 'pinned response includes the canonical meeting card unchanged' );
pinned_activity_assert( $response['iarf_poll_id'] === 71, 'existing poll projection is retained beside meeting data' );
pinned_activity_assert( $response['comments'][0]['id'] === 101 && $response['comments'][0]['comments'][0]['id'] === 102, 'child comments and nested replies remain projected' );
pinned_activity_assert( $response['comments'][0]['content']['rendered'] === 'A retained reply.', 'comment content remains unchanged' );
pinned_activity_assert( $GLOBALS['pinned_activity_card_calls'] === [ 501 ], 'authorized pin resolves its canonical card exactly once' );

$polling_root = pinned_activity_row( 200, [ 'action' => 'A polling meeting' ] );
$polling_card = [ 'id' => 502, 'title' => 'Polling meeting', 'status' => 'polling', 'start_at' => null, 'timezone' => 'Europe/Warsaw', 'duration_minutes' => 60 ];
$GLOBALS['pinned_activity_meta'][200]['iarf_meeting_id'] = '502';
$GLOBALS['pinned_activity_cards'][502] = $polling_card;
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 200;
$polling = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $polling['meeting'] === $polling_card && $polling['meeting']['start_at'] === null, 'polling meeting keeps the canonical null start date' );
pinned_activity_assert( $polling['date'] === date( 'c', strtotime( $polling_root->date_recorded ) ), 'activity date formatting remains independent from the null meeting date' );

pinned_activity_row( 300 );
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 300;
$calls_before_ordinary = count( $GLOBALS['pinned_activity_card_calls'] );
$ordinary_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( ! array_key_exists( 'meeting', $ordinary_response ) && ! array_key_exists( 'iarf_meeting_id', $ordinary_response ), 'ordinary non-meeting pin receives no meeting projection' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_ordinary, 'ordinary non-meeting pin does not call the meeting card builder' );

pinned_activity_row( 400 );
$GLOBALS['pinned_activity_meta'][400]['iarf_meeting_id'] = 999;
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 400;
$missing_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $missing_response['iarf_meeting_id'] === 999 && ! array_key_exists( 'meeting', $missing_response ), 'deleted canonical meeting produces no manufactured meeting data' );

pinned_activity_row( 500 );
$GLOBALS['pinned_activity_meta'][500]['iarf_meeting_id'] = 501;
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 500;
$GLOBALS['pinned_activity_visibility'][500] = false;
$calls_before_denied_activity = count( $GLOBALS['pinned_activity_card_calls'] );
$denied_activity_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $denied_activity_response === null, 'an invisible pinned activity keeps the existing null response' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_denied_activity, 'invisible activity does not call the meeting card builder' );

pinned_activity_row( 600, [ 'item_id' => 13 ] );
$GLOBALS['pinned_activity_meta'][600]['iarf_meeting_id'] = 501;
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 600;
$calls_before_wrong_group = count( $GLOBALS['pinned_activity_card_calls'] );
$wrong_group_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $wrong_group_response === null, 'activity pinned from another group keeps the existing null response' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_wrong_group, 'wrong-group activity does not call the meeting card builder' );

// BuddyPress joins the author's account to every activity and reply it loads.
$pinned_account = static fn( int $user_id ): array => [ 'user_email' => "member-{$user_id}@example.test", 'user_login' => "login-{$user_id}" ];
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 710;
pinned_activity_row( 710, $pinned_account( 7 ) );
$GLOBALS['pinned_activity_feed'][710]->children = [ (object) ( [ 'id' => 711, 'user_id' => 8, 'action' => 'replied', 'content' => 'A reply', 'component' => 'activity', 'item_id' => 710, 'type' => 'activity_comment', 'date_recorded' => '2026-12-01 10:00:00' ] + $pinned_account( 8 ) ) ];
$account_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
$account_json = (string) json_encode( $account_response );
pinned_activity_assert( str_contains( $account_json, 'A reply' ) && 'Member 8' === $account_response['comments'][0]['user_name'], 'a pinned post keeps its replies and their display names' );
pinned_activity_assert( ! preg_match( '/user_email|user_login|@example\.test|login-\d/', $account_json ), 'a pinned post gives nobody\'s email address or login name' );

$GLOBALS['pinned_activity_group_access'][7][12] = false;
$calls_before_denied_group = count( $GLOBALS['pinned_activity_card_calls'] );
$denied_group_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $denied_group_response instanceof WP_Error && $denied_group_response->get_error_code() === 'rest_forbidden' && $denied_group_response->get_error_data()['status'] === 403, 'denied group access keeps its existing REST error semantics' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_denied_group, 'denied group request does not call the meeting card builder' );

$GLOBALS['pinned_activity_group_access'][7][12] = true;
$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 9999;
$calls_before_stale_pin = count( $GLOBALS['pinned_activity_card_calls'] );
$stale_pin_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $stale_pin_response === null, 'deleted activity pin keeps the existing null response' );
pinned_activity_assert( (int) $GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] === 9999, 'public read leaves a stale saved pin untouched' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_stale_pin, 'stale activity pin does not call the meeting card builder' );

$GLOBALS['pinned_activity_group_meta'][12]['iarf_pinned_activity_id'] = 700;
pinned_activity_row( 700 );
unset( $GLOBALS['pinned_activity_feed'][700] );
$calls_before_missing_feed_row = count( $GLOBALS['pinned_activity_card_calls'] );
$missing_feed_response = ( new IARF_Activity_Service() )->get_pinned_activity( pinned_activity_request() );
pinned_activity_assert( $missing_feed_response === null, 'a pin omitted by the BuddyPress activity query keeps the existing null response' );
pinned_activity_assert( count( $GLOBALS['pinned_activity_card_calls'] ) === $calls_before_missing_feed_row, 'missing BuddyPress result does not call the meeting card builder' );

echo "Pinned meeting response tests passed.\n";
