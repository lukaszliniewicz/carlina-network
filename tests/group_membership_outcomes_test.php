<?php
/**
 * What adding, inviting, promoting, demoting and removing a member does to the membership rows, the grants,
 * the notifications and the mails, for a direct member, a member through the parent group, an invited person,
 * a person with an open request and a person who was removed. The real group service and hierarchy run over an
 * in-memory copy of the BuddyPress member table; BuddyPress itself is stood in by the functions below.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

// People. 9 is the site administrator who acts; the others are the five cases.
const ACTOR = 9;
const DIRECT = 101;      // A direct member of group 35.
const THROUGH_PARENT = 102; // A member of parent 34 whose membership of 35 comes only from it.
const INVITED = 103;     // Invited to 35, not yet answered.
const REQUESTED = 104;   // Asked to join 35, not yet answered.
const REMOVED = 105;     // Was a member of 35, is not any more.
const CHILD = 35;
const PARENT = 34;

$GLOBALS['names'] = [ ACTOR => 'Site Admin', DIRECT => 'Ana', THROUGH_PARENT => 'Ben', INVITED => 'Chi', REQUESTED => 'Dee', REMOVED => 'Eli' ];
$GLOBALS['log'] = [];
$GLOBALS['failures'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['pdo'] = null;

function outcome_log( string $kind, $value ): void {
    $GLOBALS['log'][ $kind ][] = $value;
}

function outcome_reset_log(): void {
    $GLOBALS['log'] = [ 'notifications' => [], 'mails' => [], 'bp_invites' => [] ];
}

// WordPress hooks, dispatched in priority order.
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
    $GLOBALS['hooks'][ $hook ][] = [ $priority, $callback ];
}

function do_action( string $hook, ...$args ): void {
    outcome_dispatch( $hook, $args );
}

function do_action_ref_array( string $hook, array $args ): void {
    outcome_dispatch( $hook, $args );
}

function outcome_dispatch( string $hook, array $args ): void {
    $callbacks = $GLOBALS['hooks'][ $hook ] ?? [];
    usort( $callbacks, static fn( $a, $b ) => $a[0] <=> $b[0] );
    foreach ( $callbacks as [ , $callback ] ) {
        call_user_func_array( $callback, $args );
    }
}

function apply_filters( string $hook, $value, ...$args ) { return $value; }
function do_action_deprecated( ...$args ): void {}
function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function current_time( string $type, bool $gmt = false ): string { return '2026-12-26 10:00:00'; }
function bp_core_current_time(): string { return '2026-12-26 10:00:00'; }
function get_current_user_id(): int { return ACTOR; }
function user_can( int $user_id, string $capability ): bool { return ACTOR === $user_id && 'manage_options' === $capability; }
function is_super_admin( $user_id = null ): bool { return false; }
function bp_current_user_can( string $capability ): bool { return 'bp_moderate' === $capability && ACTOR === get_current_user_id(); }
function bp_is_active( string $component ): bool { return true; }
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id, $kind ): bool { return true; }
function bp_core_get_user_displayname( $user_id ) { return $GLOBALS['names'][ (int) $user_id ] ?? false; }
function bp_core_fetch_avatar( array $args ): string { return 'https://example.test/avatar.png'; }
function bp_get_group_url( $group ): string { return 'https://example.test/group/' . $group->slug . '/'; }
function get_userdata( $user_id ) {
    $name = $GLOBALS['names'][ (int) $user_id ] ?? null;
    return null === $name ? false : (object) [ 'ID' => (int) $user_id, 'display_name' => $name, 'user_email' => 'user' . (int) $user_id . '@example.test' ];
}
function wp_next_scheduled( string $hook ) { return time(); }
function wp_schedule_event( ...$args ): bool { return true; }
function bp_groups_set_group_type( ...$args ): bool { return true; }
function bp_groups_remove_group_type( ...$args ): bool { return true; }
function groups_create_group( array $args ): int { return (int) $args['group_id']; }

// Groups: the parent is public; the child is public too, so the visibility rules do not hide anything.
function groups_get_group( array $args ) {
    $id = (int) ( $args['group_id'] ?? 0 );
    if ( PARENT !== $id && CHILD !== $id ) return false;
    return (object) [ 'id' => $id, 'name' => PARENT === $id ? 'Parent Chapter' : 'Child Chapter', 'slug' => 'chapter-' . $id, 'status' => 'public', 'total_member_count' => 0 ];
}
function groups_is_user_creator( int $user_id, int $group_id ): bool { return false; }

/** @return object|null The member row for one user in one group, as BuddyPress stores it. */
function outcome_row( int $user_id, int $group_id ) {
    $statement = $GLOBALS['pdo']->prepare( 'SELECT * FROM wp_bp_groups_members WHERE group_id = ? AND user_id = ? LIMIT 1' );
    $statement->execute( [ $group_id, $user_id ] );
    $row = $statement->fetch( PDO::FETCH_OBJ );
    return $row ?: null;
}

