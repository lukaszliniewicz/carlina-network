<?php

declare(strict_types=1);

// Who may open a group's Documents: the site's answer, decided once, a group's own choice, and what a new Drive
// file takes from it. The real gdrive service and access class run over stand-ins for WordPress options, group
// meta and the Google client, and the stand-in records every permission the service asks Google for.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['open_to_options'][ $name ] ?? $default; }
function add_option( string $name, mixed $value, string $deprecated = '', mixed $autoload = true ): bool {
    if ( array_key_exists( $name, $GLOBALS['open_to_options'] ) ) return false;
    $GLOBALS['open_to_options'][ $name ] = $value;
    return true;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
    $GLOBALS['open_to_options'][ $name ] = $value;
    return true;
}
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): string {
    return $GLOBALS['open_to_groupmeta'][ $group_id ][ $key ] ?? '';
}
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool {
    $GLOBALS['open_to_groupmeta'][ $group_id ][ $key ] = (string) $value;
    return true;
}
function buddypress(): object {
    return (object) [ 'groups' => (object) [ 'table_name_groupmeta' => 'wp_bp_groups_groupmeta' ] ];
}
// The folder-presence query of the access class, answered from the stored group meta with the same filter.
$GLOBALS['wpdb'] = new class {
    public function prepare( string $query, mixed ...$args ): array { return [ $query, $args ]; }
    public function get_var( array $prepared ): int {
        [ , $args ] = $prepared;
        [ $key_a, $key_b, $empty, $empty_array, $zero ] = $args;
        $count = 0;
        foreach ( $GLOBALS['open_to_groupmeta'] as $meta ) {
            foreach ( [ $key_a, $key_b ] as $key ) {
                if ( isset( $meta[ $key ] ) && ! in_array( $meta[ $key ], [ $empty, $empty_array, $zero ], true ) ) $count++;
            }
        }
        return $count;
    }
};

class Google_Service_Drive_DriveFile { public function __construct( public array $data = [] ) {} }
class Google_Service_Drive_Permission { public function __construct( public array $data = [] ) {} }
class Google_Service_Drive_DriveFileShortcutDetails { public ?string $targetId = null; public function setTargetId( string $id ): void { $this->targetId = $id; } }

final class Open_To_Drive_Files {
    public array $created = [];
    public function create( $metadata, $options ): object {
        $id = 'new-' . ( count( $this->created ) + 1 );
        $this->created[] = [ 'id' => $id, 'data' => $metadata->data, 'options' => $options ];
        return (object) [ 'id' => $id, 'name' => $metadata->data['name'] ?? '', 'mimeType' => $metadata->data['mimeType'] ?? '', 'webViewLink' => 'https://docs.google.com/file/d/' . $id . '/view', 'iconLink' => '' ];
    }
    public function copy( string $file_id, $metadata, $options ): object {
        return $this->create( $metadata, $options );
    }
    public function get( string $file_id, array $options = [] ): object {
        return (object) [ 'id' => $file_id, 'webViewLink' => 'https://docs.google.com/file/d/' . $file_id . '/view' ];
    }
}

final class Open_To_Drive_Permissions {
    public array $granted = [];
    public function create( string $file_id, $permission, $options ): object {
        $this->granted[] = [ 'file' => $file_id, 'type' => $permission->data['type'] ?? '', 'role' => $permission->data['role'] ?? '' ];
        return (object) [ 'id' => 'permission-' . count( $this->granted ) ];
    }
}

final class Open_To_Drive_Service {
    public function __construct( public Open_To_Drive_Files $files, public Open_To_Drive_Permissions $permissions ) {}
}

$checks = 0;
function open_to_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents open-to check failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

function open_to_reset(): void {
    $GLOBALS['open_to_options'] = [];
    $GLOBALS['open_to_groupmeta'] = [];
}

