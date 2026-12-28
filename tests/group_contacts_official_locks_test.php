<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * What holds an official group's membership boundary: only a site
 * administrator may make it public, give it a parent, have it count inherited
 * members, or invite to it without being one of its admins. Refused for a
 * group admin in the app and through an agent alike; a group that is not
 * official is untouched. Covers the Network's own paths (the group service,
 * the hierarchy service, the contacts settings) and the two BuddyPress
 * filters that net every other path.
 *
 *   php tests/group_contacts_official_locks_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once "{$inc}/services/class-group-service.php";
require_once "{$inc}/services/class-group-hierarchy-service.php";

const G = 5;
const PARENT_GROUP = 6;
const PLAIN = 7;
const SITE_ADMIN = 1;
const GROUP_ADMIN = 2;
const MEMBER = 3;
const MOD = 4;
const MODERATOR = 10;
const SUPER_ADMIN = 11;
const PARENT_ADMIN = 12;
const OUTSIDER = 8;
const EDGES = 'wp_iarf_group_hierarchy_edges';

$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-locks-log' );
ini_set( 'error_log', $error_log );

// --- What BuddyPress and the Network's other files would provide ----------

/** A group as BuddyPress loads it: saving records the status it would store. */
final class Locks_Test_Group {
    public $id;
    public $name;
    public $slug;
    public $status;
    public $description = '';
    public function __construct( array $fields ) {
        foreach ( $fields as $key => $value ) $this->$key = $value;
    }
    public function save(): bool {
        $GLOBALS['saved_status'][] = [ $this->id, $this->status ];
        return true;
    }
}

function iarf_group_hierarchy_edges_table() { return EDGES; }
function groups_is_user_admin( $user_id, $group_id ) {
    return ! empty( IARF_Group_Contacts_Store::membership_facts_for( (int) $group_id, [ (int) $user_id ] )[ (int) $user_id ]['admin'] );
}
function groups_is_user_member( $user_id, $group_id ) { return false; }
function groups_check_for_membership_request( $user_id, $group_id ) { return false; }
function groups_check_user_has_invite( $user_id, $group_id ) { return false; }
function groups_invite_user( $args ) { $GLOBALS['invites'][] = [ (int) $args['group_id'], (int) $args['user_id'], (int) $args['inviter_id'] ]; return 1; }
function groups_create_group( $args ) { $GLOBALS['created'][] = $args; return (int) $args['group_id']; }
function is_super_admin( $user_id = 0 ) { return SUPER_ADMIN === (int) $user_id; }
function wp_kses_post( $value ) { return (string) $value; }
function iarf_security_audit_event( $event, $context = [] ) { $GLOBALS['audit'][] = [ $event, $context ]; }

/** @return string[] Log lines written since the last call. */
function logged(): array {
    global $error_log;
    $lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $error_log ) ) ) );
    file_put_contents( $error_log, '' );
    return $lines;
}

function locked_field( $result ): ?string {
    if ( ! $result instanceof WP_Error || 'group_official_locked' !== $result->get_error_code() ) return null;
    return 403 === ( $result->get_error_data()['status'] ?? 0 ) ? (string) ( $result->get_error_data()['field'] ?? '' ) : 'wrong status';
}

function code_of( $result ): string {
    return $result instanceof WP_Error ? $result->get_error_code() : 'ok';
}

function as_agent( callable $call ) {
    IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::AGENT );
    try {
        return $call();
    } finally {
        IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );
    }
}