function groups_is_user_member( int $user_id, int $group_id ): bool {
    $row = outcome_row( $user_id, $group_id );
    return $row && 1 === (int) $row->is_confirmed && 0 === (int) $row->is_banned;
}
function groups_is_user_admin( int $user_id, int $group_id ): bool {
    $row = outcome_row( $user_id, $group_id );
    return $row && 1 === (int) $row->is_confirmed && 1 === (int) $row->is_admin;
}
function groups_check_user_has_invite( int $user_id, int $group_id, string $type = 'sent' ): bool {
    $row = outcome_row( $user_id, $group_id );
    return $row && 0 === (int) $row->is_confirmed && 1 === (int) $row->invite_sent;
}
function groups_check_for_membership_request( int $user_id, int $group_id ): bool {
    $row = outcome_row( $user_id, $group_id );
    return $row && 0 === (int) $row->is_confirmed && 0 === (int) $row->invite_sent;
}
function groups_delete_invite( int $user_id, int $group_id, $inviter_id = false ): bool {
    $GLOBALS['pdo']->prepare( 'DELETE FROM wp_bp_groups_members WHERE group_id = ? AND user_id = ? AND is_confirmed = 0 AND invite_sent = 1' )->execute( [ $group_id, $user_id ] );
    return true;
}
function groups_delete_membership_request( $request_id, int $user_id, int $group_id ): bool {
    $GLOBALS['pdo']->prepare( 'DELETE FROM wp_bp_groups_members WHERE group_id = ? AND user_id = ? AND is_confirmed = 0 AND invite_sent = 0' )->execute( [ $group_id, $user_id ] );
    return true;
}

/** BuddyPress's invitation: an unconfirmed row, and one invitation mail when it is sent. */
function groups_invite_user( array $args ): bool {
    $GLOBALS['pdo']->prepare(
        'INSERT INTO wp_bp_groups_members (group_id, user_id, inviter_id, is_confirmed, invite_sent, date_modified) VALUES (?, ?, ?, 0, ?, ?)'
    )->execute( [ (int) $args['group_id'], (int) $args['user_id'], (int) $args['inviter_id'], ! empty( $args['send_invite'] ) ? 1 : 0, bp_core_current_time() ] );
    if ( ! empty( $args['send_invite'] ) ) {
        outcome_log( 'bp_invites', [ 'user' => (int) $args['user_id'], 'group' => (int) $args['group_id'], 'inviter' => (int) $args['inviter_id'] ] );
    }
    return true;
}

function groups_join_group( $group_id, $user_id = 0 ): bool {
    groups_delete_invite( (int) $user_id, (int) $group_id );
    groups_delete_membership_request( null, (int) $user_id, (int) $group_id );
    if ( groups_is_user_member( (int) $user_id, (int) $group_id ) ) return true;
    $member = new BP_Groups_Member();
    $member->group_id = (int) $group_id;
    $member->user_id = (int) $user_id;
    $member->is_confirmed = 1;
    return $member->save();
}

function bp_notifications_add_notification( array $args ): bool {
    outcome_log( 'notifications', [ 'user' => (int) $args['user_id'], 'action' => $args['component_action'] ] );
    return true;
}

function iarf_send_notification_email( array $args ): bool {
    outcome_log( 'mails', [ 'to' => $args['to'], 'subject' => $args['subject'] ] );
    return true;
}

final class IARF_Email_Delivery_Service {}
final class IARF_Outbound_Email {}

/** BuddyPress's member object: loads its row, saves it through the hooks, and removes it. */
final class BP_Groups_Member {
    public int $id = 0;
    public int $group_id = 0;
    public int $user_id = 0;
    public int $inviter_id = 0;
    public int $is_admin = 0;
    public int $is_mod = 0;
    public int $is_banned = 0;
    public string $user_title = '';
    public string $date_modified = '';
    public int $is_confirmed = 0;
    public int $invite_sent = 0;

