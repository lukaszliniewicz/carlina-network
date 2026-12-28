<?php
/**
 * A member who is banned, removed or leaves a group loses their meeting invitations and
 * their guest access to its discussions, and the meeting reading check refuses a banned
 * member even where an invitation row was left behind.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['departure_hooks'] = [];

function add_action( ...$args ): void {
    $GLOBALS['departure_hooks'][] = $args;
}

function add_filter( ...$args ): void {}

function do_action( ...$args ): void {
    $GLOBALS['departure_actions'][] = $args;
}

function buddypress(): object {
    return (object) [
        'groups' => (object) [ 'id' => 'groups', 'table_name_members' => 'wp_bp_groups_members' ],
        'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ],
    ];
}

function bp_activity_get_meta( int $activity_id, string $key, bool $single = false ) {
    $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' );
    $statement->execute( [ $activity_id, $key ] );
    $row = $statement->fetch( PDO::FETCH_NUM );
    return $row ? unserialize( $row[0] ) : '';
}

function bp_activity_update_meta( int $activity_id, string $key, $value ): bool {
    $pdo = $GLOBALS['wpdb']->pdo;
    $pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ $activity_id, $key ] );
    $pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' )
        ->execute( [ $activity_id, $key, serialize( $value ) ] );
    return true;
}

/** An in-memory stand-in for $wpdb with the placeholders and methods these queries use. */
final class DepartureTestDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_meeting_participants (id INTEGER PRIMARY KEY AUTOINCREMENT, meeting_id INTEGER, group_id INTEGER, user_id INTEGER, role TEXT, status TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER, is_confirmed INTEGER, is_banned INTEGER)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_topic_access (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, topic_title TEXT, user_id INTEGER, granted_by INTEGER, source_activity_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, component TEXT, item_id INTEGER)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER, meta_key TEXT, meta_value TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_meetings (id INTEGER PRIMARY KEY, group_id INTEGER, scheduling_poll_id INTEGER)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_polls (poll_id INTEGER PRIMARY KEY, created_by INTEGER, bp_group_id INTEGER, meeting_id INTEGER)' );
    }

    public function prepare( string $sql, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback( '/%[dsi]/', function ( array $match ) use ( $args, &$index ): string {
            $value = $args[ $index++ ];
            return match ( $match[0] ) {
                '%d' => (string) (int) $value,
                '%i' => '"' . str_replace( '"', '""', (string) $value ) . '"',
                default => $this->pdo->quote( (string) $value ),
            };
        }, $sql );
    }

    public function get_var( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
        return $row ? $row[0] : null;
    }

    public function get_row( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ );
        return $row ?: null;
    }

    public function get_col( string $sql ): array {
        return array_map( static fn( $row ) => $row[0], $this->pdo->query( $sql )->fetchAll( PDO::FETCH_NUM ) );
    }

    public function get_results( string $sql ): array {
        return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
    }

    public function query( string $sql ): int {
        return $this->pdo->exec( $sql );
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

function departure_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group member departure test failed: {$message}\n" );
        exit( 1 );
    }
}

function departure_count( string $sql ): int {
    return (int) $GLOBALS['wpdb']->get_var( $sql );
}