$db = contacts_world();
$db->pdo->exec( 'CREATE TABLE ' . EDGES . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_group_id INTEGER NOT NULL, child_group_id INTEGER NOT NULL, status TEXT NOT NULL, is_primary INTEGER NOT NULL DEFAULT 0, requested_by INTEGER NOT NULL DEFAULT 0, approved_by INTEGER NOT NULL DEFAULT 0, created_at TEXT, activated_at TEXT, updated_at TEXT)' );
foreach ( [ G => 'Official', PARENT_GROUP => 'Parent', PLAIN => 'Plain' ] as $group_id => $name ) {
    contacts_group( $group_id, [ 'name' => $name ] );
    $GLOBALS['fixture_groups'][ $group_id ] = new Locks_Test_Group( $GLOBALS['fixture_groups'][ $group_id ] );
}
contacts_user( SITE_ADMIN, 'Sam Site', [ 'manage_options' ] );
contacts_user( MODERATOR, 'Bea Moderator', [ 'bp_moderate' ] );
contacts_user( SUPER_ADMIN, 'Sue Super' );
contacts_user( GROUP_ADMIN, 'Gale Admin' );
contacts_user( PARENT_ADMIN, 'Pat Parent' );
foreach ( [ G, PLAIN ] as $group_id ) {
    contacts_member( $group_id, GROUP_ADMIN, 'admin' );
    contacts_member( $group_id, MOD, 'mod' );
    contacts_member( $group_id, MEMBER );
    contacts_member( $group_id, SITE_ADMIN, 'admin' );
}
contacts_member( PARENT_GROUP, PARENT_ADMIN, 'admin' );
contacts_configure( G, [ 'api_access' => 'full', 'api_full_until' => null ] );
contacts_configure( PLAIN, [ 'api_access' => 'full', 'api_full_until' => null ] );
IARF_Group_Contacts_Official_Store::insert_designation( G, 'fake', [ '7' ], [ '7' => 'UN Advocacy' ], SITE_ADMIN );
IARF_Group_Contacts_Official_Store::forget();
check( IARF_Group_Contacts_Official_Store::is_official( G ) && ! IARF_Group_Contacts_Official_Store::is_official( PLAIN ), 'one group is official, one is not' );

// =========================================================================
// Who the locks hold
// =========================================================================

foreach ( [ 'manage_options' => SITE_ADMIN, 'a super admin' => SUPER_ADMIN ] as $how => $user_id ) {
    check( IARF_Group_Contacts_Official_Locks::is_site_admin( $user_id ), "a site administrator by {$how}" );
    check( ! IARF_Group_Contacts_Official_Locks::holds( G, $user_id ), "is not held ({$how})" );
}
check( ! IARF_Group_Contacts_Official_Locks::is_site_admin( MODERATOR ), 'bp_moderate alone is not a site administrator, as for the admin routes and the hierarchy' );
check( IARF_Group_Contacts_Official_Locks::holds( G, MODERATOR ), 'so a BuddyPress moderator is held' );
foreach ( [ 'a group admin' => GROUP_ADMIN, 'a member' => MEMBER, 'nobody' => 0 ] as $who => $user_id ) {
    check( IARF_Group_Contacts_Official_Locks::holds( G, $user_id ), "{$who} is held on an official group" );
    check( ! IARF_Group_Contacts_Official_Locks::holds( PLAIN, $user_id ), "{$who} is not held on another group" );
}
$refusal = IARF_Group_Contacts_Official_Locks::refusal( 'status' );
check_same( [ 'group_official_locked', 403, 'status' ], [ $refusal->get_error_code(), $refusal->get_error_data()['status'], $refusal->get_error_data()['field'] ], 'the refusal names the setting' );
check( str_contains( $refusal->get_error_message(), 'site administrator' ), 'and says a site administrator must change it' );

check_same( 'status', locked_field( IARF_Group_Contacts_Official_Locks::status( G, 'public', 'private', GROUP_ADMIN ) ), 'making it public is held' );
check_same( null, IARF_Group_Contacts_Official_Locks::status( G, 'hidden', 'private', GROUP_ADMIN ), 'private and hidden change between them' );
check_same( null, IARF_Group_Contacts_Official_Locks::status( G, 'public', 'public', GROUP_ADMIN ), 'a group already public stays as it is' );
check_same( null, IARF_Group_Contacts_Official_Locks::status( G, 'public', 'private', SITE_ADMIN ), 'a site administrator makes it public' );
check_same( null, IARF_Group_Contacts_Official_Locks::status( PLAIN, 'public', 'private', GROUP_ADMIN ), 'another group is untouched' );
check_same( 'invitations', locked_field( IARF_Group_Contacts_Official_Locks::invitation( G, MOD ) ), 'a moderator does not invite to an official group' );
check_same( [ null, null, null ], [ IARF_Group_Contacts_Official_Locks::invitation( G, GROUP_ADMIN ), IARF_Group_Contacts_Official_Locks::invitation( G, SITE_ADMIN ), IARF_Group_Contacts_Official_Locks::invitation( PLAIN, MOD ) ], 'its admins and site administrators do; another group is untouched' );

