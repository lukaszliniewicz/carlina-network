<?php

declare(strict_types=1);

// The lifecycle of a group's Drive sharing: queued passes, refusals, removals Google refuses, access given by hand,
// deleted groups, erasure and export. The real sharing class runs over the real Drive service. WordPress,
// BuddyPress, the job scheduler and the Google client are stand-ins that behave like the real ones: Action
// Scheduler's unique flag matches the hook and the group only, and counts a running job. No call reaches Google.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['lc']['hooks'][ $hook ][] = $callback;
    return true;
}
function lc_fire( string $hook, mixed ...$args ): void {
    foreach ( $GLOBALS['lc']['hooks'][ $hook ] ?? [] as $callback ) call_user_func_array( $callback, $args );
}
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['lc']['options'][ $name ] ?? $default; }
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['lc']['options'][ $name ] = $value; return true; }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { return $GLOBALS['lc']['meta'][ $group_id ][ $key ] ?? ''; }
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool { $GLOBALS['lc']['meta'][ $group_id ][ $key ] = $value; return true; }
function maybe_unserialize( mixed $value ): mixed { return is_string( $value ) ? unserialize( $value ) : $value; }
function buddypress(): object {
    return (object) [ 'groups' => (object) [
        'table_name' => 'wp_bp_groups',
        'table_name_members' => 'wp_bp_groups_members',
        'table_name_groupmeta' => 'wp_bp_groups_groupmeta',
    ] ];
}
function sanitize_email( string $email ): string { return trim( $email ); }
function is_email( string $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function get_userdata( int $user_id ): ?object {
    $user = $GLOBALS['lc']['users'][ $user_id ] ?? null;
    return $user ? (object) $user : null;
}

// Action Scheduler as it behaves: a unique job is refused when a job with the same hook and group is waiting or
// running, whatever its arguments. Passes and erasures are all in one group, so a unique flag would stop them all.
function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
    if ( $unique ) {
        foreach ( $GLOBALS['lc']['actions'] as $action ) {
            if ( in_array( $action['status'], [ 'pending', 'running' ], true ) && $action['hook'] === $hook && $action['group'] === $group ) return 0;
        }
    }
    $GLOBALS['lc']['actions'][] = [ 'at' => $timestamp, 'hook' => $hook, 'args' => $args, 'group' => $group, 'status' => 'pending' ];
    return count( $GLOBALS['lc']['actions'] );
}

/** Action Scheduler's answer for a waiting job only: the next pending job with these arguments, if there is one. */
function as_next_scheduled_action( string $hook, array $args = [], string $group = '' ): int|bool {
    foreach ( $GLOBALS['lc']['actions'] as $action ) {
        if ( 'pending' === $action['status'] && $action['hook'] === $hook && $action['args'] === $args && $action['group'] === $group ) return $action['at'];
    }
    return false;
}

/** Action Scheduler's listing of jobs, filtered by status, hook, group and exact arguments. Running jobs are listed only when asked for. */
function as_get_scheduled_actions( array $args = [], string $return_format = 'objects' ): array {
    $ids = [];
    foreach ( $GLOBALS['lc']['actions'] as $index => $action ) {
        if ( isset( $args['status'] ) && $args['status'] !== $action['status'] ) continue;
        if ( isset( $args['hook'] ) && $args['hook'] !== $action['hook'] ) continue;
        if ( isset( $args['group'] ) && $args['group'] !== $action['group'] ) continue;
        if ( array_key_exists( 'args', $args ) && $args['args'] !== $action['args'] ) continue;
        $ids[] = $index + 1;
    }
    return $ids;
}

