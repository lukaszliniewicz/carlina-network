<?php
/**
 * A hidden or private group does not show itself to someone outside it. Each
 * route that takes a parent group ID for a join request answers as it would for
 * a group that does not exist. Members, site administrators and the group's own
 * admins still reach it, and public groups behave as before.
 *
 *   php tests/group_parent_visibility_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once "{$inc}/services/class-group-hierarchy-service.php";

const CHILD = 10;
const HIDDEN_PARENT = 50;
const PUBLIC_PARENT = 51;
const HIDDEN_CHILD = 52;
const MISSING = 99;
const SITE_ADMIN = 1;
const CHILD_ADMIN = 20;
const CHILD_AND_PARENT_MEMBER = 23;
const OUTSIDER = 40;
const PARENT_ADMIN = 41;
const EDGES = 'wp_iarf_group_hierarchy_edges';

// What BuddyPress would answer, read from the fixture's membership rows.
function groups_is_user_member( $user_id, $group_id ) {
	return (bool) $GLOBALS['wpdb']->get_var( sprintf(
		'SELECT COUNT(*) FROM wp_bp_groups_members WHERE group_id = %d AND user_id = %d AND is_confirmed = 1 AND is_banned = 0',
		(int) $group_id,
		(int) $user_id
	) );
}

function groups_is_user_admin( $user_id, $group_id ) {
	return (bool) $GLOBALS['wpdb']->get_var( sprintf(
		'SELECT COUNT(*) FROM wp_bp_groups_members WHERE group_id = %d AND user_id = %d AND is_admin = 1 AND is_confirmed = 1',
		(int) $group_id,
		(int) $user_id
	) );
}

function is_super_admin( $user_id = 0 ) {
	return false;
}

function groups_check_user_has_invite( $user_id, $group_id ) {
	return false;
}

function groups_check_for_membership_request( $user_id, $group_id ) {
	return false;
}

function groups_is_user_creator( $user_id, $group_id ) {
	return false;
}

function groups_delete_invite( $user_id, $group_id ) {
	return true;
}

function groups_delete_membership_request( $request_id, $user_id, $group_id ) {
	return true;
}

// Activating a parent brings its members into the subgroup as effective members, one row each.
final class BP_Groups_Member {
	public $group_id = 0;
	public $user_id = 0;
	public $inviter_id = 0;
	public $is_admin = 0;
	public $is_mod = 0;
	public $user_title = '';
	public $date_modified = '';
	public $is_confirmed = 0;

	public function __construct( $user_id = 0, $group_id = 0 ) {
		$this->user_id = (int) $user_id;
		$this->group_id = (int) $group_id;
	}

	public function save() {
		$GLOBALS['wpdb']->insert( 'wp_bp_groups_members', [
			'group_id'     => $this->group_id,
			'user_id'      => $this->user_id,
			'is_admin'     => (int) $this->is_admin,
			'is_mod'       => (int) $this->is_mod,
			'is_confirmed' => (int) $this->is_confirmed,
			'inviter_id'   => (int) $this->inviter_id,
		] );
		return true;
	}

	public function remove() {
		$GLOBALS['wpdb']->delete( 'wp_bp_groups_members', [ 'group_id' => $this->group_id, 'user_id' => $this->user_id ] );
		return true;
	}
}

if ( ! function_exists( 'bp_core_current_time' ) ) {
	function bp_core_current_time() {
		return '2026-12-25 00:00:00';
	}
}

// Approval keeps the child's legacy parent link in step through BuddyPress.
function groups_create_group( $args ) {
	$GLOBALS['legacy_parent_links'][] = $args;
	return (int) $args['group_id'];
}

// Activating a parent marks the child as a subgroup.
function bp_groups_set_group_type( $group_id, $type, $append = false ) {
	$GLOBALS['group_types'][] = [ (int) $group_id, $type ];
	return true;
}

function bp_groups_remove_group_type( $group_id, $type ) {
	$GLOBALS['group_types'][] = [ (int) $group_id, '' ];
	return true;
}

function iarf_group_hierarchy_edges_table() {
	return EDGES;
}

$failures = [];
$checks = 0;

function rule_check( bool $condition, string $message ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
}

/** @return array{0:mixed,1:bool} The result, and whether the request reached the save statement. */
function attempt( callable $call ): array {
	$db = $GLOBALS['wpdb'];
	$before = count( $db->statements );
	$result = null;
	try {
		$result = $call();
	} catch ( RuntimeException $error ) {
		// The fixture logs each statement before it runs, and stops at SQL it cannot run (the upsert).
	}
	$saved = array_filter(
		array_slice( $db->statements, $before ),
		static fn( string $sql ): bool => str_contains( $sql, 'INSERT INTO ' . EDGES )
	);
	return [ $result, [] !== $saved ];
}