function open_to_drive(): array {
    $files = new Open_To_Drive_Files();
    $permissions = new Open_To_Drive_Permissions();
    $drive = ( new ReflectionClass( IARF_GDrive_Service::class ) )->newInstanceWithoutConstructor();
    ( new ReflectionProperty( IARF_GDrive_Service::class, 'service' ) )->setValue( $drive, new Open_To_Drive_Service( $files, $permissions ) );
    return [ $drive, $files, $permissions ];
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/gdrive-service.php';

// The site's answer: decided once, from the folders that exist when it is first needed.
open_to_reset();
open_to_check( 'members' === IARF_Group_Documents_Access::site_setting(), 'A site without group folders starts with members only.' );
open_to_check( 'members' === get_option( IARF_Group_Documents_Access::SITE_OPTION ), 'The decided answer is stored.' );
$GLOBALS['open_to_groupmeta'][ 5 ]['iarf_gdrive_folders'] = serialize( [ [ 'id' => 'folder-five', 'name' => 'Documents' ] ] );
open_to_check( 'members' === IARF_Group_Documents_Access::site_setting(), 'Folders added after the decision do not move a stored answer.' );

open_to_reset();
$GLOBALS['open_to_groupmeta'][ 3 ]['iarf_gdrive_folder_id'] = 'folder-three';
open_to_check( 'anyone' === IARF_Group_Documents_Access::site_setting(), 'A site with group folders keeps anyone with the link.' );
open_to_check( 'anyone' === IARF_Group_Documents_Access::for_group( 3 ), 'A group without its own choice follows the site.' );

open_to_reset();
$GLOBALS['open_to_groupmeta'][ 4 ]['iarf_gdrive_folders'] = serialize( [] );
open_to_check( 'members' === IARF_Group_Documents_Access::site_setting(), 'An emptied folder list is no folder.' );

open_to_reset();
$GLOBALS['open_to_options'][ IARF_Group_Documents_Access::SITE_OPTION ] = 'everyone';
open_to_check( 'members' === IARF_Group_Documents_Access::site_setting(), 'An unreadable stored answer fails closed to members.' );
open_to_check( 'everyone' === get_option( IARF_Group_Documents_Access::SITE_OPTION ), 'An unreadable stored answer is not overwritten.' );

// A group's own choice wins over the site, and a blank choice follows the site again.
open_to_reset();
IARF_Group_Documents_Access::set_site_setting( 'anyone' );
open_to_check( ! IARF_Group_Documents_Access::set_site_setting( 'everyone' ), 'The site refuses an unknown setting.' );
open_to_check( 'anyone' === get_option( IARF_Group_Documents_Access::SITE_OPTION ), 'A refused site setting leaves the stored one alone.' );
open_to_check( IARF_Group_Documents_Access::set_group_setting( 6, 'members' ), 'A group may choose members.' );
open_to_check( 'members' === IARF_Group_Documents_Access::for_group( 6 ), 'A group choice beats the site.' );
open_to_check( IARF_Group_Documents_Access::set_group_setting( 6, '' ), 'A group may follow the site again.' );
open_to_check( 'anyone' === IARF_Group_Documents_Access::for_group( 6 ), 'A blank group choice follows the site.' );
open_to_check( ! IARF_Group_Documents_Access::set_group_setting( 6, 'public' ), 'A group refuses an unknown setting.' );
open_to_check( '' === groups_get_groupmeta( 6, IARF_Group_Documents_Access::GROUP_META ), 'A refused group setting is not stored.' );
$GLOBALS['open_to_groupmeta'][ 7 ][ IARF_Group_Documents_Access::GROUP_META ] = 'nobody';
open_to_check( 'anyone' === IARF_Group_Documents_Access::for_group( 7 ), 'A stored unknown group value follows the site.' );
open_to_check( ! IARF_Group_Documents_Access::grants_links( 'members' ) && IARF_Group_Documents_Access::grants_links( 'anyone' ), 'Only anyone grants links.' );

// What a new file takes. Members: the folder's access only, no link is made. Anyone: a reader link, as before.
$folder = 'folder-root';
open_to_reset();
[ $drive, $files, $permissions ] = open_to_drive();
$created = $drive->create_google_file( 'Minutes', 'application/vnd.google-apps.document', $folder );
open_to_check( 'new-1' === $created->id && [] === $permissions->granted, 'A new Doc in members mode gets no link (default).' );
$drive->create_google_file( 'Minutes', 'application/vnd.google-apps.document', $folder, 'members' );
open_to_check( [] === $permissions->granted, 'A new Doc in members mode gets no link when the setting is given.' );
$drive->create_google_file( 'Minutes', 'application/vnd.google-apps.document', $folder, 'anyone' );
open_to_check( [ [ 'file' => 'new-3', 'type' => 'anyone', 'role' => 'reader' ] ] === $permissions->granted, 'A new Doc in anyone mode gets the reader link, as before.' );

[ $drive, $files, $permissions ] = open_to_drive();
$drive->copy_file( 'source-file', 'Copy', $folder, 'members' );
open_to_check( [] === $permissions->granted, 'A copy in members mode gets no link.' );
$drive->copy_file( 'source-file', 'Copy', $folder, 'anyone' );
open_to_check( [ [ 'file' => 'new-2', 'type' => 'anyone', 'role' => 'reader' ] ] === $permissions->granted, 'A copy in anyone mode gets the reader link.' );

[ $drive, $files, $permissions ] = open_to_drive();
$drive->create_shortcut( 'Shortcut', 'target-file', $folder, 'members' );
open_to_check( [] === $permissions->granted, 'A shortcut in members mode shares neither itself nor its target.' );
$drive->create_shortcut( 'Shortcut', 'target-file', $folder, 'anyone' );
open_to_check( [ [ 'file' => 'new-2', 'type' => 'anyone', 'role' => 'reader' ], [ 'file' => 'target-file', 'type' => 'anyone', 'role' => 'reader' ] ] === $permissions->granted, 'A shortcut in anyone mode shares itself and its target, as before.' );

[ $drive, $files, $permissions ] = open_to_drive();
$upload = tempnam( sys_get_temp_dir(), 'iarf-open-to' );
file_put_contents( $upload, 'minutes' );
$uploaded = $drive->upload_file( [ 'name' => 'minutes.pdf', 'type' => 'application/pdf', 'tmp_name' => $upload ], $folder );
open_to_check( 'new-1' === $uploaded->id && [] === $permissions->granted, 'An upload in members mode, the default, gets no link.' );
$drive->upload_file( [ 'name' => 'minutes.pdf', 'type' => 'application/pdf', 'tmp_name' => $upload ], $folder, 'anyone' );
open_to_check( [ [ 'file' => 'new-2', 'type' => 'anyone', 'role' => 'reader' ] ] === $permissions->granted, 'An upload in anyone mode gets the reader link, as before.' );
unlink( $upload );

echo "Group documents open-to checks passed ({$checks} assertions).\n";