$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare( string $query, mixed ...$args ): array { return [ $query, $args ]; }
    public function get_col( array $prepared ): array {
        [ $query, $args ] = $prepared;
        if ( str_contains( $query, 'DISTINCT group_id' ) ) return $GLOBALS['lc']['member_groups'][ (int) $args[0] ] ?? [];
        $ids = [];
        foreach ( $GLOBALS['lc']['rows'] as $row ) {
            if ( $row['group_id'] === (int) $args[0] && $row['is_confirmed'] && ! $row['is_banned'] ) $ids[] = $row['user_id'];
        }
        return $ids;
    }
    public function get_var( array $prepared ): ?string {
        [ $query, $args ] = $prepared;
        // GET_LOCK answers 0 when another connection holds the name; the same connection may take it again.
        if ( str_contains( $query, 'GET_LOCK' ) ) {
            $held = $GLOBALS['lc']['locks'][ (string) $args[0] ] ?? null;
            if ( null !== $held && 'self' !== $held ) return '0';
            $GLOBALS['lc']['locks'][ (string) $args[0] ] = 'self';
            return '1';
        }
        if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
            unset( $GLOBALS['lc']['locks'][ (string) $args[0] ] );
            return '1';
        }
        $this->last_error = str_contains( $query, 'wp_bp_groups WHERE' ) && ! empty( $GLOBALS['lc']['groups_unreadable'] ) ? 'Lost connection' : '';
        if ( '' !== $this->last_error ) return null;
        return str_contains( $query, 'wp_bp_groups WHERE' ) && ! empty( $GLOBALS['lc']['groups'][ (int) $args[0] ] ) ? (string) $args[0] : null;
    }
    public function get_results( array $prepared ): array {
        [ , $keys ] = $prepared;
        $rows = [];
        foreach ( $GLOBALS['lc']['meta'] as $group_id => $values ) {
            foreach ( $keys as $key ) {
                if ( ! array_key_exists( $key, $values ) ) continue;
                $value = $values[ $key ];
                $rows[] = (object) [ 'group_id' => $group_id, 'meta_key' => $key, 'meta_value' => is_array( $value ) ? serialize( $value ) : $value ];
            }
        }
        return $rows;
    }
};

class Google_Service_Drive_Permission {
    public function __construct( public array $data = [] ) {}
    public function getId(): ?string { return $this->data['id'] ?? null; }
}

final class Lc_Listed {
    public function __construct( private array $p ) {}
    public function getEmailAddress(): ?string { return $this->p['emailAddress'] ?? null; }
    public function getRole(): ?string { return $this->p['role'] ?? 'reader'; }
    public function getType(): ?string { return 'user'; }
    public function getId(): ?string { return $this->p['emailAddress'] ?? null; }
}

final class Lc_Listing {
    public function __construct( private array $items, private ?string $next ) {}
    public function getPermissions(): array { return $this->items; }
    public function getNextPageToken(): ?string { return $this->next; }
}

/** Google's permissions for the folders: what is asked, what is made, what is removed and what Google refuses. */
final class Lc_Permissions {
    /** @var list<array{folder:string,email:string}> every grant asked for, made or refused */
    public array $attempts = [];
    /** @var list<array{folder:string,email:string,options:array}> grants Google made */
    public array $created = [];
    /** @var list<string> "folder|permission" for every removal Google made */
    public array $deleted = [];
    /** @var list<string> folder of every listing call, one per page */
    public array $listed = [];
    /** @var array<string,array{0:int,1:string}> "folder|email" => [ code, message ] */
    public array $fail_grant = [];
    /** @var array<string,array{0:int,1:string}> permission ID => [ code, message ] */
    public array $fail_delete = [];
    /** @var array<string,list<list<array{emailAddress:string,role:string}>>> existing access by folder, in pages */
    public array $existing = [];
    public ?Closure $on_create = null;

    public function create( string $folder_id, $permission, array $options ): object {
        if ( null !== $this->on_create ) {
            $callback = $this->on_create;
            $this->on_create = null;
            $callback();
        }
        $email = (string) ( $permission->data['emailAddress'] ?? '' );
        $this->attempts[] = [ 'folder' => $folder_id, 'email' => $email ];
        $key = $folder_id . '|' . $email;
        if ( isset( $this->fail_grant[ $key ] ) ) throw new Exception( $this->fail_grant[ $key ][1], $this->fail_grant[ $key ][0] );
        $this->created[] = [ 'folder' => $folder_id, 'email' => $email, 'options' => $options ];
        return new Google_Service_Drive_Permission( [ 'id' => $key ] );
    }

    public function listPermissions( string $folder_id, array $options ): object {
        $this->listed[] = $folder_id;
        $pages = $this->existing[ $folder_id ] ?? [ [] ];
        $index = (int) ( $options['pageToken'] ?? 0 );
        $items = array_map( static fn( array $p ) => new Lc_Listed( $p ), $pages[ $index ] ?? [] );
        return new Lc_Listing( $items, $index + 1 < count( $pages ) ? (string) ( $index + 1 ) : null );
    }

    public function delete( string $folder_id, string $permission_id, array $options ): bool {
        if ( isset( $this->fail_delete[ $permission_id ] ) ) throw new Exception( $this->fail_delete[ $permission_id ][1], $this->fail_delete[ $permission_id ][0] );
        $this->deleted[] = $folder_id . '|' . $permission_id;
        return true;
    }
}

