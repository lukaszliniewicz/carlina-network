<?php
/**
 * Last activity is the same signal as the online list, so others see it only while the member shows when they are
 * online. The member always sees their own. The real preferences helper, the BuddyPress member enrichment, the member
 * search provider and the admin user rows run over small stand-ins for WordPress and BuddyPress.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['la_meta'] = [];
$GLOBALS['la_users'] = [];
$GLOBALS['la_viewer'] = 0;
$GLOBALS['la_active'] = [];
$GLOBALS['la_search_members'] = [];

function get_current_user_id() { return (int) $GLOBALS['la_viewer']; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['la_meta'][ (int) $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['la_meta'][ (int) $id ][ $key ] = $value; return true; }
function get_userdata( $id ) { return $GLOBALS['la_users'][ (int) $id ] ?? false; }
function get_avatar_url( $id ) { return ''; }
function bp_get_user_last_activity( $id ) { return $GLOBALS['la_active'][ (int) $id ] ?? ''; }
function bp_core_time_since( $date ) { return '2 hours'; }
function bp_core_fetch_avatar( $args ) { return ''; }
function bp_get_user_has_avatar( $id ) { return true; }
function iarf_user_is_site_administrator( $id ) { return false; }
function iarf_user_approval_status( $id ) { return 'approved'; }
function iarf_user_is_approved( $id ) { return true; }
function is_super_admin( $id ) { return false; }
function current_user_can( ...$args ) { return false; }
function home_url( $path = '' ) { return 'https://network.example' . $path; }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return $value; }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }

final class WP_REST_Response {
	public function __construct( private $data = null ) {}
	public function get_data() { return $this->data; }
	public function set_data( $data ) { $this->data = $data; }
}

final class BP_User_Query {
	public array $results = [];
	public function __construct( array $args ) {
		foreach ( $GLOBALS['la_search_members'] as $id ) {
			$this->results[] = (object) [ 'ID' => $id ];
		}
	}
}

final class Last_Activity_Test_Database {
	public $users = 'wp_users';
	public $usermeta = 'wp_usermeta';
	public array $ids = [];
	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
	public function prepare( $query, ...$args ) { return $query; }
	public function get_var( $query ) { return count( $this->ids ); }
	public function get_col( $query ) { return $this->ids; }
}
$GLOBALS['wpdb'] = new Last_Activity_Test_Database();

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-access-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-query.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-result.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-base.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-members.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-analytics-service.php';

function la_assert( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAILED: {$message}\n" );
		exit( 1 );
	}
}

/** Member 7 turns "Show when I am online" off; member 8 leaves it on (the default). */
function la_switch( int $member_id, bool $show_online ): void {
	$GLOBALS['la_meta'][ $member_id ][ IARF_NOTIFICATION_PREFERENCES_META_KEY ] = [
		'schema_version' => 7,
		'privacy'        => [ 'show_online' => $show_online ],
	];
}

function la_user( int $id, string $name ): object {
	return (object) [
		'ID'              => $id,
		'display_name'    => $name,
		'user_nicename'   => strtolower( str_replace( ' ', '-', $name ) ),
		'user_email'      => strtolower( str_replace( ' ', '', $name ) ) . '@example.test',
		'user_registered' => '2026-01-01 00:00:00',
		'roles'           => [ 'subscriber' ],
		'spam'            => 0,
		'deleted'         => 0,
	];
}

$GLOBALS['la_users'] = [
	1 => la_user( 1, 'Site Admin' ),
	7 => la_user( 7, 'Member Seven' ),
	8 => la_user( 8, 'Member Eight' ),
	9 => la_user( 9, 'Viewer Nine' ),
];
la_switch( 7, false );
la_switch( 8, true );
$GLOBALS['la_active'] = [ 7 => '2026-12-25 10:00:00', 8 => '2026-12-25 09:00:00' ];

// The helper: the member always sees their own; others see it only while the member shows online.
la_assert( iarf_member_shows_last_activity( 7, 7 ) === true, 'a member always sees their own last activity, even with the online list off' );
la_assert( iarf_member_shows_last_activity( 7, 9 ) === false, 'others do not see a last activity whose member has the online list off' );
la_assert( iarf_member_shows_last_activity( 8, 9 ) === true, 'others see a last activity whose member shows online' );
la_assert( iarf_member_shows_last_activity( 7, 1 ) === false, 'administrators are others too' );
la_assert( iarf_member_shows_last_activity( 0, 9 ) === false, 'no member, no last activity' );

// The BuddyPress members answer: the value is blanked to BuddyPress's own empty shape for others.
$enrichment = ( new ReflectionClass( IARF_API_Enrichment::class ) )->newInstanceWithoutConstructor();
$member_answer = static fn( int $id ): array => [
	'id'             => $id,
	'name'           => 'Name '. $id,
	'last_activity'  => [ 'timediff' => '2 hours', 'date' => '2026-12-25T10:00:00', 'date_gmt' => '2026-12-25T10:00:00+00:00' ],
	'latest_update'  => [ 'id' => 3, 'raw' => 'Hello', 'rendered' => 'Hello' ],
];
$empty_activity = [ 'timediff' => null, 'date' => null, 'date_gmt' => null ];