    public function __construct( int $user_id = 0, int $group_id = 0 ) {
        if ( ! $user_id || ! $group_id ) return;
        $row = outcome_row( $user_id, $group_id );
        if ( ! $row ) {
            $this->user_id = $user_id;
            $this->group_id = $group_id;
            return;
        }
        foreach ( get_object_vars( $row ) as $key => $value ) {
            if ( property_exists( $this, $key ) ) $this->$key = is_numeric( $value ) && 'user_title' !== $key && 'date_modified' !== $key ? (int) $value : (string) $value;
        }
    }

    public function save(): bool {
        if ( empty( $this->user_id ) || empty( $this->group_id ) ) return false;
        $pdo = $GLOBALS['pdo'];
        if ( $this->id ) {
            $pdo->prepare( 'UPDATE wp_bp_groups_members SET inviter_id = ?, is_admin = ?, is_mod = ?, user_title = ?, is_confirmed = ?, invite_sent = ? WHERE id = ?' )
                ->execute( [ $this->inviter_id, $this->is_admin, $this->is_mod, $this->user_title, $this->is_confirmed, $this->invite_sent, $this->id ] );
        } else {
            $confirmed = $pdo->prepare( 'SELECT id FROM wp_bp_groups_members WHERE user_id = ? AND group_id = ? AND is_confirmed = 1 LIMIT 1' );
            $confirmed->execute( [ $this->user_id, $this->group_id ] );
            if ( $confirmed->fetch() ) return false;
            $pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, inviter_id, is_admin, is_mod, user_title, date_modified, is_confirmed, invite_sent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' )
                ->execute( [ $this->group_id, $this->user_id, $this->inviter_id, $this->is_admin, $this->is_mod, $this->user_title, bp_core_current_time(), $this->is_confirmed, $this->invite_sent ] );
            $this->id = (int) $pdo->lastInsertId();
        }
        do_action_ref_array( 'groups_member_after_save', [ &$this ] );
        return true;
    }

    public function promote( string $status = 'mod' ): bool {
        $this->is_admin = 'admin' === $status ? 1 : 0;
        $this->is_mod = 'mod' === $status ? 1 : 0;
        $this->user_title = 'mod' === $status ? 'Group Mod' : ( 'admin' === $status ? 'Group Admin' : '' );
        return $this->save();
    }

    public function demote(): bool {
        $this->is_admin = 0;
        $this->is_mod = 0;
        $this->user_title = '';
        return $this->save();
    }

    public function remove(): bool {
        $statement = $GLOBALS['pdo']->prepare( 'DELETE FROM wp_bp_groups_members WHERE user_id = ? AND group_id = ?' );
        $statement->execute( [ $this->user_id, $this->group_id ] );
        if ( ! $statement->rowCount() ) return false;
        do_action_ref_array( 'groups_member_after_remove', [ $this ] );
        return true;
    }
}

function groups_promote_member( int $user_id, int $group_id, string $status, int $group_admin_id = 0 ): bool {
    if ( ! bp_current_user_can( 'bp_moderate' ) && ! groups_is_user_admin( $group_admin_id, $group_id ) ) return false;
    $member = new BP_Groups_Member( $user_id, $group_id );
    return $member->promote( $status );
}

function groups_demote_member( int $user_id, int $group_id, int $group_admin_id = 0 ): bool {
    if ( ! bp_current_user_can( 'bp_moderate' ) && ! groups_is_user_admin( $group_admin_id, $group_id ) ) return false;
    $member = new BP_Groups_Member( $user_id, $group_id );
    return $member->demote();
}

function groups_remove_member( int $user_id, int $group_id, int $group_admin_id = 0 ): bool {
    if ( ! bp_current_user_can( 'bp_moderate' ) && ! groups_is_user_admin( $group_admin_id, $group_id ) ) return false;
    $member = new BP_Groups_Member( $user_id, $group_id );
    return $member->remove();
}