/** A fresh database: who is invited where, who is a member, who has guest access, and whose subscriptions exist. */
function departure_seed(): void {
    $GLOBALS['wpdb'] = new DepartureTestDB();
    $pdo = $GLOBALS['wpdb']->pdo;

    // Meeting 11 and its scheduling poll are linked both ways, as the meeting service stores them.
    $pdo->prepare( 'INSERT INTO wp_iarf_group_meetings (id, group_id, scheduling_poll_id) VALUES (?, ?, ?)' )->execute( [ 11, 3, 901 ] );
    $pdo->prepare( 'INSERT INTO wp_iarf_group_meetings (id, group_id, scheduling_poll_id) VALUES (?, ?, ?)' )->execute( [ 12, 4, 0 ] );
    $pdo->prepare( 'INSERT INTO wp_iarf_polls (poll_id, created_by, bp_group_id, meeting_id) VALUES (?, ?, ?, ?)' )->execute( [ 901, 1, 3, 11 ] );

    foreach ( [
        [ 11, 3, 7, 'invited' ],   // Banned or removed later, invited to a group 3 meeting.
        [ 11, 3, 8, 'accepted' ],  // Stays a member of group 3.
        [ 11, 3, 9, 'invited' ],   // Never a member of group 3: the invitation stays.
        [ 12, 4, 7, 'invited' ],   // Same person, a meeting of another group.
    ] as [ $meeting_id, $group_id, $user_id, $status ] ) {
        $pdo->prepare( 'INSERT INTO wp_iarf_group_meeting_participants (meeting_id, group_id, user_id, role, status) VALUES (?, ?, ?, ?, ?)' )
            ->execute( [ $meeting_id, $group_id, $user_id, 'invitee', $status ] );
    }

    foreach ( [
        [ 3, 7, 1, 1 ], // Group 3: banned after the ban is saved.
        [ 3, 8, 1, 0 ],
        [ 4, 7, 1, 0 ], // Group 4: a member, unaffected by group 3.
    ] as [ $group_id, $user_id, $confirmed, $banned ] ) {
        $pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_confirmed, is_banned) VALUES (?, ?, ?, ?)' )
            ->execute( [ $group_id, $user_id, $confirmed, $banned ] );
    }

    foreach ( [
        [ 3, 'Topic A', 7 ],
        [ 3, 'Topic A', 8 ],
        [ 4, 'Topic A', 7 ],
    ] as [ $group_id, $topic, $user_id ] ) {
        $pdo->prepare( "INSERT INTO wp_iarf_topic_access (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at) VALUES (?, ?, ?, 0, 0, 'active', '2026-12-01', '2026-12-01')" )
            ->execute( [ $group_id, $topic, $user_id ] );
    }

    foreach ( [
        [ 50, 3, [ 7, 8 ] ], // Group 3 discussion, subscribed by both.
        [ 51, 4, [ 7 ] ],    // Group 4 discussion.
        [ 52, 3, [ 8 ] ],    // Group 3 discussion the person is not subscribed to.
    ] as [ $activity_id, $group_id, $subscribers ] ) {
        $pdo->prepare( "INSERT INTO wp_bp_activity (id, component, item_id) VALUES (?, 'groups', ?)" )->execute( [ $activity_id, $group_id ] );
        bp_activity_update_meta( $activity_id, 'iarf_activity_subscribers', $subscribers );
    }
}