// =========================================================================
// Status and parent in the group's settings
// =========================================================================

$groups = new IARF_Group_Service();
$GLOBALS['saved_status'] = $GLOBALS['created'] = [];
wp_set_current_user( GROUP_ADMIN );
$refused = $groups->update_group_settings( G, [ 'name' => 'Renamed', 'status' => 'public' ] );
check_same( 'status', locked_field( $refused ), 'a group admin cannot make an official group public' );
check_same( [ [], [] ], [ $GLOBALS['created'], $GLOBALS['saved_status'] ], 'and nothing is saved, the name included' );
$refused = as_agent( static fn() => $groups->update_group_settings( G, [ 'status' => 'public' ] ) );
check_same( 'status', locked_field( $refused ), 'nor can their agent' );
$refused = $groups->update_group_settings( G, [ 'description' => 'New', 'parent_group_id' => PARENT_GROUP ] );
check_same( 'parent_group_id', locked_field( $refused ), 'nor give it a parent' );
check_same( [], $GLOBALS['created'], 'and nothing is saved' );
check_same( true, ( $groups->update_group_settings( G, [ 'status' => 'hidden' ] ) )['success'] ?? null, 'a group admin moves it between private and hidden' );
check_same( [ [ G, 'hidden' ] ], $GLOBALS['saved_status'], 'which is saved' );
$GLOBALS['fixture_groups'][ G ]->status = 'private';
check_same( true, ( $groups->update_group_settings( PLAIN, [ 'status' => 'public' ] ) )['success'] ?? null, 'another group is made public as before' );
wp_set_current_user( SITE_ADMIN );
$GLOBALS['saved_status'] = [];
check_same( true, ( $groups->update_group_settings( G, [ 'status' => 'public' ] ) )['success'] ?? null, 'a site administrator makes an official group public' );
check_same( [ [ G, 'public' ] ], $GLOBALS['saved_status'], 'which is saved' );
$GLOBALS['fixture_groups'][ G ]->status = 'private';
check_same( 'invalid_parent', code_of( $groups->update_group_settings( G, [ 'parent_group_id' => G ] ) ), 'a site administrator\'s parent goes past the lock to the hierarchy\'s own checks' );

// =========================================================================
// Parents through the hierarchy
// =========================================================================

$hierarchy = IARF_Group_Hierarchy_Service::instance();
check_same( 'parent_group_id', locked_field( $hierarchy->request_parent( G, PARENT_GROUP, GROUP_ADMIN ) ), 'a group admin cannot ask for a parent for an official group' );
check_same( 'parent_group_id', locked_field( as_agent( static fn() => $hierarchy->request_parent( G, PARENT_GROUP, GROUP_ADMIN ) ) ), 'nor through an agent' );
check_same( 0, $db->count( EDGES, '1 = 1' ), 'and no request is saved' );
check_same( 'invalid_parent', code_of( $hierarchy->request_parent( G, G, SITE_ADMIN ) ), 'a site administrator goes past the lock' );
check_same( 'invalid_parent', code_of( $hierarchy->request_parent( PLAIN, PLAIN, GROUP_ADMIN ) ), 'and so does a group admin of another group' );