/** An in-memory copy of the tables the membership code reads and writes. */
final class Outcome_Test_DB {
    public string $prefix = 'wp_';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
        $this->pdo->exec( 'CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER, inviter_id INTEGER DEFAULT 0, is_admin INTEGER DEFAULT 0, is_mod INTEGER DEFAULT 0, is_banned INTEGER DEFAULT 0, user_title TEXT DEFAULT \'\', date_modified TEXT DEFAULT \'\', is_confirmed INTEGER DEFAULT 0, invite_sent INTEGER DEFAULT 0)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_membership_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER, source_type TEXT, source_group_id INTEGER DEFAULT 0, created_at TEXT, UNIQUE (group_id, user_id, source_type, source_group_id))' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_hierarchy_edges (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_group_id INTEGER, child_group_id INTEGER, status TEXT, is_primary INTEGER DEFAULT 0, requested_by INTEGER DEFAULT 0, approved_by INTEGER DEFAULT 0, created_at TEXT, activated_at TEXT, updated_at TEXT, UNIQUE (parent_group_id, child_group_id))' );
    }

    public function prepare( string $sql, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ): string {
            $value = $args[ $index++ ];
            return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $sql );
    }

    public function get_var( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
        return $row ? $row[0] : null;
    }

    public function get_row( string $sql ) {
        return $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ ) ?: null;
    }

    public function get_col( string $sql ): array {
        return array_map( static fn( $row ) => $row[0], $this->pdo->query( $sql )->fetchAll( PDO::FETCH_NUM ) );
    }

    public function get_results( string $sql ): array {
        return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
    }

    public function query( string $sql ): int {
        return $this->pdo->exec( str_replace( 'INSERT IGNORE', 'INSERT OR IGNORE', $sql ) );
    }

    public function delete( string $table, array $where, array $formats = [] ): int {
        $conditions = [];
        $values = [];
        foreach ( $where as $column => $value ) {
            $conditions[] = $column . ' = ?';
            $values[] = $value;
        }
        $statement = $this->pdo->prepare( 'DELETE FROM ' . $table . ' WHERE ' . implode( ' AND ', $conditions ) );
        $statement->execute( $values );
        return $statement->rowCount();
    }
}

function buddypress(): object {
    return (object) [ 'groups' => (object) [ 'id' => 'groups', 'table_name_members' => 'wp_bp_groups_members' ] ];
}

/** Every expectation is checked, so one run shows every outcome that differs. */
function outcome_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        $GLOBALS['failures'][] = $message;
    }
}

/** The rows and grants of one person in the subgroup, as one readable line. */
function outcome_state( int $user_id ): string {
    $row = outcome_row( $user_id, CHILD );
    if ( ! $row ) {
        $kind = 'none';
    } elseif ( 1 === (int) $row->is_banned ) {
        $kind = 'banned';
    } elseif ( 1 === (int) $row->is_confirmed ) {
        $kind = 'member';
    } elseif ( 1 === (int) $row->invite_sent ) {
        $kind = 'invite';
    } else {
        $kind = 'request';
    }
    if ( $row && 1 === (int) $row->is_admin ) $kind .= '+admin';
    if ( $row && 1 === (int) $row->is_mod ) $kind .= '+mod';

    $statement = $GLOBALS['pdo']->prepare( 'SELECT source_type, source_group_id FROM wp_iarf_group_membership_grants WHERE group_id = ? AND user_id = ? ORDER BY source_type, source_group_id' );
    $statement->execute( [ CHILD, $user_id ] );
    $grants = [];
    foreach ( $statement->fetchAll( PDO::FETCH_OBJ ) as $grant ) {
        // The promotion marker only records where a direct grant came from; the membership is what the grants say.
        if ( 'promotion' === $grant->source_type ) continue;
        $grants[] = 'parent' === $grant->source_type ? 'parent:' . (int) $grant->source_group_id : $grant->source_type;
    }
    return $kind . ' grants=' . ( $grants ? implode( ',', $grants ) : 'none' );
}

