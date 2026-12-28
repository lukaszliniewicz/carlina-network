<?php

declare(strict_types=1);

// Who may rename, move or delete a group's Documents, decided per folder, and what a listing says each person may do.
// The real group service and Drive service run over a stand-in for WordPress and for the Google client, whose answers
// have the shape the Drive API sends. No call reaches Google.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function get_current_user_id(): int { return (int) $GLOBALS['cd_user']; }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && 6 === get_current_user_id(); }
function is_super_admin( mixed $user_id = null ): bool { return false; }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['cd_groups'][ $group_id ]['admins'] ?? [], true ); }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['cd_groups'][ $group_id ]['mods'] ?? [], true ); }
function groups_is_user_member( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['cd_groups'][ $group_id ]['members'] ?? [], true ); }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { return $GLOBALS['cd_meta'][ $group_id ][ $key ] ?? ''; }
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool { $GLOBALS['cd_meta'][ $group_id ][ $key ] = $value; return true; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['cd_options'][ $name ] ?? $default; }
function add_option( string $name, mixed $value, string $deprecated = '', mixed $autoload = true ): bool { $GLOBALS['cd_options'][ $name ] ??= $value; return true; }
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['cd_options'][ $name ] = $value; return true; }
function get_transient( string $key ): mixed { return $GLOBALS['cd_transients'][ $key ] ?? false; }
function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { $GLOBALS['cd_transients'][ $key ] = $value; return true; }
function delete_transient( string $key ): bool { unset( $GLOBALS['cd_transients'][ $key ] ); return true; }
function get_userdata( int $user_id ): ?object { return null; }

class Google_Service_Drive_Permission { public function __construct( public array $data = [] ) {} }
class Google_Service_Drive_DriveFile {
    public function __construct( public array $data = [] ) {}
    public function getParents(): array { return (array) ( $this->data['parents'] ?? [] ); }
}
class Google_Service_Drive_DriveFileShortcutDetails { public ?string $targetId = null; }

/** A Drive item as the client returns it: public fields for the names the service reads, and the getters. */
final class Change_Drive_Item {
    public function __construct(
        public string $id,
        public string $name,
        public string $mimeType,
        public array $parents,
        public ?array $appProperties = null,
        public string $webViewLink = '',
        public bool $trashed = false,
        public string $iconLink = '',
        public string $thumbnailLink = '',
        public string $modifiedTime = '',
    ) {}
    public function getId(): string { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getMimeType(): string { return $this->mimeType; }
    public function getParents(): array { return $this->parents; }
    public function getAppProperties(): ?array { return $this->appProperties; }
    public function getShortcutDetails(): ?object { return null; }
    public function getWebViewLink(): string { return $this->webViewLink; }
}

final class Change_Drive_List {
    public function __construct( private array $files ) {}
    public function getFiles(): array { return $this->files; }
    public function getNextPageToken(): ?string { return null; }
}

/** The files resource: answers as the Drive v3 client gives them, and failures as its exceptions. */
final class Change_Drive_Files {
    private int $created = 0;

    private function fail( string $id, string $operation ): void {
        $failure = $GLOBALS['cd_fail'][ $id ] ?? null;
        if ( null !== $failure && in_array( $operation, $failure['operations'], true ) ) throw new Exception( 'Drive did not answer.', $failure['code'] );
    }

    private function item( string $id ): Change_Drive_Item {
        $item = $GLOBALS['cd_items'][ $id ] ?? null;
        if ( null === $item ) throw new Exception( 'File not found: ' . $id, 404 );
        return $item;
    }

    public function get( string $file_id, array $options = [] ): Change_Drive_Item {
        $this->fail( $file_id, 'get' );
        return $this->item( $file_id );
    }

    public function listFiles( array $options ): Change_Drive_List {
        preg_match( "/'([^']+)' in parents/", (string) $options['q'], $match );
        $parent = $match[1] ?? '';
        $found = [];
        foreach ( $GLOBALS['cd_items'] as $item ) {
            if ( in_array( $parent, $item->parents, true ) && ! $item->trashed ) $found[] = $item;
        }
        return new Change_Drive_List( $found );
    }