function refusal( $result ): string {
	return is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : 'not refused';
}

function reset_edges( array $rows ): void {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->exec( 'DELETE FROM ' . EDGES );
	foreach ( $rows as [ $parent, $child, $status ] ) {
		$pdo->exec( sprintf(
			"INSERT INTO %s (parent_group_id, child_group_id, status, is_primary, requested_by, approved_by, created_at, updated_at) VALUES (%d, %d, '%s', 1, %d, 0, '2026-12-24 00:00:00', '2026-12-24 00:00:00')",
			EDGES,
			$parent,
			$child,
			$status,
			CHILD_ADMIN
		) );
	}
}

$db = contacts_world();
$db->pdo->exec( 'CREATE TABLE ' . EDGES . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_group_id INTEGER NOT NULL, child_group_id INTEGER NOT NULL, status TEXT NOT NULL, is_primary INTEGER NOT NULL DEFAULT 0, requested_by INTEGER NOT NULL DEFAULT 0, approved_by INTEGER NOT NULL DEFAULT 0, created_at TEXT, activated_at TEXT, updated_at TEXT, UNIQUE (parent_group_id, child_group_id))' );

// Activating a parent seeds the child's inherited grants, which carry a creation time.
$db->pdo->exec( 'ALTER TABLE wp_iarf_group_membership_grants ADD COLUMN created_at TEXT' );

contacts_user( SITE_ADMIN, 'Site administrator', [ 'manage_options' ] );
contacts_user( CHILD_ADMIN, 'Child admin' );
contacts_user( CHILD_AND_PARENT_MEMBER, 'Child admin and parent member' );
contacts_user( OUTSIDER, 'Outsider' );
contacts_group( CHILD, [ 'name' => 'Child group', 'status' => 'public', 'enabled' => false ] );
contacts_group( HIDDEN_PARENT, [ 'name' => 'Hidden board', 'status' => 'hidden', 'enabled' => false ] );
contacts_group( PUBLIC_PARENT, [ 'name' => 'Public parent', 'status' => 'public', 'enabled' => false ] );
contacts_member( CHILD, CHILD_ADMIN, 'admin' );
contacts_member( CHILD, CHILD_AND_PARENT_MEMBER, 'admin' );
contacts_member( HIDDEN_PARENT, CHILD_AND_PARENT_MEMBER, 'member' );

$hierarchy = IARF_Group_Hierarchy_Service::instance();

// Asking for a parent: a hidden group answers exactly as a missing one does.
reset_edges( [] );
[ $hidden, $hidden_saved ] = attempt( static fn() => $hierarchy->request_parent( CHILD, HIDDEN_PARENT, CHILD_ADMIN ) );
[ $missing, $missing_saved ] = attempt( static fn() => $hierarchy->request_parent( CHILD, MISSING, CHILD_ADMIN ) );
rule_check( is_wp_error( $hidden ) && 'group_not_found' === $hidden->get_error_code(), 'A hidden parent must be refused to an outsider as a group that does not exist (got ' . refusal( $hidden ) . ').' );
rule_check( refusal( $hidden ) === refusal( $missing ), 'A hidden parent and a missing one must be refused in the same words (' . refusal( $hidden ) . ' / ' . refusal( $missing ) . ').' );
rule_check( ! $hidden_saved && ! $missing_saved, 'Nothing may be filed as a join request for a hidden parent.' );

[ $public, $public_saved ] = attempt( static fn() => $hierarchy->request_parent( CHILD, PUBLIC_PARENT, CHILD_ADMIN ) );
rule_check( $public_saved, 'A public parent must still accept a request from a child admin (got ' . refusal( $public ) . ').' );

[ , $admin_saved ] = attempt( static fn() => $hierarchy->request_parent( CHILD, HIDDEN_PARENT, SITE_ADMIN ) );
rule_check( $admin_saved, 'A site administrator must still reach a hidden parent.' );

[ $member, $member_saved ] = attempt( static fn() => $hierarchy->request_parent( CHILD, HIDDEN_PARENT, CHILD_AND_PARENT_MEMBER ) );
rule_check( $member_saved, 'A member of the hidden parent must still reach it (got ' . refusal( $member ) . ').' );