$db->insert( EDGES, [ 'parent_group_id' => PARENT_GROUP, 'child_group_id' => G, 'status' => 'pending' ] );
$db->insert( EDGES, [ 'parent_group_id' => 20, 'child_group_id' => G, 'status' => 'active', 'is_primary' => 1 ] );
$db->insert( EDGES, [ 'parent_group_id' => 21, 'child_group_id' => G, 'status' => 'active' ] );
check_same( 'parent_group_id', locked_field( $hierarchy->approve_parent( G, PARENT_GROUP, PARENT_ADMIN ) ), 'the parent\'s admin cannot approve a parent for an official group' );
check_same( 'pending', $db->get_var( 'SELECT status FROM ' . EDGES . ' WHERE parent_group_id = ' . PARENT_GROUP ), 'the request stays pending' );
check_same( 'too_many_parents', code_of( $hierarchy->approve_parent( G, PARENT_GROUP, SITE_ADMIN ) ), 'a site administrator goes past the lock to the hierarchy\'s own checks' );
$db->query( 'DELETE FROM ' . EDGES );

// =========================================================================
// Counting inherited members
// =========================================================================

$settings = new IARF_Group_Contacts_Settings_Service();
$revision = static fn( int $group_id ) => (int) IARF_Group_Contacts_Settings::get( $group_id )['revision'];
$before = $revision( G );
check_same( 'include_inherited', locked_field( $settings->update( contacts_policy( G, GROUP_ADMIN ), $before, [ 'include_inherited' => true ] ) ), 'a group admin cannot count inherited members of an official group' );
check_same( 'include_inherited', locked_field( $settings->update( contacts_policy( G, GROUP_ADMIN, 'agent' ), $before, [ 'include_inherited' => true ] ) ), 'nor can their agent with every right' );
check_same( [ false, $before ], [ (bool) IARF_Group_Contacts_Settings::get( G )['include_inherited'], $revision( G ) ], 'and nothing changed' );
$changed = $settings->update( contacts_policy( G, SITE_ADMIN ), $before, [ 'include_inherited' => true ] );
check( is_array( $changed ) && ! empty( IARF_Group_Contacts_Settings::get( G )['include_inherited'] ), 'a site administrator who is a group admin turns it on' );
$off = $settings->update( contacts_policy( G, GROUP_ADMIN ), $revision( G ), [ 'include_inherited' => false ] );
check( is_array( $off ) && empty( IARF_Group_Contacts_Settings::get( G )['include_inherited'] ), 'turning it off is never held' );
check( is_array( $settings->update( contacts_policy( PLAIN, GROUP_ADMIN ), $revision( PLAIN ), [ 'include_inherited' => true ] ) ), 'another group counts inherited members as before' );

// =========================================================================
// Invitations
// =========================================================================

$GLOBALS['invites'] = [];
check_same( 'invitations', locked_field( $groups->send_invite( G, OUTSIDER, MOD ) ), 'a moderator does not invite to an official group' );
check_same( 'invitations', locked_field( as_agent( static fn() => $groups->send_invite( G, OUTSIDER, MEMBER ) ) ), 'nor a member through an agent' );
check_same( [], $GLOBALS['invites'], 'and nobody is invited' );
check_same( [ 'success' => true ], $groups->send_invite( G, OUTSIDER, GROUP_ADMIN ), 'a group admin invites' );
check_same( [ 'success' => true ], $groups->send_invite( G, OUTSIDER, SUPER_ADMIN ), 'so does a site administrator' );
check_same( 'invitations', locked_field( $groups->send_invite( G, OUTSIDER, MODERATOR ) ), 'but not a BuddyPress moderator who is not one' );
check_same( [ 'success' => true ], $groups->send_invite( PLAIN, OUTSIDER, MOD ), 'and a moderator of another group' );
check_same( [ [ G, OUTSIDER, GROUP_ADMIN ], [ G, OUTSIDER, SUPER_ADMIN ], [ PLAIN, OUTSIDER, MOD ] ], $GLOBALS['invites'], 'each invitation sent' );

// =========================================================================
// The BuddyPress filters
// =========================================================================

