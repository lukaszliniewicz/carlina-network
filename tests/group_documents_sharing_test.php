<?php

declare(strict_types=1);

// A members-only group's Drive folders are shared with its members' Google addresses, and nothing else is removed.
// The real sharing class runs over the real Drive service; only its Google client, WordPress and BuddyPress are
// stand-ins, and each stand-in answers in the shape the stored data and the Drive API really have. No call reaches Google.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['sharing_options'][ $name ] ?? $default; }
function add_option( string $name, mixed $value, string $deprecated = '', mixed $autoload = true ): bool {
    if ( array_key_exists( $name, $GLOBALS['sharing_options'] ) ) return false;
    $GLOBALS['sharing_options'][ $name ] = $value;
    return true;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['sharing_options'][ $name ] = $value; return true; }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { return $GLOBALS['sharing_groupmeta'][ $group_id ][ $key ] ?? ''; }
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool { $GLOBALS['sharing_groupmeta'][ $group_id ][ $key ] = $value; return true; }
function maybe_unserialize( mixed $value ): mixed { return is_string( $value ) ? unserialize( $value ) : $value; }
function buddypress(): object { return (object) [ 'groups' => (object) [ 'table_name_members' => 'wp_bp_groups_members' ] ]; }
function sanitize_email( string $email ): string { return trim( $email ); }
function is_email( string $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function get_userdata( int $user_id ): ?object {
    $user = $GLOBALS['sharing_users'][ $user_id ] ?? null;
    return $user ? (object) $user : null;
}
function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
    $GLOBALS['sharing_scheduled'][] = [ 'at' => $timestamp, 'hook' => $hook, 'args' => $args, 'group' => $group ];
    return count( $GLOBALS['sharing_scheduled'] );
}
function add_action( mixed ...$args ): void {}

// The membership query of the sharing class, answered from the fixture's member rows with the same filter.
$GLOBALS['wpdb'] = new class {
    public function prepare( string $query, mixed ...$args ): array { return [ $query, $args ]; }
    public function get_col( array $prepared ): array {
        [ $query, $args ] = $prepared;
        if ( str_contains( $query, 'DISTINCT group_id' ) ) return $GLOBALS['sharing_user_groups'][ $args[0] ] ?? [];
        $group_id = (int) $args[0];
        $ids = [];
        foreach ( $GLOBALS['sharing_rows'] as $row ) {
            if ( $row['group_id'] === $group_id && $row['is_confirmed'] && ! $row['is_banned'] ) $ids[] = $row['user_id'];
        }
        return $ids;
    }
};

class Google_Service_Drive_Permission { public function __construct( public array $data = [] ) {} public function getId(): ?string { return $this->data['id'] ?? null; } }

final class Sharing_Drive_Permissions {
    public array $created = [];
    public array $deleted = [];
    /** Keyed by "folder|email": the failure Google gives for that grant, as Exception code and message. */
    public array $fail_grant = [];
    public array $fail_delete = [];
    public function create( string $folder_id, $permission, array $options ): object {
        $key = $folder_id . '|' . ( $permission->data['emailAddress'] ?? '' );
        if ( isset( $this->fail_grant[ $key ] ) ) throw new Exception( $this->fail_grant[ $key ][1], $this->fail_grant[ $key ][0] );
        $this->created[] = [ 'folder' => $folder_id, 'email' => $permission->data['emailAddress'] ?? '', 'role' => $permission->data['role'] ?? '', 'type' => $permission->data['type'] ?? '', 'options' => $options ];
        return new Google_Service_Drive_Permission( [ 'id' => $folder_id . '|' . ( $permission->data['emailAddress'] ?? '' ) ] );
    }
    /** The folder has no access given by hand in these checks; the lifecycle test covers that. */
    public function listPermissions( string $folder_id, array $options ): object {
        return new class { public function getPermissions(): array { return []; } public function getNextPageToken(): ?string { return null; } };
    }
    public function delete( string $folder_id, string $permission_id, array $options ): bool {
        if ( isset( $this->fail_delete[ $permission_id ] ) ) throw new Exception( 'Drive did not answer', $this->fail_delete[ $permission_id ] );
        $this->deleted[] = [ 'folder' => $folder_id, 'permission' => $permission_id ];
        return true;
    }
}