    public function create( $metadata, array $options = [] ): Change_Drive_Item {
        $data = $metadata->data;
        if ( ! empty( $GLOBALS['cd_fail_create'][ (string) ( $data['name'] ?? '' ) ] ) ) throw new Exception( 'Drive did not answer.', 503 );
        $this->created++;
        $id = 'new-' . $this->created;
        $item = new Change_Drive_Item( $id, (string) ( $data['name'] ?? '' ), (string) ( $data['mimeType'] ?? 'application/octet-stream' ), (array) ( $data['parents'] ?? [] ), $data['appProperties'] ?? null, 'https://drive.example.test/file/' . $id );
        $GLOBALS['cd_items'][ $id ] = $item;
        $GLOBALS['cd_writes'][] = [ 'create', $id, $data ];
        return $item;
    }

    public function update( string $file_id, $metadata, array $options = [] ): Change_Drive_Item {
        $this->fail( $file_id, 'update' );
        $item = $this->item( $file_id );
        $data = $metadata->data ?? [];
        if ( isset( $data['name'] ) ) $item->name = (string) $data['name'];
        if ( isset( $data['trashed'] ) ) $item->trashed = (bool) $data['trashed'];
        if ( isset( $options['addParents'] ) ) $item->parents = [ (string) $options['addParents'] ];
        $GLOBALS['cd_writes'][] = [ 'update', $file_id, $data + array_intersect_key( $options, [ 'addParents' => true ] ) ];
        return $item;
    }
}

final class Change_Drive_Permissions {
    public function create( string $file_id, $permission, array $options ): object {
        $GLOBALS['cd_writes'][] = [ 'permission', $file_id, $permission->data ];
        return new class { public function getId(): string { return 'perm-1'; } };
    }
    public function delete( string $file_id, string $permission_id, array $options ): void {
        $failure = $GLOBALS['cd_fail'][ $file_id ] ?? null;
        if ( null !== $failure && in_array( 'delete', $failure['operations'], true ) ) throw new Exception( 'Drive did not answer.', $failure['code'] );
        if ( ! isset( $GLOBALS['cd_items'][ $file_id ] ) ) throw new Exception( 'File not found: ' . $file_id, 404 );
        $GLOBALS['cd_writes'][] = [ 'unpermission', $file_id, $permission_id ];
    }
}

final class Change_Drive_Client {
    public function setDefer( bool $defer ): void {}
    public function setUseBatch( bool $batch ): void {}
}

class Free_Library_Google_Drive_API {
    public static function instance(): self { return new self(); }
    public function is_authorized(): bool { return true; }
    public function get_client(): Change_Drive_Client { return new Change_Drive_Client(); }
}

class Google_Service_Drive {
    public Change_Drive_Files $files;
    public Change_Drive_Permissions $permissions;
    public function __construct( object $client ) {
        $this->files = new Change_Drive_Files();
        $this->permissions = new Change_Drive_Permissions();
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/gdrive-service.php';
require $plugin . 'inc/services/class-group-documents-sharing.php';
require $plugin . 'inc/services/class-group-service.php';

$checks = 0;
function change_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents change policy failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

const FOLDER = 'application/vnd.google-apps.folder';
const DOCUMENT = 'application/vnd.google-apps.document';

function change_put( string $id, string $mime, array $parents, ?array $properties = null ): void {
    $GLOBALS['cd_items'][ $id ] = new Change_Drive_Item( $id, $id . ' name', $mime, $parents, $properties, 'https://drive.example.test/file/' . $id );
}

/** A group 42 with one folder, a subfolder under it and a second level below that, and files of each kind. */
function change_reset(): void {
    $GLOBALS['cd_items'] = [];
    $GLOBALS['cd_writes'] = [];
    $GLOBALS['cd_fail'] = [];
    $GLOBALS['cd_transients'] = [];
    $GLOBALS['cd_meta'] = [ 42 => [ 'iarf_gdrive_folders' => [ [ 'id' => 'root-42', 'name' => 'Documents' ] ] ] ];
    $GLOBALS['cd_options'] = [ IARF_Group_Documents_Access::SITE_OPTION => 'members' ];
    $GLOBALS['cd_groups'] = [ 42 => [ 'admins' => [ 10 ], 'mods' => [ 12 ], 'members' => [ 7, 8, 10, 12 ] ] ];

    change_put( 'root-42', FOLDER, [] );
    change_put( 'sub-42', FOLDER, [ 'root-42' ] );
    change_put( 'deep-42', FOLDER, [ 'sub-42' ] );
    change_put( 'ann-root', DOCUMENT, [ 'root-42' ], [ 'iarf_uploader' => '7' ] );
    change_put( 'bob-root', DOCUMENT, [ 'root-42' ], [ 'iarf_uploader' => '8' ] );
    change_put( 'plain-root', DOCUMENT, [ 'root-42' ] );
    change_put( 'ann-sub', DOCUMENT, [ 'sub-42' ], [ 'iarf_uploader' => '7' ] );
    change_put( 'ann-deep', DOCUMENT, [ 'deep-42' ], [ 'iarf_uploader' => '7' ] );
    change_put( 'two-parents', DOCUMENT, [ 'root-42', 'sub-42' ], [ 'iarf_uploader' => '7' ] );
    change_put( 'ann-elsewhere', DOCUMENT, [ 'elsewhere' ], [ 'iarf_uploader' => '7' ] );
}

function change_as( int $user_id ): void { $GLOBALS['cd_user'] = $user_id; }
function change_service(): IARF_Group_Service { return new IARF_Group_Service(); }
function change_refused( $result, string $code ): bool { return is_wp_error( $result ) && $code === $result->get_error_code(); }
function change_writes(): array { return array_values( array_filter( $GLOBALS['cd_writes'], static fn( array $w ): bool => in_array( $w[0], [ 'update', 'create' ], true ) ) ); }

// The default is administrators only, as before the choice existed: a member may change nothing a manager did not put there.
change_reset();
change_as( 7 );
change_check( change_refused( change_service()->docs_rename_file( 42, 'ann-root', 'Mine' ), 'docs_forbidden' ), 'A member without a choice may not rename her own file: the default is administrators only.' );
change_check( change_refused( change_service()->docs_delete_file( 42, 'ann-root' ), 'docs_forbidden' ), 'A member without a choice may not delete her own file.' );
change_check( change_refused( change_service()->docs_move_file( 42, 'ann-root', 'sub-42' ), 'docs_forbidden' ), 'A member without a choice may not move her own file.' );
change_check( [] === change_writes(), 'A refused change reaches Drive with no write.' );

change_as( 10 );
$renamed = change_service()->docs_rename_file( 42, 'bob-root', 'Renamed by admin' );
change_check( is_array( $renamed ) && 'Renamed by admin' === $GLOBALS['cd_items']['bob-root']->name, 'A group administrator may rename a member\'s file.' );
change_as( 12 );
change_check( is_array( change_service()->docs_delete_file( 42, 'bob-root' ) ) && true === $GLOBALS['cd_items']['bob-root']->trashed, 'A moderator may delete a file, as before.' );

// Outside the group the same refusal as a missing file, whoever asks.
change_reset();
change_as( 10 );
change_check( change_refused( change_service()->docs_rename_file( 42, 'ann-elsewhere', 'x' ), 'docs_object_outside_group' ), 'An administrator may not rename a file outside the group\'s folders.' );
change_as( 9 );
change_check( ! is_array( change_service()->docs_delete_file( 42, 'ann-root' ) ), 'A person who is not in the group may not delete a file.' );
change_check( [] === change_writes(), 'A refusal outside the group reaches Drive with no write.' );

// Members, their own files: a member changes the files she uploaded and no one else's, and no folder.
change_reset();
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'members_own' );
change_as( 7 );
change_check( is_array( change_service()->docs_rename_file( 42, 'ann-root', 'Mine now' ) ), 'Under members, their own files, a member renames the file she uploaded.' );
change_check( change_refused( change_service()->docs_rename_file( 42, 'bob-root', 'Not mine' ), 'docs_forbidden' ), 'Under members, their own files, a member may not rename another member\'s file.' );
change_check( change_refused( change_service()->docs_rename_file( 42, 'plain-root', 'No owner' ), 'docs_forbidden' ), 'A file without an uploader tag belongs to nobody, so a member may not change it.' );
change_check( change_refused( change_service()->docs_rename_file( 42, 'sub-42', 'Folder' ), 'docs_forbidden' ), 'Under members, their own files, a member may not rename a folder.' );
change_check( is_array( change_service()->docs_move_file( 42, 'ann-root', 'sub-42' ) ), 'A member may move her own file to a folder under the same choice.' );
change_check( is_array( change_service()->docs_delete_file( 42, 'ann-deep' ) ), 'The choice of the folder above reaches a deeper folder without its own choice.' );

// All members: any member may change any item in the folder.
change_reset();
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'all_members' );
change_as( 7 );
change_check( is_array( change_service()->docs_rename_file( 42, 'bob-root', 'Anyone may rename' ) ), 'Under all members, a member may rename a file another member uploaded.' );
change_check( change_refused( change_service()->docs_rename_file( 42, 'two-parents', 'Several folders' ), 'docs_forbidden' ), 'A file with more than one folder is refused to a member, whatever the choice.' );

// A choice on a subfolder overrides the folder above it, and subfolders without one follow the nearest choice.
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'sub-42', 'admins' );
change_as( 7 );
change_check( change_refused( change_service()->docs_rename_file( 42, 'ann-sub', 'Blocked here' ), 'docs_forbidden' ), 'A subfolder set to admins only refuses a member even where the folder above allows all members.' );
change_check( change_refused( change_service()->docs_rename_file( 42, 'ann-deep', 'Blocked below' ), 'docs_forbidden' ), 'A folder without a choice follows the nearest choice above it, which here is admins only.' );
change_check( is_array( change_service()->docs_rename_file( 42, 'ann-root', 'Still open' ) ), 'The folder above keeps its own choice for the files in it.' );