/** Starts from the same seeded state every time: a direct member, a member through the parent, an invite, a request, and nobody else. */
function outcome_seed(): void {
    $db = new Outcome_Test_DB();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['pdo'] = $db->pdo;
    $pdo = $db->pdo;
    $now = '2026-12-01 09:00:00';

    $pdo->prepare( 'INSERT INTO wp_iarf_group_hierarchy_edges (parent_group_id, child_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)' )
        ->execute( [ PARENT, CHILD, 'active', $now, $now ] );
    $members = [
        [ PARENT, THROUGH_PARENT, 1, 0, 0 ],
        [ CHILD, DIRECT, 1, 0, 0 ],
        [ CHILD, THROUGH_PARENT, 1, 0, 0 ],
        [ CHILD, INVITED, 0, 1, 0 ],
        [ CHILD, REQUESTED, 0, 0, 0 ],
    ];
    foreach ( $members as [ $group_id, $user_id, $confirmed, $invite_sent, $banned ] ) {
        $pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_confirmed, invite_sent, is_banned, inviter_id, date_modified) VALUES (?, ?, ?, ?, ?, ?, ?)' )
            ->execute( [ $group_id, $user_id, $confirmed, $invite_sent, $banned, INVITED === $user_id ? DIRECT : 0, $now ] );
    }
    $grants = [
        [ PARENT, THROUGH_PARENT, 'direct', 0 ],
        [ CHILD, DIRECT, 'direct', 0 ],
        [ CHILD, THROUGH_PARENT, 'parent', PARENT ],
    ];
    foreach ( $grants as [ $group_id, $user_id, $source_type, $source_group_id ] ) {
        $pdo->prepare( 'INSERT INTO wp_iarf_group_membership_grants (group_id, user_id, source_type, source_group_id, created_at) VALUES (?, ?, ?, ?, ?)' )
            ->execute( [ $group_id, $user_id, $source_type, $source_group_id, $now ] );
    }
    outcome_reset_log();
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-hierarchy-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-hierarchy-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$service = new IARF_Group_Service();

// Adding a member.
outcome_seed();
$result = $service->add_member_direct( CHILD, DIRECT, ACTOR );
outcome_assert( is_wp_error( $result ) && 'already_member' === $result->code, 'a direct member is already a member, and nothing is added' );
outcome_assert( 'member grants=direct' === outcome_state( DIRECT ) && [] === $GLOBALS['log']['notifications'] && [] === $GLOBALS['log']['mails'], 'adding a direct member changes nothing and tells nobody' );

outcome_seed();
$result = $service->add_member_direct( CHILD, THROUGH_PARENT, ACTOR );
outcome_assert( is_array( $result ) && true === ( $result['made_direct'] ?? false ), 'adding someone who is a member through the parent makes the membership direct' );
outcome_assert( 'member grants=direct,parent:34' === outcome_state( THROUGH_PARENT ), 'the made-direct membership keeps the parent grant' );
outcome_assert( [] === $GLOBALS['log']['notifications'] && [] === $GLOBALS['log']['mails'], 'making a membership direct tells nobody' );

foreach ( [ INVITED => 'an invited person', REQUESTED => 'a person with an open request', REMOVED => 'a person who was removed' ] as $user_id => $case ) {
    outcome_seed();
    $result = $service->add_member_direct( CHILD, $user_id, ACTOR );
    outcome_assert( is_array( $result ) && ! empty( $result['success'] ), "adding {$case} succeeds" );
    outcome_assert( 'member grants=direct' === outcome_state( $user_id ), "adding {$case} makes a direct member" );
    outcome_assert( [ [ 'user' => $user_id, 'action' => 'member_added_by_admin' ] ] === $GLOBALS['log']['notifications'], "adding {$case} tells them once in the app" );
    outcome_assert( 1 === count( $GLOBALS['log']['mails'] ) && $GLOBALS['log']['mails'][0]['to'] === 'user' . $user_id . '@example.test', "adding {$case} mails them exactly once" );
}

// Inviting a person.
outcome_seed();
$result = $service->send_invite( CHILD, DIRECT, ACTOR );
outcome_assert( is_wp_error( $result ) && 'already_member' === $result->code, 'inviting a direct member is refused as already a member' );
$result = $service->send_invite( CHILD, THROUGH_PARENT, ACTOR );
outcome_assert( is_wp_error( $result ) && 'already_member' === $result->code, 'inviting someone who is a member through the parent is refused as already a member' );
$result = $service->send_invite( CHILD, INVITED, ACTOR );
outcome_assert( is_wp_error( $result ) && 'already_invited' === $result->code, 'inviting an invited person is refused, and no second invitation is sent' );
$result = $service->send_invite( CHILD, REQUESTED, ACTOR );
outcome_assert( is_wp_error( $result ) && 'pending_request' === $result->code, 'inviting a person with an open request is refused and the request is left for an answer' );
outcome_assert( [] === $GLOBALS['log']['bp_invites'], 'the refused invitations send no mail' );

