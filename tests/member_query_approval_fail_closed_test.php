<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['member_filter_hooks'] = [];
$GLOBALS['member_filter_current_user'] = 0;
$GLOBALS['member_filter_manage_options'] = false;
$GLOBALS['member_filter_admin_ids'] = [ 44, 99 ];
$GLOBALS['member_filter_unapproved_ids'] = [ 4, 5, 99 ];
$GLOBALS['member_filter_user_queries'] = [];
$GLOBALS['member_filter_hidden_calls'] = [];
$GLOBALS['member_filter_visibility_sql_reads'] = 0;

final class MemberFilterWpdb {
    public string $usermeta = 'wp_usermeta';
    public function prepare( $query, ...$args ) { return (string) $query; }
    public function get_results( $query ) {
        $GLOBALS['member_filter_visibility_sql_reads']++;
        return [];
    }
}
$GLOBALS['wpdb'] = new MemberFilterWpdb();

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['member_filter_hooks'][ $hook ] = [ $callback, $priority, $accepted_args ];
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function get_current_user_id() { return (int) $GLOBALS['member_filter_current_user']; }
function current_user_can( $capability ) {
    return 'manage_options' === $capability && ! empty( $GLOBALS['member_filter_manage_options'] );
}
function iarf_user_is_site_administrator( $user_id ) {
    return in_array( (int) $user_id, $GLOBALS['member_filter_admin_ids'], true );
}
function iarf_user_is_approved( $user_id ) {
    return in_array( (int) $user_id, [ 99 ], true );
}
function bp_xprofile_get_meta( $field_id, $object_type, $meta_key ) {
    if ( ! in_array( (int) $field_id, [ 7, 8, 9, 10, 12 ], true ) ) return '';
    return 'default_visibility' === $meta_key ? 'public' : 'disabled';
}
function bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id ) {
    $GLOBALS['member_filter_hidden_calls'][] = [ (int) $user_id, (int) $viewer_id ];
    return [];
}
final class WP_User_Query {
    private array $args;
    public function __construct( array $args ) {
        $this->args = $args;
        $GLOBALS['member_filter_user_queries'][] = $args;
    }
    public function get_results() {
        return $GLOBALS['member_filter_unapproved_ids'];
    }
}
function iarf_get_xprofile_field_id( $names ) {
    $map = [
        'Country' => 7,
        'Chapter' => 8,
        'Member Organisation' => 9,
        'Function' => 10,
    ];
    foreach ( (array) $names as $name ) {
        if ( isset( $map[ $name ] ) ) return $map[ $name ];
    }
    return 0;
}

final class Member_Filter_Request {
    private array $params;
    public function __construct( array $params ) {
        $this->params = $params;
    }
    public function get_param( $name ) {
        return $this->params[ $name ] ?? null;
    }
}

function member_filter_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function iarf_unapproved_user_ids(): array|false { return false; }
function iarf_rest_is_client_request( $request ): bool { unset( $request ); return true; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$service = IARF_Member_Query_Privacy_Service::instance();
$listed = $service->filter_member_query_args( [], new Member_Filter_Request( [] ) );
member_filter_assert( ( $listed['include'] ?? null ) === [ 0 ], 'without the approval helper the member query lists nobody' );

echo "Member query approval fail-closed test passed.\n";