// A move needs the choice of the folder the file goes to as well as of the one it leaves.
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'sub-42', 'inherit' );
change_service()->docs_set_change_policy( 42, 'root-42', 'members_own' );
change_as( 7 );
change_check( is_array( change_service()->docs_move_file( 42, 'ann-root', 'sub-42' ) ), 'A move to a folder under the same choice is allowed.' );
change_put( 'ann-root2', DOCUMENT, [ 'root-42' ], [ 'iarf_uploader' => '7' ] );
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'sub-42', 'admins' );
change_as( 7 );
// The file may be changed where it lies, but not in the folder it is moved to: the member is told so, by name of the rule.
$moved = change_service()->docs_move_file( 42, 'ann-root2', 'sub-42' );
change_check( change_refused( $moved, 'docs_move_refused' ) && 'You can move your files only into folders where members may change files.' === $moved->get_error_message(), 'A move into a folder members may not change files in is refused with that reason.' );
// A file she may not change where it lies gets the general refusal, whatever the folder it goes to.
change_check( change_refused( change_service()->docs_move_file( 42, 'bob-root', 'sub-42' ), 'docs_forbidden' ), 'A file she may not change is refused with the general reason.' );
change_check( 'root-42' === $GLOBALS['cd_items']['ann-root2']->parents[0], 'A refused move leaves the file where it was.' );

