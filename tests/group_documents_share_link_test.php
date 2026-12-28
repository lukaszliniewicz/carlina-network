<?php

declare(strict_types=1);

// The read-only link of a group's Documents file, and the group's choice of who may open its files. The real group
// service and Drive service run over stand-ins for WordPress, BuddyPress and the Google client; the stand-in records
// every permission Google would be asked to create, and no call reaches Google.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return (int) $GLOBALS['share_user']; }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && 6 === get_current_user_id(); }
function is_super_admin( mixed $user_id = null ): bool { return 6 === get_current_user_id(); }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['share_groups'][ $group_id ]['admins'] ?? [], true ); }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['share_groups'][ $group_id ]['mods'] ?? [], true ); }
function groups_is_user_member( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['share_groups'][ $group_id ]['members'] ?? [], true ); }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { return $GLOBALS['share_groupmeta'][ $group_id ][ $key ] ?? ''; }
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool { $GLOBALS['share_groupmeta'][ $group_id ][ $key ] = $value; return true; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['share_options'][ $name ] ?? $default; }
function add_option( string $name, mixed $value, string $deprecated = '', mixed $autoload = true ): bool {
    if ( array_key_exists( $name, $GLOBALS['share_options'] ) ) return false;
    $GLOBALS['share_options'][ $name ] = $value;
    return true;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['share_options'][ $name ] = $value; return true; }
function maybe_unserialize( mixed $value ): mixed { return is_string( $value ) ? unserialize( $value ) : $value; }
function get_userdata( int $user_id ): ?object {
    $user = $GLOBALS['share_users'][ $user_id ] ?? null;
    return $user ? (object) $user : null;
}
function sanitize_email( string $email ): string { return trim( $email ); }
function is_email( string $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function buddypress(): object { return (object) [ 'groups' => (object) [ 'table_name_groupmeta' => 'wp_bp_groups_groupmeta', 'table_name_members' => 'wp_bp_groups_members' ] ]; }
function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
    $GLOBALS['share_scheduled'][] = [ 'hook' => $hook, 'args' => $args ];
    return count( $GLOBALS['share_scheduled'] );
}
$GLOBALS['wpdb'] = new class {
    public function prepare( string $query, mixed ...$args ): array { return [ $query, $args ]; }
    public function get_col( array $prepared ): array {
        [ $query, $args ] = $prepared;
        if ( str_contains( $query, 'DISTINCT group_id' ) ) return [];
        return [];
    }
    public function get_var( array $prepared ): int { return 0; }
};

class Google_Service_Drive_Permission { public function __construct( public array $data = [] ) {} public function getId(): ?string { return $this->data['id'] ?? null; } }
class Google_Service_Drive_DriveFile { public function __construct( public array $data = [] ) {} }
class Google_Service_Drive_DriveFileShortcutDetails { public ?string $targetId = null; public function setTargetId( string $id ): void { $this->targetId = $id; } }

/** A Drive file as the client returns it, with the getters the service reads and the public fields it names. */
final class Share_Drive_Item {
    public function __construct( public string $id, public string $mimeType, public string $webViewLink, private array $parents ) {}
    public function getMimeType(): string { return $this->mimeType; }
    public function getParents(): array { return $this->parents; }
    public function getShortcutDetails(): ?object { return null; }
}

final class Share_Drive_Files {
    public function get( string $file_id, array $options = [] ): object {
        $item = $GLOBALS['share_drive_items'][ $file_id ] ?? null;
        if ( null === $item ) throw new Exception( 'File not found', 404 );
        return new Share_Drive_Item( $file_id, $item['mimeType'], 'https://drive.example.test/file/' . $file_id, $item['parents'] );
    }
}

final class Share_Drive_Permissions {
    public function create( string $file_id, $permission, array $options ): object {
        $GLOBALS['share_permissions'][] = [ 'file' => $file_id, 'type' => $permission->data['type'] ?? '', 'role' => $permission->data['role'] ?? '' ];
        return new Google_Service_Drive_Permission( [ 'id' => 'anyone-' . count( $GLOBALS['share_permissions'] ) ] );
    }
}