final class Lc_Drive_Service {
    public function __construct( public Lc_Permissions $permissions ) {}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
// The loader loads the notification helper before any job runs; the test loads it here, after its add_action stand-in.
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once $plugin . 'inc/notifications/delivery.php';
require $plugin . 'inc/gdrive-service.php';
require $plugin . 'inc/services/class-group-documents-sharing.php';

$lc_log = tempnam( sys_get_temp_dir(), 'lc-sharing-' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $lc_log );

function lc_reset(): void {
    $GLOBALS['lc'] = [
        'hooks' => [], 'options' => [ IARF_Group_Documents_Access::SITE_OPTION => 'members' ], 'meta' => [], 'groups' => [],
        'users' => [], 'rows' => [], 'member_groups' => [], 'actions' => [], 'locks' => [], 'perms' => new Lc_Permissions(),
    ];
    file_put_contents( $GLOBALS['lc_log'], '' );
    if ( method_exists( IARF_Group_Documents_Sharing::class, 'register_hooks' ) ) IARF_Group_Documents_Sharing::register_hooks();
}

function lc_perms(): Lc_Permissions { return $GLOBALS['lc']['perms']; }

function lc_drive(): IARF_GDrive_Service {
    $drive = ( new ReflectionClass( IARF_GDrive_Service::class ) )->newInstanceWithoutConstructor();
    ( new ReflectionProperty( IARF_GDrive_Service::class, 'service' ) )->setValue( $drive, new Lc_Drive_Service( lc_perms() ) );
    return $drive;
}

function lc_group( int $group, array $folders, string $mode = 'members' ): void {
    $GLOBALS['lc']['groups'][ $group ] = true;
    $GLOBALS['lc']['meta'][ $group ]['iarf_gdrive_folders'] = array_map( static fn( $id ) => [ 'id' => $id, 'name' => $id ], $folders );
    if ( '' !== $mode ) $GLOBALS['lc']['meta'][ $group ][ IARF_Group_Documents_Access::GROUP_META ] = $mode;
}

function lc_member( int $user, string $email, int $group = 42 ): void {
    $GLOBALS['lc']['users'][ $user ] = [ 'ID' => $user, 'user_email' => $email, 'display_name' => "Member {$user}" ];
    $GLOBALS['lc']['rows'][] = [ 'user_id' => $user, 'group_id' => $group, 'is_confirmed' => true, 'is_banned' => false ];
}

function lc_record( int $group, string $folder, array $entries ): void {
    $all = $GLOBALS['lc']['meta'][ $group ][ IARF_Group_Documents_Sharing::SHARED_META ] ?? [];
    $all[ $folder ] = $entries;
    $GLOBALS['lc']['meta'][ $group ][ IARF_Group_Documents_Sharing::SHARED_META ] = $all;
}

function lc_recorded( int $group ): array {
    $value = groups_get_groupmeta( $group, IARF_Group_Documents_Sharing::SHARED_META, true );
    return is_array( $value ) ? $value : [];
}

function lc_problems( int $group ): array {
    $value = groups_get_groupmeta( $group, IARF_Group_Documents_Sharing::PROBLEMS_META, true );
    return is_array( $value ) ? $value : [];
}

function lc_delete_group( int $group ): void {
    $GLOBALS['lc']['groups'][ $group ] = false;
    unset( $GLOBALS['lc']['meta'][ $group ] );
}

function lc_kept( int $group ): ?array {
    $all = get_option( IARF_Group_Documents_Sharing::KEPT_OPTION, [] );
    return is_array( $all ) && isset( $all[ $group ] ) ? $all[ $group ] : null;
}

/** Runs the oldest waiting job through the same entry the platform's hooks use, with the test's Drive service. */
function lc_step(): bool {
    $next = null;
    foreach ( $GLOBALS['lc']['actions'] as $index => $action ) {
        if ( 'pending' === $action['status'] && ( null === $next || $action['at'] < $GLOBALS['lc']['actions'][ $next ]['at'] ) ) $next = $index;
    }
    if ( null === $next ) return false;
    $GLOBALS['lc']['actions'][ $next ]['status'] = 'running';
    IARF_Group_Documents_Sharing::run_job( $GLOBALS['lc']['actions'][ $next ]['hook'], $GLOBALS['lc']['actions'][ $next ]['args'], lc_drive() );
    $GLOBALS['lc']['actions'][ $next ]['status'] = 'done';
    return true;
}

/** Runs waiting jobs until none is left; -1 when they do not end within the limit. */
function lc_drain( int $limit = 40 ): int {
    for ( $run = 0; $run < $limit; $run++ ) {
        if ( ! lc_step() ) return $run;
    }
    return -1;
}

function lc_pending( string $hook = IARF_Group_Documents_Sharing::JOB_HOOK ): int {
    return count( array_filter( $GLOBALS['lc']['actions'], static fn( $a ) => 'pending' === $a['status'] && $a['hook'] === $hook ) );
}

function lc_pending_jobs(): array {
    return array_values( array_filter( $GLOBALS['lc']['actions'], static fn( $a ) => 'pending' === $a['status'] ) );
}

function lc_run_pass( int $group ): string {
    return ( new IARF_Group_Documents_Sharing( lc_drive() ) )->reconcile( $group, 0 );
}

function lc_created_emails(): array { return array_column( lc_perms()->created, 'email' ); }

function lc_attempts_to( string $prefix ): int {
    return count( array_filter( lc_perms()->attempts, static fn( $a ) => str_starts_with( $a['email'], $prefix ) ) );
}

function lc_log_has( string $text ): bool {
    return str_contains( (string) file_get_contents( $GLOBALS['lc_log'] ), $text );
}

$lc_failures = [];
$lc_checks = 0;
$lc_scenario = '';

function lc_check( bool $ok, string $message ): void {
    global $lc_checks, $lc_failures, $lc_scenario;
    $lc_checks++;
    if ( ! $ok ) $lc_failures[] = "{$lc_scenario}: {$message}";
}

/** Runs one scenario on fresh stand-ins. A stand-in or a method that is missing is a failed check, not a crash. */
function lc_scenario( string $name, callable $body ): void {
    global $lc_scenario, $lc_failures;
    $lc_scenario = $name;
    lc_reset();
    try {
        $body();
    } catch ( Throwable $error ) {
        $lc_failures[] = "{$name}: stopped with " . $error->getMessage();
    }
}

// Passes and removals of two groups do not wait for one another.
lc_scenario( 'Two groups', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_group( 43, [ 'folder-b' ] );
    IARF_Group_Documents_Sharing::schedule( 42 );
    IARF_Group_Documents_Sharing::schedule( 43 );
    lc_check( 2 === lc_pending(), 'Both groups have a pass waiting; the second is not dropped.' );
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_check( 2 === lc_pending(), 'A second change for a group with a pass waiting queues no second pass.' );
} );