// A Drive failure while the folders are read refuses the change; it is never taken for permission.
change_reset();
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'all_members' );
$GLOBALS['cd_fail']['sub-42'] = [ 'code' => 503, 'operations' => [ 'get' ] ];
change_as( 7 );
$unavailable = change_service()->docs_rename_file( 42, 'ann-sub', 'During an outage' );
change_check( change_refused( $unavailable, 'gdrive_unavailable' ) && 503 === ( $unavailable->get_error_data()['status'] ?? 0 ), 'A Drive failure while the folders are read refuses the change as unavailable.' );
change_check( [] === change_writes(), 'A change that cannot read its folders reaches Drive with no write.' );

// Uploads and new documents carry the uploader's private property, which then decides what she may change.
change_reset();
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'members_own' );
change_as( 7 );
$created = change_service()->docs_create_google_file( 42, 'root-42', 'My notes', 'doc' );
change_check( is_array( $created ) && [ 'iarf_uploader' => '7' ] === $GLOBALS['cd_items'][ $created['id'] ]->appProperties, 'A new document records the uploader as a private property.' );
change_check( is_array( change_service()->docs_rename_file( 42, $created['id'], 'My notes, revised' ) ), 'A member may rename the document she created under members, their own files.' );
$upload = tempnam( sys_get_temp_dir(), 'docs' );
file_put_contents( $upload, 'content' );
$uploaded = change_service()->docs_upload_file( 42, 'root-42', [ [ 'name' => 'Agenda.pdf', 'type' => 'application/pdf', 'tmp_name' => $upload ] ] );
unlink( $upload );
change_check( is_array( $uploaded['uploaded'] ?? null ) && [ 'iarf_uploader' => '7' ] === $GLOBALS['cd_items'][ $uploaded['uploaded'][0]['id'] ]->appProperties, 'An upload records the uploader as a private property.' );