final class Sharing_Drive_Service {
    public function __construct( public Sharing_Drive_Permissions $permissions ) {}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/gdrive-service.php';
require $plugin . 'inc/services/class-group-documents-sharing.php';
// Scheduling goes through the notification helper, which the loader loads before any job runs.
require $plugin . 'inc/notifications/delivery.php';

$checks = 0;
function sharing_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents sharing failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

function sharing_reset( string $mode = 'members', array $folders = [ 'folder-a' ] ): void {
    $GLOBALS['sharing_options'] = [ IARF_Group_Documents_Access::SITE_OPTION => 'members' ];
    $GLOBALS['sharing_groupmeta'] = [ 42 => [ 'iarf_gdrive_folders' => array_map( static fn( $id ) => [ 'id' => $id, 'name' => $id ], $folders ) ] ];
    if ( '' !== $mode ) $GLOBALS['sharing_groupmeta'][42][ IARF_Group_Documents_Access::GROUP_META ] = $mode;
    $GLOBALS['sharing_rows'] = [];
    $GLOBALS['sharing_users'] = [];
    $GLOBALS['sharing_user_groups'] = [];
    $GLOBALS['sharing_scheduled'] = [];
}

function sharing_member( int $user_id, string $email, bool $confirmed = true, bool $banned = false ): void {
    $GLOBALS['sharing_users'][ $user_id ] = [ 'ID' => $user_id, 'user_email' => $email, 'display_name' => "Member {$user_id}" ];
    $GLOBALS['sharing_rows'][] = [ 'user_id' => $user_id, 'group_id' => 42, 'is_confirmed' => $confirmed, 'is_banned' => $banned ];
}

function sharing_run( Sharing_Drive_Permissions $permissions, int $attempt = 0, bool $active = true ): string {
    $drive = ( new ReflectionClass( IARF_GDrive_Service::class ) )->newInstanceWithoutConstructor();
    ( new ReflectionProperty( IARF_GDrive_Service::class, 'service' ) )->setValue( $drive, $active ? new Sharing_Drive_Service( $permissions ) : null );
    return ( new IARF_Group_Documents_Sharing( $drive ) )->reconcile( 42, $attempt );
}

/** One queued pass with the given arguments, due in $delay seconds (within the second it takes to run). */
function sharing_queued( array $args, int $delay ): bool {
    $queued = $GLOBALS['sharing_scheduled'];
    if ( 1 !== count( $queued ) ) return false;
    $wait = $queued[0]['at'] - time();
    return $queued[0]['hook'] === IARF_Group_Documents_Sharing::JOB_HOOK && $queued[0]['group'] === 'iarf-network'
        && $queued[0]['args'] === $args && $wait <= $delay && $wait >= $delay - 1;
}
/** The record without the grant times, which the lifecycle test checks. */
function sharing_recorded(): array {
    $plain = [];
    foreach ( groups_get_groupmeta( 42, IARF_Group_Documents_Sharing::SHARED_META ) ?: [] as $folder => $entries ) {
        foreach ( $entries as $user => $entry ) $plain[ $folder ][ $user ] = [ 'email' => $entry['email'], 'permission' => $entry['permission'] ];
    }
    return $plain;
}
function sharing_problems(): array { return groups_get_groupmeta( 42, IARF_Group_Documents_Sharing::PROBLEMS_META ) ?: []; }

// Members get reader access by Google address, with no notification e-mail, and the access is recorded.
sharing_reset();
sharing_member( 7, 'ann@example.test' );
sharing_member( 8, 'ben@example.test' );
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ), 'A pass over a members-only group finishes.' );
sharing_check( [
    [ 'folder' => 'folder-a', 'email' => 'ann@example.test', 'role' => 'reader', 'type' => 'user', 'options' => [ 'sendNotificationEmail' => false, 'supportsAllDrives' => true ] ],
    [ 'folder' => 'folder-a', 'email' => 'ben@example.test', 'role' => 'reader', 'type' => 'user', 'options' => [ 'sendNotificationEmail' => false, 'supportsAllDrives' => true ] ],
] === $permissions->created, 'Each member gets one reader grant, sent without e-mail.' );
sharing_check( [ 'folder-a' => [
    7 => [ 'email' => 'ann@example.test', 'permission' => 'folder-a|ann@example.test' ],
    8 => [ 'email' => 'ben@example.test', 'permission' => 'folder-a|ben@example.test' ],
] ] === sharing_recorded(), 'Grants are recorded by folder, user and permission ID.' );
sharing_check( [] === sharing_problems(), 'A clean pass leaves no problem.' );

// A second pass changes nothing: nothing is granted twice.
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [] === $permissions->created && [] === $permissions->deleted, 'A repeated pass makes no Google call.' );