// Approving a request: an outsider gets the answer for no pending request.
reset_edges( [ [ HIDDEN_PARENT, CHILD, 'pending' ] ] );
$outsider_hidden = $hierarchy->approve_parent( CHILD, HIDDEN_PARENT, OUTSIDER );
$outsider_missing = $hierarchy->approve_parent( CHILD, MISSING, OUTSIDER );
rule_check( is_wp_error( $outsider_hidden ) && 'relationship_not_pending' === $outsider_hidden->get_error_code(), 'An outsider approving a request to a hidden parent must get the answer for no pending request (got ' . refusal( $outsider_hidden ) . ').' );
rule_check( refusal( $outsider_hidden ) === refusal( $outsider_missing ), 'Approval of a hidden parent and of a missing one must be refused in the same words.' );

// Removing a relationship: an outsider gets the answer for no relationship.
reset_edges( [ [ HIDDEN_PARENT, CHILD, 'active' ] ] );
$removed_outsider_hidden = $hierarchy->remove_parent( CHILD, HIDDEN_PARENT, OUTSIDER );
$removed_outsider_missing = $hierarchy->remove_parent( CHILD, MISSING, OUTSIDER );
rule_check( is_wp_error( $removed_outsider_hidden ) && 'relationship_not_found' === $removed_outsider_hidden->get_error_code(), 'An outsider removing a hidden parent must get the answer for no relationship (got ' . refusal( $removed_outsider_hidden ) . ').' );
rule_check( refusal( $removed_outsider_hidden ) === refusal( $removed_outsider_missing ), 'Removal for a hidden parent and a missing one must be refused in the same words.' );

$child_removes = $hierarchy->remove_parent( CHILD, HIDDEN_PARENT, CHILD_ADMIN );
rule_check( ! is_wp_error( $child_removes ) || ! in_array( $child_removes->get_error_code(), [ 'relationship_not_found', 'relationship_permission_denied' ], true ), 'The child\'s admin must still be able to remove a link to a hidden parent (got ' . refusal( $child_removes ) . ').' );

// What a viewer is told about hidden parents and subgroups. A hidden group, and any request or link that names one, is
// for its members, its administrators and site administrators; everyone else sees the hierarchy without it.
if ( ! function_exists( 'bp_core_fetch_avatar' ) ) {
	function bp_core_fetch_avatar( $args = [] ) {
		return '';
	}
}
function visible_ids( array $groups ): array {
	return array_map( static fn( $group ) => (int) $group['id'], $groups );
}
function related_ids( array $rows, string $key ): array {
	return array_map( static fn( $row ) => (int) $row[ $key ]['id'], $rows );
}

contacts_group( HIDDEN_CHILD, [ 'name' => 'Hidden subgroup', 'status' => 'hidden', 'enabled' => false ] );
contacts_member( HIDDEN_CHILD, CHILD_AND_PARENT_MEMBER, 'member' );
foreach ( [ CHILD, HIDDEN_PARENT, PUBLIC_PARENT, HIDDEN_CHILD ] as $shown_group ) {
	$GLOBALS['fixture_groups'][ $shown_group ]['total_member_count'] = 0;
}

reset_edges( [ [ HIDDEN_PARENT, CHILD, 'active' ], [ PUBLIC_PARENT, CHILD, 'active' ] ] );
foreach ( [ 'signed-out visitor' => 0, 'outsider' => OUTSIDER, 'child admin' => CHILD_ADMIN ] as $viewer_label => $viewer ) {
	$data = $hierarchy->get_hierarchy_data( CHILD, true, false, false, $viewer );
	rule_check( visible_ids( $data['parent_groups'] ) === [ PUBLIC_PARENT ], "A hidden parent must be left out of the hierarchy for the {$viewer_label}." );
	rule_check( 1 === $data['parent_count'] && true === $data['is_subgroup'], "The parent count must leave out a hidden parent for the {$viewer_label}." );
}
foreach ( [ 'member of the hidden parent' => CHILD_AND_PARENT_MEMBER, 'site administrator' => SITE_ADMIN ] as $viewer_label => $viewer ) {
	$data = $hierarchy->get_hierarchy_data( CHILD, true, false, false, $viewer );
	rule_check( in_array( HIDDEN_PARENT, visible_ids( $data['parent_groups'] ), true ), "The {$viewer_label} must still see the hidden parent." );
}

reset_edges( [ [ HIDDEN_PARENT, CHILD, 'active' ] ] );
$alone = $hierarchy->get_hierarchy_data( CHILD, false, false, false, OUTSIDER );
rule_check( false === $alone['is_subgroup'] && 0 === $alone['parent_count'], 'A group whose only parent is hidden must look top-level to an outsider.' );