// Each file is answered on its own: a transfer the server refused and a file Drive refused are named with a code, and the rest are stored.
$GLOBALS['cd_fail_create']['Broken.pdf'] = true;
$partial = tempnam( sys_get_temp_dir(), 'docs' );
file_put_contents( $partial, 'content' );
$mixed = change_service()->docs_upload_file( 42, 'root-42', [
    [ 'name' => 'Too big.pdf', 'type' => 'application/pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0 ],
    [ 'name' => 'Broken.pdf', 'type' => 'application/pdf', 'tmp_name' => $partial, 'error' => UPLOAD_ERR_OK, 'size' => 7 ],
    [ 'name' => 'Minutes.pdf', 'type' => 'application/pdf', 'tmp_name' => $partial, 'error' => UPLOAD_ERR_OK, 'size' => 7 ],
] );
unlink( $partial );
unset( $GLOBALS['cd_fail_create']['Broken.pdf'] );
change_check( is_array( $mixed ) && [ 'Minutes.pdf' ] === array_column( $mixed['uploaded'], 'name' ), 'The file that was stored is answered as uploaded, by name.' );
change_check( [ [ 'name' => 'Too big.pdf', 'code' => 'upload_too_large' ], [ 'name' => 'Broken.pdf', 'code' => 'gdrive_api' ] ] === $mixed['failed'], 'Each file that was not stored is named with the code of its reason, and the others still go through.' );

// The listing says what this person may do with each entry; the uploader is not in the response.
change_reset();
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'members_own' );
change_service()->docs_set_change_policy( 42, 'sub-42', 'all_members' );
change_as( 7 );
$listing = change_service()->docs_list_files( 42, 'root-42' );
$entries = [];
foreach ( $listing['files'] as $entry ) $entries[ $entry['id'] ] = $entry;
change_check( true === $entries['ann-root']['can_change'] && false === $entries['bob-root']['can_change'], 'The listing says a member may change her own file and not another member\'s.' );
change_check( false === $entries['sub-42']['can_change'] && 'all_members' === $entries['sub-42']['change_policy'] && 'all_members' === $entries['sub-42']['change_effective'], 'The listing gives a folder its own choice, and says the member may not change it under the folder\'s choice.' );
change_check( 'members_own' === $listing['current']['change_policy'] && 'members_own' === $listing['current']['change_effective'], 'The listing gives the current folder its own choice.' );
$deep = change_service()->docs_list_files( 42, 'deep-42' );
change_check( null === $deep['current']['change_policy'] && 'all_members' === $deep['current']['change_effective'], 'A folder without a choice of its own is listed with the choice it follows.' );
change_check( ! array_key_exists( 'uploader', $entries['ann-root'] ) && ! array_key_exists( 'can_share', $entries['sub-42'] ), 'The listing keeps the uploader out and gives no link flag to a folder.' );
change_check( false === $listing['can_administer'] && 'members' === $listing['open_to'], 'A member is told the setting and that she may not decide it.' );