// A pass that runs out of calls queues its own continuation, and the members are all granted in the end.
lc_scenario( 'Paced pass', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    for ( $user = 100; $user < 125; $user++ ) lc_member( $user, "member{$user}@example.test" );
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_step();
    $waiting = lc_pending_jobs();
    lc_check( 1 === count( $waiting ) && [ 42, 0 ] === $waiting[0]['args'], 'The running pass queues its continuation.' );
    lc_check( 1 === count( $waiting ) && $waiting[0]['at'] - time() >= 59 && $waiting[0]['at'] - time() <= 60, 'The continuation is a minute on.' );
    $passes = lc_drain();
    lc_check( $passes >= 0, 'The passes end.' );
    lc_check( 25 === count( lc_created_emails() ), 'Every member is granted across the passes.' );
} );

// A member who joins while a pass runs is granted, even though the running pass cannot see the change.
lc_scenario( 'Join during a pass', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    lc_member( 8, 'ben@example.test' );
    lc_perms()->on_create = static function (): void {
        lc_member( 99, 'late@example.test' );
        IARF_Group_Documents_Sharing::on_member_changed( (object) [ 'group_id' => 42 ] );
    };
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_check( lc_drain() >= 1 && 0 === lc_pending(), 'The passes run and leave nothing waiting.' );
    lc_check( in_array( 'late@example.test', lc_created_emails(), true ), 'A member who joins during a pass is granted by a later pass.' );
} );