outcome_seed();
$result = $service->send_invite( CHILD, REMOVED, ACTOR );
outcome_assert( is_array( $result ) && ! empty( $result['success'] ), 'inviting a removed person succeeds' );
outcome_assert( 'invite grants=none' === outcome_state( REMOVED ), 'an invitation creates an unconfirmed row and no grant' );
outcome_assert( 1 === count( $GLOBALS['log']['bp_invites'] ), 'an invitation is sent once' );
$again = $service->send_invite( CHILD, REMOVED, ACTOR );
outcome_assert( is_wp_error( $again ) && 'already_invited' === $again->code, 'inviting the same person again creates no second invitation' );
outcome_assert( 1 === count( $GLOBALS['log']['bp_invites'] ), 'the second attempt sends no second mail' );

// Changing a role, then taking it back.
outcome_seed();
$result = $service->promote_member( CHILD, DIRECT, 'mod' );
outcome_assert( [ 'success' => true, 'role' => 'mod' ] === $result, 'a direct member becomes a moderator' );
outcome_assert( 'member+mod grants=direct' === outcome_state( DIRECT ), 'promoting a direct member keeps the direct grant' );
$result = $service->promote_member( CHILD, DIRECT, 'member' );
outcome_assert( [ 'success' => true, 'role' => 'member' ] === $result, 'a moderator is taken back to member' );
outcome_assert( 'member grants=direct' === outcome_state( DIRECT ), 'taking back a promotion keeps a membership that was direct before it' );
outcome_assert( [] === $GLOBALS['log']['notifications'] && [] === $GLOBALS['log']['mails'], 'changing a role tells nobody' );

outcome_seed();
$result = $service->promote_member( CHILD, THROUGH_PARENT, 'admin' );
outcome_assert( [ 'success' => true, 'role' => 'admin' ] === $result, 'a member through the parent becomes an administrator' );
outcome_assert( 'member+admin grants=direct,parent:34' === outcome_state( THROUGH_PARENT ), 'the deliberate direct grant on promotion stays while the promotion lasts' );
$result = $service->promote_member( CHILD, THROUGH_PARENT, 'member' );
outcome_assert( [ 'success' => true, 'role' => 'member' ] === $result, 'the administrator is taken back to member' );
outcome_assert( 'member grants=parent:34' === outcome_state( THROUGH_PARENT ), 'taking back that promotion leaves the membership through the parent only' );

outcome_seed();
$result = $service->promote_member( CHILD, THROUGH_PARENT, 'member' );
outcome_assert( [ 'success' => true, 'role' => 'member' ] === $result, 'a member through the parent is set to member without any promotion' );
outcome_assert( 'member grants=parent:34' === outcome_state( THROUGH_PARENT ), 'changing a role never creates a direct membership by itself' );

// Changing the role of someone who is not a member changes nothing.
foreach ( [ INVITED => 'an invited person', REQUESTED => 'a person with an open request', REMOVED => 'a person who was removed' ] as $user_id => $case ) {
    outcome_seed();
    $before = outcome_state( $user_id );
    $result = $service->promote_member( CHILD, $user_id, 'mod' );
    outcome_assert( is_wp_error( $result ) && 'not_a_member' === $result->code, "promoting {$case} is refused as not a member" );
    outcome_assert( $before === outcome_state( $user_id ), "promoting {$case} leaves the rows and grants as they were" );
}

// Removing a member.
outcome_seed();
$result = $service->remove_member( CHILD, DIRECT );
outcome_assert( is_array( $result ) && false === ( $result['still_member'] ?? true ), 'a direct member is removed' );
outcome_assert( 'none grants=none' === outcome_state( DIRECT ), 'removing a direct member leaves no row and no grant' );
outcome_assert( [] === $GLOBALS['log']['notifications'] && [] === $GLOBALS['log']['mails'], 'removing a member tells nobody' );

outcome_seed();
$result = $service->remove_member( CHILD, THROUGH_PARENT );
outcome_assert( is_wp_error( $result ) && 'inherited_member' === $result->code, 'a member through the parent is not removed here' );
outcome_assert( 'member grants=parent:34' === outcome_state( THROUGH_PARENT ), 'the refused removal changes nothing' );

outcome_seed();
$result = $service->remove_member( CHILD, REMOVED );
outcome_assert( is_wp_error( $result ) && 'remove_failed' === $result->code, 'removing someone who is not a member is refused' );
outcome_assert( 'none grants=none' === outcome_state( REMOVED ), 'the refused removal leaves no grant behind' );

if ( $GLOBALS['failures'] ) {
    foreach ( $GLOBALS['failures'] as $message ) {
        fwrite( STDERR, "Group membership outcome test failed: {$message}\n" );
    }
    exit( 1 );
}
echo "Group membership outcome test passed.\n";