reset_edges( [ [ PUBLIC_PARENT, CHILD, 'active' ], [ PUBLIC_PARENT, HIDDEN_CHILD, 'active' ] ] );
$outsider_subgroups = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, true, false, false, OUTSIDER );
rule_check( visible_ids( $outsider_subgroups['subgroups'] ) === [ CHILD ], 'A hidden subgroup must be left out of the subgroup list for an outsider.' );
$outsider_count = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, false, false, false, OUTSIDER );
rule_check( 1 === $outsider_count['subgroup_count'], 'A hidden subgroup must not be counted for an outsider (got ' . $outsider_count['subgroup_count'] . ').' );
$member_subgroups = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, true, false, false, CHILD_AND_PARENT_MEMBER );
rule_check( in_array( HIDDEN_CHILD, visible_ids( $member_subgroups['subgroups'] ), true ), 'A member of a hidden subgroup must still see it.' );

reset_edges( [ [ HIDDEN_PARENT, CHILD, 'pending' ], [ PUBLIC_PARENT, CHILD, 'active' ] ] );
$outsider_links = $hierarchy->get_hierarchy_data( CHILD, false, false, true, OUTSIDER );
rule_check( ! in_array( HIDDEN_PARENT, related_ids( $outsider_links['parent_relationships'], 'parent_group' ), true ), 'A relationship to a hidden parent must be left out for an outsider.' );
$member_links = $hierarchy->get_hierarchy_data( CHILD, false, false, true, CHILD_AND_PARENT_MEMBER );
rule_check( in_array( HIDDEN_PARENT, related_ids( $member_links['parent_relationships'], 'parent_group' ), true ), 'A member of a hidden parent must still see the relationship.' );

reset_edges( [ [ PUBLIC_PARENT, HIDDEN_CHILD, 'pending' ] ] );
$outsider_requests = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, false, false, true, OUTSIDER );
rule_check( [] === $outsider_requests['incoming_parent_requests'], 'A request from a hidden subgroup must be left out for an outsider.' );
$member_requests = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, false, false, true, CHILD_AND_PARENT_MEMBER );
rule_check( [ HIDDEN_CHILD ] === related_ids( $member_requests['incoming_parent_requests'], 'child_group' ), 'A member of a hidden subgroup must still see its request.' );
contacts_member( PUBLIC_PARENT, PARENT_ADMIN, 'admin' );
$admin_requests = $hierarchy->get_hierarchy_data( PUBLIC_PARENT, false, false, true, PARENT_ADMIN );
rule_check( [ HIDDEN_CHILD ] === related_ids( $admin_requests['incoming_parent_requests'], 'child_group' ), 'The administrator who must answer a hidden group\'s request must see it.' );

// A parent administrator decides a request to a hidden subgroup without belonging to it. The answer is the
// parent group's hierarchy, so no count of the subgroup goes back to them.
contacts_member( HIDDEN_PARENT, PARENT_ADMIN, 'admin' );
contacts_member( CHILD, OUTSIDER, 'member' );
reset_edges( [ [ HIDDEN_PARENT, CHILD, 'pending' ] ] );
$approved = $hierarchy->approve_parent( CHILD, HIDDEN_PARENT, PARENT_ADMIN );
rule_check( ! is_wp_error( $approved ), 'The administrator of a parent must be able to approve its pending request (got ' . refusal( $approved ) . ').' );
rule_check( 0 === $approved['parent_count'] && [ CHILD ] === visible_ids( $approved['subgroups'] ), 'A parent administrator must be answered with the parent group, which lists the subgroup under it.' );

reset_edges( [ [ HIDDEN_PARENT, CHILD, 'active' ] ] );
$child_counts = $hierarchy->get_hierarchy_data( CHILD, false, true, false, PARENT_ADMIN )['membership_counts'];
$parent_counts = $hierarchy->get_hierarchy_data( HIDDEN_PARENT, false, true, false, PARENT_ADMIN )['membership_counts'];
rule_check( $child_counts !== $parent_counts, 'The fixture must give the subgroup and its parent different membership counts.' );
$removed = $hierarchy->remove_parent( CHILD, HIDDEN_PARENT, PARENT_ADMIN );
rule_check( ! is_wp_error( $removed ), 'The administrator of a parent must be able to remove the link (got ' . refusal( $removed ) . ').' );
rule_check(
    $removed['membership_counts'] === $hierarchy->get_hierarchy_data( HIDDEN_PARENT, true, true, false, PARENT_ADMIN )['membership_counts'],
    'A parent administrator removing a link must get the parent group\'s counts, not the subgroup\'s.'
);

if ( [] !== $failures ) {
	foreach ( $failures as $failure ) {
		fwrite( STDERR, "Group parent visibility failed: {$failure}\n" );
	}
	exit( 1 );
}
echo "Group parent visibility passed ({$checks} checks).\n";