final class Share_Drive_Client {
    public function __construct( public Share_Drive_Files $files, public Share_Drive_Permissions $permissions ) {}
}

// The Free Library client the Drive service asks for; the real service constructs over it.
class Free_Library_Google_Drive_API {
    public static function instance(): self { return new self(); }
    public function is_authorized(): bool { return true; }
    public function get_client(): object { return new stdClass(); }
}
class Google_Service_Drive {
    public Share_Drive_Files $files;
    public Share_Drive_Permissions $permissions;
    public function __construct( object $client ) {
        $this->files = $GLOBALS['share_drive_files'];
        $this->permissions = $GLOBALS['share_drive_permissions'];
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/gdrive-service.php';
require $plugin . 'inc/services/class-group-documents-sharing.php';
// Scheduling goes through the notification helper, which the module loads with its top-level hooks: no-op hooks suffice here.
function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }
require $plugin . 'inc/notifications/delivery.php';
require $plugin . 'inc/services/class-group-service.php';

$checks = 0;
function share_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents share link failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

function share_reset( string $mode = 'members' ): void {
    $GLOBALS['share_drive_files'] = new Share_Drive_Files();
    $GLOBALS['share_drive_permissions'] = new Share_Drive_Permissions();
    $GLOBALS['share_permissions'] = [];
    $GLOBALS['share_scheduled'] = [];
    $GLOBALS['share_options'] = [ IARF_Group_Documents_Access::SITE_OPTION => 'members' ];
    $GLOBALS['share_groupmeta'] = [ 42 => [
        'iarf_gdrive_folders' => [ [ 'id' => 'root-42', 'name' => 'Documents' ] ],
        IARF_Group_Documents_Access::GROUP_META => $mode,
    ] ];
    $GLOBALS['share_groups'] = [ 42 => [ 'members' => [ 7, 10 ], 'admins' => [ 10 ] ] ];
    $GLOBALS['share_users'] = [ 7 => [ 'ID' => 7, 'user_email' => 'ann@example.test', 'display_name' => 'Ann' ] ];
    $GLOBALS['share_drive_items'] = [
        'root-42' => [ 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [] ],
        'sub-42' => [ 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [ 'root-42' ] ],
        'minutes-42' => [ 'mimeType' => 'application/vnd.google-apps.document', 'parents' => [ 'sub-42' ] ],
        'outside-9' => [ 'mimeType' => 'application/vnd.google-apps.document', 'parents' => [ 'elsewhere' ] ],
    ];
}

function share_as( int $user_id ): void { $GLOBALS['share_user'] = $user_id; }
function share_service(): IARF_Group_Service { return new IARF_Group_Service(); }

// Members-only: the file's own address, and nothing is shared.
share_reset( 'members' );
share_as( 7 );
$link = share_service()->docs_share_file( 42, 'minutes-42' );
share_check( is_array( $link ) && 'https://drive.example.test/file/minutes-42' === $link['webViewLink'], 'A member gets the file\'s own address in a members-only group.' );
share_check( [] === $GLOBALS['share_permissions'], 'A members-only link adds no permission.' );

// Anyone with the link: only a manager may create the reader link, and it is created for the file alone.
share_reset( 'anyone' );
share_as( 7 );
$refused = share_service()->docs_share_file( 42, 'minutes-42' );
share_check( is_wp_error( $refused ) && 'docs_forbidden' === $refused->get_error_code() && [] === $GLOBALS['share_permissions'], 'A member may not create a public link where links are open.' );
share_as( 10 );
$shared = share_service()->docs_share_file( 42, 'minutes-42' );
share_check( is_array( $shared ) && [ [ 'file' => 'minutes-42', 'type' => 'anyone', 'role' => 'reader' ] ] === $GLOBALS['share_permissions'], 'A group administrator creates one reader link for the file.' );

// Folders have no link, in either setting.
share_reset( 'members' );
share_as( 10 );
$folder = share_service()->docs_share_file( 42, 'sub-42' );
share_check( is_wp_error( $folder ) && 'docs_share_files_only' === $folder->get_error_code(), 'A folder has no link.' );
share_reset( 'anyone' );
share_as( 10 );
share_check( is_wp_error( share_service()->docs_share_file( 42, 'sub-42' ) ) && [] === $GLOBALS['share_permissions'], 'A folder gets no reader link even where links are open.' );

// A file outside the group's folders is refused the same way as a file that does not exist.
share_reset( 'members' );
share_as( 7 );
$outside = share_service()->docs_share_file( 42, 'outside-9' );
share_check( is_wp_error( $outside ) && 'docs_object_outside_group' === $outside->get_error_code() && [] === $GLOBALS['share_permissions'], 'A file outside the group is refused.' );

// The group's choice: a blank value follows the site, a known value is stored, and anything else is refused.
share_reset( 'members' );
share_as( 10 );
$refused = share_service()->docs_set_group_access( 42, 'everyone' );
share_check( is_wp_error( $refused ) && 'docs_access_invalid' === $refused->get_error_code() && 'members' === $GLOBALS['share_groupmeta'][42][ IARF_Group_Documents_Access::GROUP_META ], 'An unknown group setting is refused and nothing changes.' );
share_check( [] === $GLOBALS['share_scheduled'], 'A refused setting queues nothing.' );
$set = share_service()->docs_set_group_access( 42, 'anyone' );
share_check( 'anyone' === ( $set['open_to'] ?? '' ) && 'anyone' === IARF_Group_Documents_Access::for_group( 42 ), 'A group administrator opens the group to anyone with the link.' );
share_check( 1 === count( $GLOBALS['share_scheduled'] ) && IARF_Group_Documents_Sharing::JOB_HOOK === $GLOBALS['share_scheduled'][0]['hook'], 'A change queues the membership pass for the group.' );
share_service()->docs_set_group_access( 42, '' );
share_check( 'members' === IARF_Group_Documents_Access::for_group( 42 ) && '' === $GLOBALS['share_groupmeta'][42][ IARF_Group_Documents_Access::GROUP_META ], 'A blank group choice follows the site again.' );

// The site's answer is stored, and an unknown one is refused.
share_reset( 'members' );
share_as( 6 );
share_check( is_wp_error( share_service()->docs_set_site_access( 'public' ) ) && 'members' === get_option( IARF_Group_Documents_Access::SITE_OPTION ), 'An unknown site setting is refused.' );
$site = share_service()->docs_set_site_access( 'anyone' );
share_check( 'anyone' === ( $site['open_to'] ?? '' ) && 'anyone' === IARF_Group_Documents_Access::site_setting(), 'A site administrator sets the site answer.' );

// What Google refused is shown to the group's managers, by name, and not to members.
share_reset( 'members' );
$GLOBALS['share_groupmeta'][42][ IARF_Group_Documents_Sharing::PROBLEMS_META ] = [ 7 => [ 'reason' => 'refused', 'at' => 1 ], 'drive' => [ 'reason' => 'drive_unavailable', 'at' => 1 ] ];
share_as( 10 );
$listing = ( new ReflectionMethod( IARF_Group_Service::class, 'docs_sharing_state' ) );
$listing->setAccessible( true );
$manager_state = $listing->invoke( share_service(), 42 );
share_check( [ [ 'user_id' => 7, 'name' => 'Ann', 'reason' => 'refused' ], [ 'user_id' => 0, 'name' => '', 'reason' => 'drive_unavailable' ] ] === $manager_state['sharing_problems'], 'A manager is told which member Google refused, by name, and which member to ask again.' );
share_as( 7 );
$member_state = $listing->invoke( share_service(), 42 );
share_check( ! array_key_exists( 'sharing_problems', $member_state ) && 'members' === $member_state['open_to'], 'A member is told how the files are open, and nothing about refusals.' );

echo "Group documents share link checks passed ({$checks} assertions).\n";