function departure_subscribers( int $activity_id ): array {
    return array_values( array_map( 'intval', bp_activity_get_meta( $activity_id, 'iarf_activity_subscribers', true ) ) );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-member-departure-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-policy-repository.php';

// The ban is saved, but nothing has ended its access yet: the reading check still refuses the banned member.
departure_seed();
$GLOBALS['wpdb']->pdo->exec( "UPDATE wp_bp_groups_members SET is_banned = 1 WHERE group_id = 3 AND user_id = 7" );
departure_assert( false === iarf_meetings_user_is_participant( 7, 11, 3 ), 'a banned member is refused a meeting they were invited to, even with the invitation row left' );
departure_assert( false === iarf_meetings_user_is_participant( 7, 11, 0 ), 'a banned member is refused when the group is not named' );
departure_assert( true === iarf_meetings_user_is_participant( 8, 11, 3 ), 'an invited member who is not banned still reads the meeting' );
departure_assert( true === iarf_meetings_user_is_participant( 7, 12, 4 ), 'a ban in one group does not refuse an invitation to a meeting of another group' );

// The route policy reads a meeting's participation from the same rows, so it follows the same rule.
departure_seed();
$GLOBALS['wpdb']->pdo->exec( "UPDATE wp_bp_groups_members SET is_banned = 1 WHERE group_id = 3 AND user_id = 7" );
$policy = new IARF_Policy_Repository();
$meeting_facts = new ReflectionMethod( IARF_Policy_Repository::class, 'default_meeting' );
$poll_facts = new ReflectionMethod( IARF_Policy_Repository::class, 'default_owned_resource' );
departure_assert( '' === $meeting_facts->invoke( $policy, 11, 7 )['participant_status'], 'the route policy gives a banned member no participation in the meeting, even with the invitation row left' );
departure_assert( 'accepted' === $meeting_facts->invoke( $policy, 11, 8 )['participant_status'], 'the route policy still reads a member\'s participation in the meeting' );
departure_assert( 'invited' === $meeting_facts->invoke( $policy, 11, 9 )['participant_status'], 'the route policy still reads an invitation to someone who was never a member' );
departure_assert( false === $poll_facts->invoke( $policy, 'poll', 901, 7 )['linked_meeting_participant'], 'a banned member does not pass a poll through the meeting they were invited to' );
departure_assert( true === $poll_facts->invoke( $policy, 'poll', 901, 8 )['linked_meeting_participant'], 'a member still passes a poll through their meeting' );

// Saving the ban ends the person's invitations, guest access and subscriptions in that group, and nothing else.
departure_seed();
$GLOBALS['departure_actions'] = [];
IARF_Group_Member_Departure_Service::on_member_saved( (object) [ 'group_id' => 3, 'user_id' => 7, 'is_banned' => 1 ] );
departure_assert( [ [ 'iarf_group_member_access_ended', 3, 7 ] ] === $GLOBALS['departure_actions'], 'a ban says the person\'s access to the group has ended, once' );
departure_assert( 0 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 3 AND user_id = 7' ), 'a ban removes the invitations to the group\'s meetings' );
departure_assert( 1 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 4 AND user_id = 7' ), 'a ban leaves the invitations to another group\'s meetings' );
departure_assert( 1 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 3 AND user_id = 9' ), 'an invitation to someone who was never a member stays' );
departure_assert( 0 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 3 AND user_id = 7" ), 'a ban removes guest access to the group\'s discussions' );
departure_assert( 1 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 3 AND user_id = 8" ), 'a ban leaves another person\'s guest access' );
departure_assert( 1 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 4 AND user_id = 7" ), 'a ban leaves guest access in another group' );
departure_assert( [ 8 ] === departure_subscribers( 50 ), 'a ban takes the person off the group\'s discussion subscriptions' );
departure_assert( [ 7 ] === departure_subscribers( 51 ), 'a ban leaves subscriptions in another group' );
departure_assert( [ 8 ] === departure_subscribers( 52 ), 'a ban leaves other people\'s subscriptions alone' );

// Once unbanned and invited again, the person reads the meeting again.
$GLOBALS['wpdb']->pdo->exec( 'UPDATE wp_bp_groups_members SET is_banned = 0 WHERE group_id = 3 AND user_id = 7' );
$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_iarf_group_meeting_participants (meeting_id, group_id, user_id, role, status) VALUES (11, 3, 7, ?, ?)' )
    ->execute( [ 'invitee', 'invited' ] );
departure_assert( true === iarf_meetings_user_is_participant( 7, 11, 3 ), 'a person invited again after a ban reads the meeting' );

// A removal that leaves the person a member (for example, inherited from a parent group) ends nothing.
departure_seed();
$GLOBALS['departure_actions'] = [];
IARF_Group_Member_Departure_Service::on_member_removed( (object) [ 'group_id' => 4, 'user_id' => 7 ] );
departure_assert( [] === $GLOBALS['departure_actions'], 'a removal that leaves the person a member does not end their access' );
departure_assert( 1 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 4 AND user_id = 7' ), 'a removal that leaves the person a member keeps their invitations' );
departure_assert( 1 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 4 AND user_id = 7" ), 'a removal that leaves the person a member keeps their guest access' );

// A removal of a member who no longer holds membership ends their invitations and guest access.
$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_bp_groups_members WHERE group_id = 4 AND user_id = 7' );
$GLOBALS['departure_actions'] = [];
IARF_Group_Member_Departure_Service::on_member_removed( (object) [ 'group_id' => 4, 'user_id' => 7 ] );
departure_assert( [ [ 'iarf_group_member_access_ended', 4, 7 ] ] === $GLOBALS['departure_actions'], 'a removed member\'s access to the group has ended, once' );
departure_assert( 0 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 4 AND user_id = 7' ), 'a removed member loses the invitations to the group\'s meetings' );
departure_assert( 0 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 4 AND user_id = 7" ), 'a removed member loses guest access to the group\'s discussions' );
departure_assert( [] === departure_subscribers( 51 ), 'a removed member is taken off the group\'s discussion subscriptions' );

// Leaving on one's own ends the same access.
departure_seed();
$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_bp_groups_members WHERE group_id = 3 AND user_id = 8' );
$GLOBALS['departure_actions'] = [];
IARF_Group_Member_Departure_Service::on_member_left( 8, 3 );
departure_assert( [ [ 'iarf_group_member_access_ended', 3, 8 ] ] === $GLOBALS['departure_actions'], 'a person who leaves says their access to the group has ended, once' );
departure_assert( 0 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 3 AND user_id = 8' ), 'a person who leaves loses the invitations to the group\'s meetings' );
departure_assert( 0 === departure_count( "SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 3 AND user_id = 8" ), 'a person who leaves loses guest access to the group\'s discussions' );
departure_assert( [ 7 ] === departure_subscribers( 50 ), 'a person who leaves is taken off the subscriptions of the group\'s discussions only' );
departure_assert( 1 === departure_count( 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 3 AND user_id = 9' ), 'a person who leaves leaves other people\'s invitations alone' );

// The hooks are the ones BuddyPress fires for a ban, a removal and a departure.
$GLOBALS['departure_hooks'] = [];
IARF_Group_Member_Departure_Service::register_hooks();
$hooks = array_map( static fn( $args ) => $args[0], $GLOBALS['departure_hooks'] );
departure_assert( in_array( 'groups_member_after_save', $hooks, true ), 'a ban is handled when BuddyPress saves the member' );
departure_assert( in_array( 'groups_member_after_remove', $hooks, true ), 'a removal is handled when BuddyPress removes the member' );
departure_assert( in_array( 'bp_groups_member_after_delete', $hooks, true ), 'a departure is handled when BuddyPress deletes the member' );

echo "Group member departure test passed.\n";