// Leaving takes away exactly the access recorded for the leaver.
$GLOBALS['sharing_rows'] = [ [ 'user_id' => 7, 'group_id' => 42, 'is_confirmed' => true, 'is_banned' => false ] ];
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [ [ 'folder' => 'folder-a', 'permission' => 'folder-a|ben@example.test' ] ] === $permissions->deleted && [] === $permissions->created, 'A member who left loses exactly the access recorded for them.' );
sharing_check( array_keys( sharing_recorded()['folder-a'] ) === [ 7 ], 'The record keeps the members who remain.' );

// A ban takes away the banned member's access, and the record empties.
$GLOBALS['sharing_rows'][0]['is_banned'] = true;
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [ [ 'folder' => 'folder-a', 'permission' => 'folder-a|ann@example.test' ] ] === $permissions->deleted && [] === sharing_recorded(), 'A ban takes away the access recorded for the banned member.' );

// A changed address is granted anew and the old access is taken away.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_run( new Sharing_Drive_Permissions() );
$GLOBALS['sharing_users'][7]['user_email'] = 'ann.new@example.test';
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [ [ 'folder' => 'folder-a', 'permission' => 'folder-a|ann@example.test' ] ] === $permissions->deleted, 'A changed address loses the old grant.' );
sharing_check( [ 'folder-a' => [ 7 => [ 'email' => 'ann.new@example.test', 'permission' => 'folder-a|ann.new@example.test' ] ] ] === sharing_recorded(), 'A changed address is granted and recorded under the new address.' );

// Google refuses an address with no Google account: that member is named, the others still get access.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_member( 9, 'no-account@example.test' );
$permissions = new Sharing_Drive_Permissions();
$permissions->fail_grant[ 'folder-a|no-account@example.test' ] = [ 400, 'Invalid sharing request' ];
sharing_check( 'done' === sharing_run( $permissions ), 'A refusal for one address does not stop the pass.' );
sharing_check( 1 === count( $permissions->created ) && 'ann@example.test' === $permissions->created[0]['email'], 'The other member is still granted.' );
sharing_check( 'refused' === ( sharing_problems()[9]['reason'] ?? '' ) && ! isset( sharing_recorded()['folder-a'][9] ), 'The refused member is named as a problem and not recorded.' );

// A rate limit from Google is tried again later, with the pass stopped where it was.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_member( 8, 'ben@example.test' );
$permissions = new Sharing_Drive_Permissions();
$permissions->fail_grant[ 'folder-a|ann@example.test' ] = [ 403, 'User rate limit exceeded.' ];
sharing_check( 'retry' === sharing_run( $permissions ), 'A rate limit asks for a later attempt.' );
sharing_check( sharing_queued( [ 42, 1 ], 60 ), 'The retry is queued one minute on, for the next attempt.' );
sharing_check( [] === sharing_recorded() && [] === $permissions->created, 'Nothing is recorded for a grant Google did not make.' );

// A server error on the last attempt becomes a problem for the group, not a silent gap.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
$permissions = new Sharing_Drive_Permissions();
$permissions->fail_grant[ 'folder-a|ann@example.test' ] = [ 503, 'Backend Error' ];
sharing_check( 'failed' === sharing_run( $permissions, 4 ), 'The last attempt that fails stops and reports the problem.' );
sharing_check( 'drive_unavailable' === ( sharing_problems()['drive']['reason'] ?? '' ), 'The group sees that Drive did not finish.' );

// Pacing: a pass grants a bounded number of addresses, and the rest follow in a later pass.
sharing_reset( 'members' );
for ( $user = 100; $user < 125; $user++ ) sharing_member( $user, "member{$user}@example.test" );
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'more' === sharing_run( $permissions ) && 19 === count( $permissions->created ), 'A pass stops after twenty Google calls, the folder listing being one of them.' );
sharing_check( sharing_queued( [ 42, 0 ], 60 ), 'The rest is queued for a minute later.' );
sharing_check( 'done' === sharing_run( $permissions ) && 25 === count( $permissions->created ), 'The next pass grants the rest.' );