$GLOBALS['la_viewer'] = 9;
$answer = $enrichment->enrich_member( new WP_REST_Response( $member_answer( 7 ) ), null, null )->get_data();
la_assert( $answer['last_activity'] === $empty_activity, 'others get no last activity for a member who has the online list off' );
la_assert( $answer['id'] === 7 && $answer['name'] === 'Name 7' && $answer['latest_update']['rendered'] === 'Hello', 'the rest of the members answer is left as it was' );

$answer = $enrichment->enrich_member( new WP_REST_Response( $member_answer( 8 ) ), null, null )->get_data();
la_assert( $answer['last_activity']['timediff'] === '2 hours', 'others keep the last activity of a member who shows online' );

$GLOBALS['la_viewer'] = 7;
$answer = $enrichment->enrich_member( new WP_REST_Response( $member_answer( 7 ) ), null, null )->get_data();
la_assert( $answer['last_activity']['timediff'] === '2 hours', 'a member keeps seeing their own last activity' );

$GLOBALS['la_viewer'] = 9;
$without_extras = $enrichment->enrich_member( new WP_REST_Response( [ 'id' => 7, 'name' => 'Name 7' ] ), null, null )->get_data();
la_assert( ! array_key_exists( 'last_activity', $without_extras ), 'an answer without the extras does not gain a last activity' );

// A group's members list gives the same answer as the members list.
final class Last_Activity_Group_Request {
	public function get_param( $name ) { return null; }
	public function get_route() { return '/buddypress/v1/members'; }
}
$answer = $enrichment->enrich_group_member( new WP_REST_Response( $member_answer( 7 ) ), new Last_Activity_Group_Request(), null )->get_data();
la_assert( $answer['last_activity'] === $empty_activity, 'a group members list hides the last activity of a member who has the online list off' );
$answer = $enrichment->enrich_group_member( new WP_REST_Response( $member_answer( 8 ) ), new Last_Activity_Group_Request(), null )->get_data();
la_assert( $answer['last_activity']['timediff'] === '2 hours', 'a group members list keeps the last activity of a member who shows online' );

// The member search: the "Active … ago" text is not given to others while the member has the online list off.
$GLOBALS['la_search_members'] = [ 7, 8 ];
$members = new IARF_Search_Provider_Members();
$query = IARF_Search_Query::from_values( [ 'term' => 'member' ] );

$GLOBALS['la_viewer'] = 9;
$results = $members->search( $query, IARF_Search_Access_Context::current(), null );
$meta_by_id = [];
foreach ( $results as $result ) {
	$meta_by_id[ $result['id'] ] = $result['meta'];
}
la_assert( ( $meta_by_id[7] ?? '' ) === 'Network member', 'a member with the online list off is not shown as active to others' );
la_assert( ( $meta_by_id[8] ?? '' ) === 'Active 2 hours', 'a member who shows online is still shown as active to others' );

$GLOBALS['la_viewer'] = 7;
$results = $members->search( $query, IARF_Search_Access_Context::current(), null );
$own = array_values( array_filter( $results, static fn( array $result ): bool => $result['id'] === 7 ) );
la_assert( ( $own[0]['meta'] ?? '' ) === 'Active 2 hours', 'a member still sees their own activity in search' );

// The admin user rows: "Last seen" is the same signal, and an administrator is an other too.
global $wpdb;
$wpdb->ids = [ 7, 8 ];
$GLOBALS['la_meta'][7]['last_login'] = '2026-12-24 09:00:00';
$GLOBALS['la_meta'][8]['last_login'] = '2026-12-25 08:00:00';
$service = new IARF_Analytics_Service();

$GLOBALS['la_viewer'] = 1;
$rows = [];
foreach ( $service->get_stats_users( 1, '', 'registered' )['users'] as $row ) {
	$rows[ $row['id'] ] = $row;
}
la_assert( $rows[7]['last_login'] === null && $rows[7]['last_login_hidden'] === true, 'an administrator does not see the last login of a member who has the online list off' );
la_assert( $rows[8]['last_login'] === '2026-12-25 08:00:00' && $rows[8]['last_login_hidden'] === false, 'an administrator sees the last login of a member who shows online' );

$GLOBALS['la_viewer'] = 7;
$rows = [];
foreach ( $service->get_stats_users( 1, '', 'registered' )['users'] as $row ) {
	$rows[ $row['id'] ] = $row;
}
la_assert( $rows[7]['last_login'] === '2026-12-24 09:00:00' && $rows[7]['last_login_hidden'] === false, 'a member sees their own last login in the admin rows' );

echo "Member last activity visibility test passed.\n";