$GLOBALS['fixture_hooks'] = [];
IARF_Group_Contacts_Official_Locks::register_hooks();
check( has_filter( 'groups_group_status_before_save' ) && has_filter( 'bp_user_can' ), 'both filters are registered' );
logged();
$GLOBALS['audit'] = [];

wp_set_current_user( GROUP_ADMIN );
check_same( 'private', apply_filters( 'groups_group_status_before_save', 'public', G ), 'a group admin\'s change to public through BuddyPress keeps the stored status' );
check_same( [ [ 'contacts_official_locked', [ 'group_id' => G, 'actor_id' => GROUP_ADMIN, 'field' => 'status' ] ] ], $GLOBALS['audit'], 'and is audited' );
check_same( 1, count( logged() ), 'and logged once' );
apply_filters( 'groups_group_status_before_save', 'public', G );
check_same( 0, count( logged() ), 'not again for the same change' );
check_same( 'hidden', apply_filters( 'groups_group_status_before_save', 'hidden', G ), 'hidden passes' );
check_same( 'public', apply_filters( 'groups_group_status_before_save', 'public', PLAIN ), 'another group passes' );
wp_set_current_user( SUPER_ADMIN );
check_same( 'public', apply_filters( 'groups_group_status_before_save', 'public', G ), 'a site administrator\'s change passes' );

$can = static fn( $user_id, $group_id, $capability = 'groups_send_invitation', $retval = true ) => apply_filters( 'bp_user_can', $retval, $user_id, $capability, 1, [ 'group_id' => $group_id ] );
check_same( false, $can( MOD, G ), 'BuddyPress is told a moderator may not invite to an official group' );
check_same( false, $can( MEMBER, G ), 'nor a member' );
check_same( [ true, true, true ], [ $can( GROUP_ADMIN, G ), $can( SITE_ADMIN, G ), $can( MOD, PLAIN ) ], 'its admins and site administrators may; another group is untouched' );
check_same( true, $can( MOD, G, 'groups_access_group' ), 'other capabilities are untouched' );
check_same( false, $can( GROUP_ADMIN, G, 'groups_send_invitation', false ), 'and a refusal stays a refusal' );

// BuddyPress adds its own bp_user_can filter at priority 10 after the
// Network's hooks: it turns core's false into true from the group's
// invite_status. Ours must decide after it.
$GLOBALS['fixture_hooks'] = [];
IARF_Group_Contacts_Official_Locks::register_hooks();
add_filter( 'bp_user_can', static function ( $retval, $user_id, $capability, $site_id, $args ) {
    return 'groups_send_invitation' === $capability ? true : $retval;
}, 10, 5 );
$bp_can = static fn( $user_id, $group_id ) => apply_filters( 'bp_user_can', false, $user_id, 'groups_send_invitation', 0, [ 'group_id' => $group_id ] );
check_same( false, $bp_can( MEMBER, G ), 'a member BuddyPress lets invite is still refused on an official group' );
check_same( false, $bp_can( MODERATOR, G ), 'and so is a BuddyPress moderator' );
check_same( [ true, true, true ], [ $bp_can( MEMBER, PLAIN ), $bp_can( GROUP_ADMIN, G ), $bp_can( SITE_ADMIN, G ) ], 'another group, the group\'s admin and a site administrator keep BuddyPress\'s answer' );

// An operator's WP-CLI command without --user is not held; nobody signed in otherwise is.
wp_set_current_user( 0 );
check_same( 'private', apply_filters( 'groups_group_status_before_save', 'public', G ), 'nobody signed in is held outside WP-CLI' );
define( 'WP_CLI', true );
check( ! IARF_Group_Contacts_Official_Locks::holds( G, 0 ), 'an operator\'s WP-CLI command with no user is not held' );
check_same( 'public', apply_filters( 'groups_group_status_before_save', 'public', G ), 'so wp bp group update --status=public is saved' );
check( IARF_Group_Contacts_Official_Locks::holds( G, MEMBER ), 'a WP-CLI command run as a member still is' );

finish( 'group_contacts_official_locks_test' );