// Refusals are remembered: 25 refused and 5 accepted members still let the pass end.
lc_scenario( 'Refused addresses', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    for ( $i = 1; $i <= 25; $i++ ) {
        $email = sprintf( 'refused%02d@example.test', $i );
        lc_member( 100 + $i, $email );
        lc_perms()->fail_grant[ "folder-a|{$email}" ] = [ 400, 'Invalid sharing request' ];
    }
    for ( $i = 1; $i <= 5; $i++ ) lc_member( 200 + $i, sprintf( 'ok%02d@example.test', $i ) );

    IARF_Group_Documents_Sharing::schedule( 42 );
    $passes = lc_drain();
    lc_check( $passes >= 0 && $passes <= 6, 'With 25 refused members the passes still end.' );
    lc_check( 25 === lc_attempts_to( 'refused' ), 'Each refused address is asked once.' );
    lc_check( 5 === count( lc_created_emails() ), 'The five accepted members are granted.' );
    lc_check( 25 === count( array_filter( lc_problems( 42 ), static fn( $p ) => 'refused' === ( $p['reason'] ?? '' ) ) ), 'Each refusal is noted by member.' );
    lc_check( 'refused01@example.test' === ( lc_problems( 42 )[101]['email'] ?? '' ), 'The note keeps the address that was refused.' );

    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_drain();
    lc_check( 25 === lc_attempts_to( 'refused' ), 'A refused address is not asked again while it is unchanged.' );

    foreach ( lc_problems( 42 ) as $user => $problem ) {
        $GLOBALS['lc']['meta'][42][ IARF_Group_Documents_Sharing::PROBLEMS_META ][ $user ]['at'] = time() - 8 * DAY_IN_SECONDS;
    }
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_drain();
    lc_check( 50 === lc_attempts_to( 'refused' ), 'After a week the refused addresses are asked again.' );

    lc_member( 101, 'refused01b@example.test' );
    lc_perms()->fail_grant[ 'folder-a|refused01b@example.test' ] = [ 400, 'Invalid sharing request' ];
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_drain();
    lc_check( 51 === lc_attempts_to( 'refused' ), 'A changed address is asked at once, and only that one.' );

    lc_check( true === IARF_Group_Documents_Sharing::retry_for_user( 42, 102 ), 'An administrator can ask Google again for a member.' );
    lc_drain();
    lc_check( 52 === lc_attempts_to( 'refused' ), 'The member an administrator asked for is asked again, and nobody else.' );
    lc_check( false === IARF_Group_Documents_Sharing::retry_for_user( 42, 9999 ), 'Asking again for a member with no refusal changes nothing.' );
} );

// Google refuses to remove one person's access: that person is named, the others go on, and the pass ends failed.
lc_scenario( 'Refused removal', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    lc_member( 21, 'former21@example.test' );
    lc_member( 22, 'former22@example.test' );
    $GLOBALS['lc']['rows'] = array_values( array_filter( $GLOBALS['lc']['rows'], static fn( $row ) => 7 === $row['user_id'] ) );
    lc_record( 42, 'folder-a', [
        21 => [ 'email' => 'former21@example.test', 'permission' => 'p21', 'at' => 1000 ],
        22 => [ 'email' => 'former22@example.test', 'permission' => 'p22', 'at' => 1000 ],
    ] );
    lc_perms()->fail_delete['p21'] = [ 403, 'The user does not have sufficient permissions for this file.' ];

    lc_check( 'failed' === lc_run_pass( 42 ), 'A removal Google refuses ends the pass as failed.' );
    lc_check( [ 'folder-a|p22' ] === lc_perms()->deleted, 'The other removal still goes ahead.' );
    lc_check( in_array( 'ann@example.test', lc_created_emails(), true ), 'The grant for the current member still goes ahead.' );
    lc_check( 'removal_refused' === ( lc_problems( 42 )[21]['reason'] ?? '' ), 'The person whose removal Google refused is named.' );
    lc_check( isset( lc_recorded( 42 )['folder-a'][21] ) && ! isset( lc_recorded( 42 )['folder-a'][22] ), 'The refused entry stays recorded; the removed one goes.' );
} );

// Access given by hand, the owner's included, is left alone, and every page of the folder's permissions is read.
lc_scenario( 'Access given by hand', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    lc_member( 8, 'ben@example.test' );
    lc_perms()->existing['folder-a'] = [
        [ [ 'emailAddress' => 'owner@example.test', 'role' => 'owner' ] ],
        [ [ 'emailAddress' => 'Ann@example.test', 'role' => 'reader' ] ],
    ];
    lc_check( 'done' === lc_run_pass( 42 ), 'A pass with access given by hand finishes.' );
    lc_check( [ 'ben@example.test' ] === lc_created_emails(), 'Only the member with no access is granted.' );
    lc_check( 2 === count( lc_perms()->listed ), 'Both pages of the folder permissions are read once in the pass.' );
    lc_check( ! isset( lc_recorded( 42 )['folder-a'][7] ), 'Access given by hand is not recorded.' );
    lc_check( 'done' === lc_run_pass( 42 ) && 1 === count( lc_perms()->created ), 'A second pass grants nothing again.' );
} );

