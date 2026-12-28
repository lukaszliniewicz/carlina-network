<?php
/**
 * Activity context answers 404 unless the caller may view the activity.
 *
 * resolve_activity_context previously returned the owning group name, slug
 * and topic for any logged-in caller, whatever the activity's visibility.
 * It now applies the same iarf_user_can_view_activity() guard as the
 * activity read routes, and reads the activity id from the URL segment.
 * The guard and its topic-access helpers are the real ones, driven by the
 * same in-memory fixtures as stage1_activity_visibility_test.php.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['activity_context_groups'] = [
    10 => (object) [ 'id' => 10, 'status' => 'public', 'slug' => 'public-group', 'name' => 'Public Group' ],
    20 => (object) [ 'id' => 20, 'status' => 'private', 'slug' => 'private-group', 'name' => 'Private Group' ],
];
$GLOBALS['activity_context_members'] = [
    7 => [ 20 ],
];
$GLOBALS['activity_context_admins'] = [ 99 => true ];
$GLOBALS['activity_context_topic_grants'] = [];
$GLOBALS['activity_context_meta'] = [
    4 => [ 'iarf_topic_title' => 'Members topic' ],
];
$GLOBALS['activity_context_activities'] = [];
$GLOBALS['activity_context_current_user'] = 8;

final class Activity_Context_WPDB {
    public string $prefix = 'wp_';

    public function prepare( $query, ...$args ) { return [ 'query' => $query, 'args' => $args ]; }
    public function get_var( $prepared ) { return null; }
}
$GLOBALS['wpdb'] = new Activity_Context_WPDB();

final class BP_Activity_Activity {
    public function __construct( int $id ) {
        $source = $GLOBALS['activity_context_activities'][ $id ] ?? null;
        if ( $source ) foreach ( get_object_vars( $source ) as $key => $value ) $this->{$key} = $value;
    }
}

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function get_status(): int { return $this->status; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function add_action( ...$args ): void {}
function get_option( $key, $default = false ) { return $default; }
function update_option( ...$args ): bool { return true; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function user_can( $user_id, $capability ): bool { return ! empty( $GLOBALS['activity_context_admins'][(int) $user_id] ); }
function is_super_admin( $user_id = null ): bool { return ! empty( $GLOBALS['activity_context_admins'][(int) $user_id] ); }
function groups_get_group( $args ) { return $GLOBALS['activity_context_groups'][(int) ( $args['group_id'] ?? 0 )] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return false; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }
function groups_is_user_member( $user_id, $group_id ): bool {
    return in_array( (int) $group_id, $GLOBALS['activity_context_members'][(int) $user_id] ?? [], true );
}
function get_current_user_id(): int { return (int) $GLOBALS['activity_context_current_user']; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    return $GLOBALS['activity_context_meta'][(int) $activity_id][(string) $key] ?? '';
}
function bp_activity_update_meta( ...$args ): bool { return true; }
function iarf_user_is_approved( $user_id ): bool { return true; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';

final class Activity_Context_Service {
    use IARF_Activity_Topic_Endpoints_Trait;
}

/** Request double with the URL segment kept apart from query parameters. */
final class Activity_Context_Request implements ArrayAccess {
    /**
     * @param array<string,mixed> $url   URL segment parameters.
     * @param array<string,mixed> $query Query parameters.
     */
    public function __construct(
        private array $url = [],
        private array $query = []
    ) {}

    public function get_url_params(): array { return $this->url; }
    public function get_query_params(): array { return $this->query; }
    public function get_param( $name ) {
        if ( isset( $this->query[ (string) $name ] ) ) return $this->query[ (string) $name ];
        return $this->url[ (string) $name ] ?? null;
    }

    public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
    public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
    public function offsetSet( $offset, $value ): void { $this->url[ (string) $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->url[ (string) $offset ] ); }
}

function activity_context_activity( int $id, int $group_id, int $author_id ): object {
    $activity = (object) [
        'id' => $id,
        'type' => 'activity_update',
        'component' => $group_id > 0 ? 'groups' : 'activity',
        'item_id' => $group_id,
        'user_id' => $author_id,
        'hide_sitewide' => 0,
        'is_spam' => 0,
    ];
    $GLOBALS['activity_context_activities'][ $id ] = $activity;
    return $activity;
}

$passes = 0;
function activity_context_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

activity_context_activity( 3, 10, 6 );  // Public group.
activity_context_activity( 4, 20, 6 );  // Private group, topic "Members topic".
activity_context_activity( 5, 0, 6 );   // Sitewide.

$service = new Activity_Context_Service();

// A stranger to the private group gets the same 404 as a missing activity:
// no group name, slug or topic leaks through the context answer.
$GLOBALS['activity_context_current_user'] = 8;
$result = $service->resolve_activity_context( new Activity_Context_Request( [ 'id' => '4' ] ) );
activity_context_assert( $result instanceof WP_Error, 'hidden activity context is refused' );
activity_context_assert(
    'activity_not_found' === $result->get_error_code() && 404 === ( $result->get_error_data()['status'] ?? 0 ),
    'hidden activity context answers 404 activity_not_found'
);

// A query id naming a visible activity does not rescue the hidden URL one.
$result = $service->resolve_activity_context( new Activity_Context_Request( [ 'id' => '4' ], [ 'id' => '3' ] ) );
activity_context_assert(
    $result instanceof WP_Error && 'activity_not_found' === $result->get_error_code(),
    'the context lookup follows the URL activity, not a query id'
);

// A group member still resolves the full context.
$GLOBALS['activity_context_current_user'] = 7;
$result = $service->resolve_activity_context( new Activity_Context_Request( [ 'id' => '4' ] ) );
activity_context_assert( $result instanceof WP_REST_Response, 'a member resolves the private activity context' );
$data = $result->get_data();
activity_context_assert(
    'Private Group' === ( $data['group_name'] ?? null )
        && 'private-group' === ( $data['group_slug'] ?? null )
        && 'Members topic' === ( $data['topic_title'] ?? null )
        && true === ( $data['can_view'] ?? null ),
    'the member context keeps group, topic and can_view'
);

// A sitewide activity resolves for any signed-in caller.
$GLOBALS['activity_context_current_user'] = 8;
$result = $service->resolve_activity_context( new Activity_Context_Request( [ 'id' => '5' ] ) );
activity_context_assert(
    $result instanceof WP_REST_Response && 5 === ( $result->get_data()['root_id'] ?? null ),
    'a sitewide activity context still resolves'
);

echo "Activity context visibility tests passed ({$passes} assertions).\n";