change_as( 10 );
$manager = change_service()->docs_list_files( 42, 'root-42' );
$manager_entries = [];
foreach ( $manager['files'] as $entry ) $manager_entries[ $entry['id'] ] = $entry;
change_check( true === $manager_entries['bob-root']['can_change'] && true === $manager['can_administer'], 'A group administrator may change every entry and decide the settings.' );

// Shared links: a member may ask for a link where the group is open to its members, and not where links are open.
change_reset();
change_as( 7 );
$GLOBALS['cd_options'][ IARF_Group_Documents_Access::SITE_OPTION ] = 'anyone';
$anyone = change_service()->docs_list_files( 42, 'root-42' );
$anyone_entries = [];
foreach ( $anyone['files'] as $entry ) $anyone_entries[ $entry['id'] ] = $entry;
change_check( false === $anyone_entries['ann-root']['can_share'], 'Where anyone with the link may open the files, a member is not offered a link.' );
change_as( 10 );
$anyone_manager = change_service()->docs_list_files( 42, 'root-42' );
$anyone_manager_entries = [];
foreach ( $anyone_manager['files'] as $entry ) $anyone_manager_entries[ $entry['id'] ] = $entry;
change_check( true === $anyone_manager_entries['ann-root']['can_share'] && ! array_key_exists( 'can_share', $anyone_manager_entries['sub-42'] ), 'A group administrator is offered the link of a file, and no link for a folder.' );

// The Home listing of a group with two folders: members change nothing there; administrators change the folders.
change_reset();
$GLOBALS['cd_meta'][42]['iarf_gdrive_folders'] = [ [ 'id' => 'root-42', 'name' => 'Documents' ], [ 'id' => 'other-42', 'name' => 'Minutes' ] ];
change_put( 'other-42', FOLDER, [] );
change_as( 7 );
$home = change_service()->docs_list_files( 42, null );
change_check( 2 === count( $home['files'] ) && false === $home['files'][0]['can_change'] && 'admins' === $home['files'][0]['change_effective'], 'On the Home listing a member may change no folder, and each folder shows the default choice.' );

// Setting a folder's choice: administrators only, folders only, known choices only, and inherit clears it.
change_reset();
change_as( 7 );
change_check( change_refused( change_service()->docs_set_change_policy( 42, 'sub-42', 'all_members' ), 'docs_forbidden' ), 'A member may not set who may change a folder.' );
change_as( 12 );
change_check( change_refused( change_service()->docs_set_change_policy( 42, 'sub-42', 'all_members' ), 'docs_forbidden' ), 'A moderator may not set who may change a folder: group administrators choose.' );
change_as( 10 );
change_check( change_refused( change_service()->docs_set_change_policy( 42, 'ann-root', 'all_members' ), 'docs_folders_only' ), 'Only a folder takes a choice of who may change its items.' );
change_check( change_refused( change_service()->docs_set_change_policy( 42, 'sub-42', 'everyone' ), 'docs_change_invalid' ), 'An unknown choice is refused.' );
change_check( change_refused( change_service()->docs_set_change_policy( 42, 'ann-elsewhere', 'all_members' ), 'docs_object_outside_group' ), 'A folder outside the group takes no choice.' );
change_check( 'all_members' === ( change_service()->docs_set_change_policy( 42, 'sub-42', 'all_members' )['change_policy'] ?? null ), 'A group administrator sets a folder\'s choice.' );
change_check( 'all_members' === IARF_Group_Documents_Change::stored( 42 )['sub-42'], 'The choice is stored for the folder.' );
change_service()->docs_set_change_policy( 42, 'sub-42', 'inherit' );
change_check( ! array_key_exists( 'sub-42', IARF_Group_Documents_Change::stored( 42 ) ), 'Inherit removes the folder\'s own choice.' );
change_as( 6 );
change_check( 'members_own' === ( change_service()->docs_set_change_policy( 42, 'sub-42', 'members_own' )['change_policy'] ?? null ), 'A site administrator sets a folder\'s choice.' );