// A grant records when it was made, so an export can say since when.
lc_scenario( 'Grant time', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    $before = time();
    lc_run_pass( 42 );
    $at = (int) ( lc_recorded( 42 )['folder-a'][7]['at'] ?? 0 );
    lc_check( $at >= $before && $at <= time(), 'A grant records when it was made.' );
} );

// A group that is deleted keeps its record until BuddyPress has removed the group, then its access is taken away.
lc_scenario( 'Deleted group', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_record( 42, 'folder-a', [
        7 => [ 'email' => 'ann@example.test', 'permission' => 'p7', 'at' => 1000 ],
        8 => [ 'email' => 'ben@example.test', 'permission' => 'p8', 'at' => 1000 ],
    ] );
    lc_fire( 'groups_before_delete_group', 42 );
    lc_delete_group( 42 );
    lc_fire( 'groups_delete_group', 42 );

    lc_check( 1 === lc_pending(), 'The removal is queued once the group is gone.' );
    lc_check( lc_drain() >= 1 && 0 === lc_pending(), 'The removal runs and leaves nothing waiting.' );
    lc_check( [ 'folder-a|p7', 'folder-a|p8' ] === lc_perms()->deleted, 'Each recorded access of the deleted group is taken away.' );
    lc_check( null === lc_kept( 42 ), 'The kept record goes at the end.' );
    lc_check( [] === lc_recorded( 42 ), 'Nothing is written back to the deleted group.' );
} );

