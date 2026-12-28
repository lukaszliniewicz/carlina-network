<?php

define( 'ABSPATH', __DIR__ . '/' );

final class ProfileFilterWpdb {
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    public function prepare( $query, ...$args ) { unset( $args ); return (string) $query; }
    public function get_results( $query ) { unset( $query ); return []; }
}
$GLOBALS['wpdb'] = new ProfileFilterWpdb();

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { unset( $hook, $callback, $priority, $accepted_args ); }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { unset( $hook, $callback, $priority, $accepted_args ); }
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function get_current_user_id() { return 31; }
function current_user_can( $capability ) { unset( $capability ); return false; }
function iarf_user_is_site_administrator( $user_id ) { unset( $user_id ); return false; }
function iarf_user_is_approved( $user_id ) { unset( $user_id ); return true; }
function iarf_unapproved_user_ids(): array|false { return [ 4 ]; }
function iarf_rest_is_client_request( $request ) { unset( $request ); return false; }
function iarf_get_xprofile_field_id( $names ) { return in_array( 'Country', (array) $names, true ) ? 7 : 0; }

final class WP_User_Query {
    public function __construct( array $args ) { unset( $args ); }
    public function get_results() { return []; }
}

final class Profile_Filter_Request {
    private array $params;
    public function __construct( array $params ) {
        $this->params = $params;
    }
    public function get_param( $name ) {
        return $this->params[ $name ] ?? null;
    }
}

function profile_filter_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

// No BuddyPress hidden-fields helper is defined here: the Extended Profiles component is off.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$service = IARF_Member_Query_Privacy_Service::instance();

$plain = $service->filter_member_query_args( [], new Profile_Filter_Request( [] ) );
profile_filter_assert( ( $plain['exclude'] ?? null ) === [ 4 ], 'a query without a profile filter still hides the unapproved account' );
profile_filter_assert( ( $plain['include'] ?? null ) !== [ 0 ], 'a query without a profile filter still lists members' );

$profile = $service->filter_member_query_args(
    [ 'xprofile_query' => [ [ 'field' => 7, 'value' => 'NL', 'compare' => '=' ] ] ],
    new Profile_Filter_Request( [] )
);
profile_filter_assert( ( $profile['include'] ?? null ) === [ 0 ], 'a profile filter lists nobody without the hidden-fields helper' );

echo "Member query profile filter without the hidden-fields helper test passed.\n";