// Taking the public link off: managers only, for files and for folders that carry one from before; a link Drive no longer has is gone.
change_reset();
change_as( 7 );
change_check( change_refused( change_service()->docs_unshare_file( 42, 'ann-root' ), 'docs_forbidden' ), 'A member may not take a public link off a file.' );
change_as( 10 );
change_check( is_array( change_service()->docs_unshare_file( 42, 'ann-root' ) ) && [ [ 'unpermission', 'ann-root', 'anyone' ] ] === $GLOBALS['cd_writes'], 'A group administrator takes the public link off a file.' );
change_check( is_array( change_service()->docs_unshare_file( 42, 'sub-42' ) ), 'A manager may take a link off a folder that carries one from before.' );
$GLOBALS['cd_writes'] = [];
change_check( change_refused( change_service()->docs_unshare_file( 42, 'ann-elsewhere' ), 'docs_object_outside_group' ) && [] === $GLOBALS['cd_writes'], 'A manager may not take a link off a file outside the group.' );
$GLOBALS['cd_fail']['ann-deep'] = [ 'code' => 404, 'operations' => [ 'delete' ] ];
change_check( is_array( change_service()->docs_unshare_file( 42, 'ann-deep' ) ), 'A link Drive no longer has is already gone.' );
$GLOBALS['cd_fail']['ann-sub'] = [ 'code' => 503, 'operations' => [ 'delete' ] ];
$outage = change_service()->docs_unshare_file( 42, 'ann-sub' );
change_check( change_refused( $outage, 'gdrive_share_failed' ) && 503 === ( $outage->get_error_data()['status'] ?? 0 ), 'A Drive outage while a link is taken off is shown as a failure.' );

// The listing offers the link removal to managers only, and says what the group itself chose.
change_reset();
change_as( 7 );
$plain = change_service()->docs_list_files( 42, 'root-42' );
change_check( false === $plain['files'][0]['can_unshare'] && 'members' === $plain['open_to'] && '' === $plain['open_to_group'], 'A member is not offered the link removal, and the group follows the site.' );
change_as( 10 );
IARF_Group_Documents_Access::set_group_setting( 42, 'anyone' );
$managed = change_service()->docs_list_files( 42, 'root-42' );
change_check( IARF_Group_Documents_Access::site_setting() === $plain['site_open_to'] && IARF_Group_Documents_Access::site_setting() === $managed['site_open_to'], 'The group response says what the site setting is, for the questions the screen asks.' );
change_check( true === $managed['files'][0]['can_unshare'] && 'anyone' === $managed['open_to_group'] && 'anyone' === $managed['open_to'], 'A manager is offered the link removal, and sees the group\'s own choice.' );

// A person who is not a member, though a file still carries her uploader tag, changes and links nothing in the group,
// and the listing of a public group says so to her.
change_reset();
change_put( 'ex-root', DOCUMENT, [ 'root-42' ], [ 'iarf_uploader' => '9' ] );
change_as( 10 );
change_service()->docs_set_change_policy( 42, 'root-42', 'members_own' );
change_as( 9 );
change_check( change_refused( change_service()->docs_rename_file( 42, 'ex-root', 'Not a member' ), 'docs_forbidden' ), 'A former member may not rename a file she uploaded once she has left the group.' );
change_check( change_refused( change_service()->docs_share_file( 42, 'ex-root' ), 'docs_forbidden' ), 'A person who is not in the group may not ask for a file\'s link.' );
$outsider = change_service()->docs_list_files( 42, 'root-42' );
$outsider_entries = [];
foreach ( $outsider['files'] as $entry ) $outsider_entries[ $entry['id'] ] = $entry;
change_check( false === $outsider_entries['ex-root']['can_change'] && false === $outsider_entries['ex-root']['can_share'], 'The listing gives a person outside the group no change and no link.' );

echo "Group documents change policy checks passed ({$checks} assertions).\n";