// A deletion that did not happen: the check takes the kept record away, and the normal pass runs. A member who stays keeps access.
lc_scenario( 'Failed deletion', function (): void {
    lc_group( 43, [ 'folder-b' ] );
    lc_member( 7, 'ann@example.test', 43 );
    lc_record( 43, 'folder-b', [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7b', 'at' => 1000 ] ] );
    lc_fire( 'groups_before_delete_group', 43 );
    lc_check( 1 === lc_pending( IARF_Group_Documents_Sharing::DELETION_CHECK_HOOK ), 'The check is queued when the deletion is asked for.' );
    lc_check( lc_drain() >= 1 && 0 === lc_pending(), 'The check runs and leaves nothing waiting.' );

    lc_check( null === lc_kept( 43 ), 'When the group still exists, the kept record goes.' );
    lc_check( [] === lc_perms()->deleted, 'Nothing is removed for a member who stays.' );
    lc_check( [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7b', 'at' => 1000 ] ] === ( lc_recorded( 43 )['folder-b'] ?? [] ), 'The record of the member who stays is kept.' );
} );

// A member who may stay is not taken away by a record that was kept for a group that is still there.
lc_scenario( 'Kept record of a group still there', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    lc_record( 42, 'folder-a', [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7', 'at' => 1000 ] ] );
    lc_fire( 'groups_before_delete_group', 42 );
    lc_check( lc_drain() >= 1 && 0 === lc_pending(), 'The check runs and leaves nothing waiting.' );
    lc_check( [] === lc_perms()->deleted && null === lc_kept( 42 ), 'The kept record of a group still there takes away nobody\'s access.' );
} );

// Once the account is gone there is no one left to ask: a removal Google refuses is final, and one log line says so.
lc_scenario( 'Deleted account', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_record( 42, 'folder-a', [ 33 => [ 'email' => 'gone33@example.test', 'permission' => 'p33', 'at' => 1000 ] ] );
    lc_perms()->fail_delete['p33'] = [ 403, 'Forbidden' ];

    lc_check( 'done' === lc_run_pass( 42 ), 'The pass for a deleted account ends as done.' );
    lc_check( [] === lc_recorded( 42 ), 'The record for a deleted account goes, though Google refused.' );
    lc_check( [] === lc_problems( 42 ), 'No note is left for a deleted account.' );
    lc_check( lc_log_has( 'user 33' ) && lc_log_has( 'group 42' ) && ! lc_log_has( 'gone33' ), 'One log line names the group and the user, and no address.' );
} );

// Erasure takes a person out of every group that holds them, also where the membership is gone, and the export lists them.
lc_scenario( 'Erasure and export', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_record( 42, 'folder-a', [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7', 'at' => 1700000000 ] ] );
    $GLOBALS['lc']['meta'][42][ IARF_Group_Documents_Sharing::PROBLEMS_META ] = [ 7 => [ 'reason' => 'refused', 'email' => 'ann@example.test', 'at' => 1700000000 ] ];

    lc_group( 43, [ 'folder-b' ] );
    lc_record( 43, 'folder-b', [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7b', 'at' => 1700000000 ] ] );
    lc_fire( 'groups_before_delete_group', 43 );
    lc_delete_group( 43 );
    lc_fire( 'groups_delete_group', 43 );

    lc_group( 44, [ 'folder-c' ] );
    $GLOBALS['lc']['meta'][44][ IARF_Group_Documents_Sharing::PROBLEMS_META ] = [ 7 => [ 'reason' => 'no_address', 'at' => 1700000000 ] ];

    lc_perms()->fail_delete['p7'] = [ 403, 'Forbidden' ];
    lc_perms()->fail_delete['p7b'] = [ 403, 'Forbidden' ];

    $export = IARF_Group_Documents_Sharing::export_for_user( 7 );
    $groups = array_map( static fn( $item ) => $item['group_id'], $export );
    sort( $groups );
    lc_check( [ 42, 43, 44 ] === $groups, 'The export names every group that holds the person.' );
    $since = null;
    foreach ( $export as $item ) if ( 42 === $item['group_id'] ) $since = $item['since'];
    lc_check( gmdate( 'c', 1700000000 ) === $since, 'The export gives since when, where it is known.' );

    IARF_Group_Documents_Sharing::erase_for_user( 7 );
    lc_check( 3 === lc_pending( IARF_Group_Documents_Sharing::ERASE_HOOK ), 'Erasure is queued in each group that holds the person.' );
    lc_check( lc_drain() >= 1 && 0 === lc_pending(), 'The erasure runs and leaves nothing waiting.' );
    lc_check( [] === lc_recorded( 42 ) && [] === lc_problems( 42 ), 'The record and the note go in a live group, though Google refused.' );
    lc_check( null === lc_kept( 43 ), 'The kept record of a deleted group loses the person.' );
    lc_check( [] === lc_problems( 44 ), 'A note in a group where the membership is gone goes too.' );
    lc_check( [] === IARF_Group_Documents_Sharing::export_for_user( 7 ), 'Nothing is left to export for the person.' );
    lc_check( lc_log_has( 'user 7' ) && lc_log_has( 'group 42' ) && ! lc_log_has( 'ann@example.test' ), 'The log names the group and the user, never the address.' );
} );

// A change that arrives while the same pass is running is queued: that pass may have read the members before the change.
lc_scenario( 'Change during a running pass', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    $GLOBALS['lc']['actions'][] = [ 'at' => time(), 'hook' => IARF_Group_Documents_Sharing::JOB_HOOK, 'args' => [ 42, 0 ], 'group' => IARF_Group_Documents_Sharing::GROUP, 'status' => 'running' ];
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_check( 1 === lc_pending(), 'A change that arrives while the same pass runs is queued.' );
} );

// The database does not say whether the group is there: nothing is removed, the record stays, and the pass comes back.
lc_scenario( 'Database silent about the group', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    lc_member( 7, 'ann@example.test' );
    lc_record( 42, 'folder-a', [ 7 => [ 'email' => 'ann@example.test', 'permission' => 'p7', 'at' => 1000 ] ] );
    lc_fire( 'groups_before_delete_group', 42 );
    $GLOBALS['lc']['groups_unreadable'] = true;
    lc_check( lc_step(), 'The check runs.' );
    lc_check( [] === lc_perms()->deleted && null !== lc_kept( 42 ), 'Nobody loses access while the database cannot answer, and the record stays.' );
    lc_check( 1 === lc_pending( IARF_Group_Documents_Sharing::JOB_HOOK ), 'The pass is queued again.' );
    $GLOBALS['lc']['groups_unreadable'] = false;
    lc_drain();
    lc_check( [] === lc_perms()->deleted && null === lc_kept( 42 ), 'Once the group is seen to exist, the record goes and access stays.' );
} );

// A deletion check for a group with nothing kept does nothing and makes no Google call.
lc_scenario( 'Deletion check with nothing kept', function (): void {
    lc_group( 44, [ 'folder-c' ] );
    lc_member( 7, 'ann@example.test', 44 );
    IARF_Group_Documents_Sharing::run_job( IARF_Group_Documents_Sharing::DELETION_CHECK_HOOK, [ 44 ], lc_drive() );
    lc_check( [] === lc_perms()->attempts && [] === lc_perms()->created && [] === lc_perms()->deleted, 'A check with nothing kept asks Google for nothing.' );
} );

// The group lock: one job at a time per group; a held lock queues the same job again a minute on; the lock is always released.
lc_scenario( 'Group lock', function (): void {
    $ran = 0;
    $work = static function () use ( &$ran ): void { $ran++; };
    $hook = IARF_Group_Documents_Sharing::JOB_HOOK;
    lc_check( true === IARF_Group_Documents_Sharing::with_group_lock( 42, $hook, [ 42, 0 ], $work ) && 1 === $ran, 'A free lock runs the job.' );
    lc_check( [] === $GLOBALS['lc']['locks'], 'The lock is released afterwards.' );

    $GLOBALS['lc']['locks']['wp_iarf_docs_share_42'] = 'other';
    $ran = 0;
    lc_check( false === IARF_Group_Documents_Sharing::with_group_lock( 42, $hook, [ 42, 0 ], $work ) && 0 === $ran, 'A lock held by another job does not run the job.' );
    lc_check( 1 === lc_pending() && lc_pending_jobs()[0]['args'] === [ 42, 0 ], 'The same job is queued again.' );
    $waiting = lc_pending_jobs();
    lc_check( $waiting !== [] && $waiting[0]['at'] - time() >= 59 && $waiting[0]['at'] - time() <= 60, 'The job is queued again a minute on.' );
    IARF_Group_Documents_Sharing::with_group_lock( 42, $hook, [ 42, 0 ], $work );
    lc_check( 1 === lc_pending(), 'The job waiting again is not queued twice.' );
    lc_check( 'other' === ( $GLOBALS['lc']['locks']['wp_iarf_docs_share_42'] ?? null ), 'The other holder keeps the lock.' );

    $ran = 0;
    lc_check( true === IARF_Group_Documents_Sharing::with_group_lock( 43, $hook, [ 43, 0 ], $work ) && 1 === $ran, 'Another group is not held up by that lock.' );

    unset( $GLOBALS['lc']['locks']['wp_iarf_docs_share_42'] );
    $failing = static function (): void { throw new RuntimeException( 'The job failed.' ); };
    $thrown = false;
    try {
        IARF_Group_Documents_Sharing::with_group_lock( 44, $hook, [ 44, 0 ], $failing );
    } catch ( RuntimeException $error ) {
        $thrown = true;
    }
    lc_check( $thrown && ! isset( $GLOBALS['lc']['locks']['wp_iarf_docs_share_44'] ), 'A job that fails is reported, and the lock is released.' );
} );

// Scheduling a plain change twice queues one pass.
lc_scenario( 'One pass per group', function (): void {
    lc_group( 42, [ 'folder-a' ] );
    IARF_Group_Documents_Sharing::schedule( 42 );
    IARF_Group_Documents_Sharing::schedule( 42 );
    lc_check( 1 === lc_pending(), 'A second change does not queue a second pass.' );
} );

// The calls for a members-only group of forty members on two folders: one grant per member and folder, and one listing
// of a folder in each pass that grants on it. Twenty calls a pass, so five passes, a minute apart.
lc_scenario( 'Forty members on two folders', function (): void {
    lc_group( 42, [ 'folder-a', 'folder-b' ] );
    for ( $user = 100; $user < 140; $user++ ) lc_member( $user, "member{$user}@example.test" );
    IARF_Group_Documents_Sharing::schedule( 42 );
    $passes = lc_drain();
    lc_check( 5 === $passes, 'Forty members on two folders take five passes.' );
    lc_check( 80 === count( lc_perms()->created ) && 80 === count( lc_perms()->attempts ), 'Each member is granted once on each folder, and no grant is asked twice.' );
    lc_check( 6 === count( lc_perms()->listed ), 'A folder is listed once in each pass that grants on it.' );
} );

unlink( $lc_log );

if ( [] !== $lc_failures ) {
    foreach ( $lc_failures as $failure ) fwrite( STDERR, "Group documents sharing lifecycle failed: {$failure}\n" );
    exit( 1 );
}
echo "Group documents sharing lifecycle checks passed ({$lc_checks} assertions).\n";