// Anyone with the link: no member access is added for newcomers, but a leaver's recorded access still goes.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_member( 8, 'ben@example.test' );
sharing_run( new Sharing_Drive_Permissions() );
$GLOBALS['sharing_groupmeta'][42][ IARF_Group_Documents_Access::GROUP_META ] = 'anyone';
$GLOBALS['sharing_rows'] = [ [ 'user_id' => 7, 'group_id' => 42, 'is_confirmed' => true, 'is_banned' => false ] ];
sharing_member( 10, 'new@example.test' );
$GLOBALS['sharing_rows'] = array_values( array_filter( $GLOBALS['sharing_rows'], static fn( $row ) => 8 !== $row['user_id'] ) );
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [] === $permissions->created && [ [ 'folder' => 'folder-a', 'permission' => 'folder-a|ben@example.test' ] ] === $permissions->deleted, 'Anyone mode adds no folder access and removes a leaver.' );
sharing_check( array_keys( sharing_recorded()['folder-a'] ) === [ 7 ], 'Anyone mode keeps the members who still belong.' );

// A folder taken out of the group loses the access recorded on it; the configured folder keeps its own.
sharing_reset( 'members', [ 'folder-a', 'folder-b' ] );
sharing_member( 7, 'ann@example.test' );
sharing_run( new Sharing_Drive_Permissions() );
$GLOBALS['sharing_groupmeta'][42]['iarf_gdrive_folders'] = [ [ 'id' => 'folder-b', 'name' => 'folder-b' ] ];
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [ [ 'folder' => 'folder-a', 'permission' => 'folder-a|ann@example.test' ] ] === $permissions->deleted && [] === $permissions->created, 'A folder that is no longer the group\'s loses the recorded access.' );
sharing_check( [ 'folder-b' => [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'folder-b|ann@example.test' ] ] ] === sharing_recorded(), 'The configured folder keeps its recorded access.' );

// A permission Drive reports gone is dropped from the record; one Drive could not remove stays and is tried again.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_run( new Sharing_Drive_Permissions() );
$GLOBALS['sharing_rows'] = [];
$permissions = new Sharing_Drive_Permissions();
$permissions->fail_delete['folder-a|ann@example.test'] = 404;
sharing_check( 'done' === sharing_run( $permissions ) && [] === sharing_recorded(), 'A permission Drive reports gone is dropped from the record.' );

sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_run( new Sharing_Drive_Permissions() );
$GLOBALS['sharing_rows'] = [];
$permissions = new Sharing_Drive_Permissions();
$permissions->fail_delete['folder-a|ann@example.test'] = 503;
sharing_check( 'retry' === sharing_run( $permissions ) && 1 === count( sharing_recorded()['folder-a'] ?? [] ), 'A removal Google did not finish stays recorded and is tried again.' );

// Without Drive, a members-only group with work waits for an administrator; a group without work asks nothing.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_check( 'failed' === sharing_run( new Sharing_Drive_Permissions(), 0, false ), 'An inactive Drive is reported.' );
sharing_check( 'drive_unavailable' === ( sharing_problems()['drive']['reason'] ?? '' ), 'The inactive Drive is named as the problem.' );
sharing_reset( 'anyone' );
sharing_member( 7, 'ann@example.test' );
sharing_check( 'done' === sharing_run( new Sharing_Drive_Permissions(), 0, false ) && [] === sharing_problems(), 'An anyone-link group with no recorded access needs no Drive at all.' );

// A member with no usable address is named and is not granted anything.
sharing_reset( 'members' );
sharing_member( 7, 'ann@example.test' );
sharing_member( 11, 'not an address' );
$permissions = new Sharing_Drive_Permissions();
sharing_check( 'done' === sharing_run( $permissions ) && [ 'ann@example.test' ] === array_column( $permissions->created, 'email' ), 'A member with no usable address gets no grant.' );
sharing_check( 'no_address' === ( sharing_problems()[11]['reason'] ?? '' ), 'The member without a usable address is named.' );

// Changing a member's address queues a pass for every group the person belongs to.
sharing_reset( 'members' );
$GLOBALS['sharing_user_groups'][7] = [ 42, 43 ];
$GLOBALS['sharing_users'][7] = [ 'ID' => 7, 'user_email' => 'ann@example.test', 'display_name' => 'Ann' ];
IARF_Group_Documents_Sharing::on_profile_updated( 7, (object) [ 'user_email' => 'ann@example.test' ] );
sharing_check( [] === $GLOBALS['sharing_scheduled'], 'An unchanged address queues nothing.' );
$GLOBALS['sharing_users'][7]['user_email'] = 'ann.new@example.test';
IARF_Group_Documents_Sharing::on_profile_updated( 7, (object) [ 'user_email' => 'ann@example.test' ] );
sharing_check( [ 42, 43 ] === array_column( array_column( $GLOBALS['sharing_scheduled'], 'args' ), 0 ), 'A changed address queues a pass for each of the person\'s groups.' );

echo "Group documents sharing checks passed ({$checks} assertions).\n";
