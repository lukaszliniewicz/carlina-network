<?php

declare(strict_types=1);

// The audit of public links on group Documents: counts what Google holds, and takes links off only in groups open to
// their members. The real Drive service and audit run over a stand-in for WordPress and for the Google client, whose
// answers have the shape the Drive API sends. No call reaches Google.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): mixed { return $GLOBALS['au_meta'][ $group_id ][ $key ] ?? ''; }
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool { $GLOBALS['au_meta'][ $group_id ][ $key ] = $value; return true; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['au_options'][ $name ] ?? $default; }
function add_option( string $name, mixed $value, string $deprecated = '', mixed $autoload = true ): bool { $GLOBALS['au_options'][ $name ] ??= $value; return true; }
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['au_options'][ $name ] = $value; return true; }

final class Audit_Drive_Item {
    public function __construct( public string $id, public string $mimeType, public array $parents, public bool $anyone ) {}
}

final class Audit_Drive_Files {
    public function listFiles( array $options ): object {
        preg_match( "/'([^']+)' in parents/", (string) $options['q'], $match );
        $parent = $match[1] ?? '';
        if ( in_array( 'list', $GLOBALS['au_fail'][ $parent ] ?? [], true ) ) throw new Exception( 'Drive did not answer.', 503 );
        $found = [];
        foreach ( $GLOBALS['au_items'] as $item ) {
            if ( in_array( $parent, $item->parents, true ) ) $found[] = $item;
        }
        return new class( $found ) {
            public function __construct( private array $files ) {}
            public function getFiles(): array { return $this->files; }
            public function getNextPageToken(): ?string { return null; }
        };
    }
}

final class Audit_Permission {
    public function __construct( private string $type, private string $id ) {}
    public function getType(): string { return $this->type; }
    public function getId(): string { return $this->id; }
}

final class Audit_Listing {
    public function __construct( private array $permissions, private ?string $next ) {}
    public function getPermissions(): array { return $this->permissions; }
    public function getNextPageToken(): ?string { return $this->next; }
}

final class Audit_Drive_Permissions {
    public function listPermissions( string $file_id, array $options ): object {
        if ( in_array( 'permissions', $GLOBALS['au_fail'][ $file_id ] ?? [], true ) ) throw new Exception( 'Drive did not answer.', 503 );
        $item = $GLOBALS['au_items'][ $file_id ] ?? null;
        if ( null === $item ) throw new Exception( 'File not found.', 404 );
        // A file whose permissions run over several pages is read page by page, by the token Drive gives.
        if ( isset( $GLOBALS['au_pages'][ $file_id ] ) ) {
            $pages = $GLOBALS['au_pages'][ $file_id ];
            $index = (int) ( $options['pageToken'] ?? 0 );
            $items = array_map( static fn( array $p ) => new Audit_Permission( $p[0], $p[1] ), $pages[ $index ] );
            return new Audit_Listing( $items, $index + 1 < count( $pages ) ? (string) ( $index + 1 ) : null );
        }
        $permissions = [ new Audit_Permission( 'user', 'owner' ) ];
        if ( $item->anyone ) $permissions[] = new Audit_Permission( 'anyone', 'anyone' );
        return new Audit_Listing( $permissions, null );
    }

    public function delete( string $file_id, string $permission_id, array $options ): void {
        $GLOBALS['au_writes'][] = [ 'unpermission', $file_id, $permission_id ];
        $GLOBALS['au_items'][ $file_id ]->anyone = false;
    }
}

final class Audit_Drive_Client {
    public function setDefer( bool $defer ): void {}
    public function setUseBatch( bool $batch ): void {}
}

class Free_Library_Google_Drive_API {
    public static function instance(): self { return new self(); }
    public function is_authorized(): bool { return true; }
    public function get_client(): Audit_Drive_Client { return new Audit_Drive_Client(); }
}

class Google_Service_Drive {
    public Audit_Drive_Files $files;
    public Audit_Drive_Permissions $permissions;
    public function __construct( object $client ) {
        $this->files = new Audit_Drive_Files();
        $this->permissions = new Audit_Drive_Permissions();
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/gdrive-service.php';
require $plugin . 'inc/services/class-group-documents-audit.php';

const AUDIT_FOLDER = 'application/vnd.google-apps.folder';
const AUDIT_DOCUMENT = 'application/vnd.google-apps.document';
const AUDIT_SHORTCUT = 'application/vnd.google-apps.shortcut';

$checks = 0;
function audit_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents public links audit failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

/** Group 42 follows the site (members only); group 43 is open to anyone with the link. */
function audit_reset(): void {
    $GLOBALS['au_writes'] = [];
    $GLOBALS['au_fail'] = [];
    $GLOBALS['au_options'] = [ IARF_Group_Documents_Access::SITE_OPTION => 'members' ];
    $GLOBALS['au_meta'] = [
        42 => [ 'iarf_gdrive_folders' => [ [ 'id' => 'root-42', 'name' => 'Documents' ] ] ],
        43 => [ 'iarf_gdrive_folders' => [ [ 'id' => 'root-43', 'name' => 'Minutes' ] ], IARF_Group_Documents_Access::GROUP_META => 'anyone' ],
    ];
    $GLOBALS['au_items'] = [
        'root-42' => new Audit_Drive_Item( 'root-42', AUDIT_FOLDER, [], false ),
        'sub-42' => new Audit_Drive_Item( 'sub-42', AUDIT_FOLDER, [ 'root-42' ], true ),
        'doc-42' => new Audit_Drive_Item( 'doc-42', AUDIT_DOCUMENT, [ 'sub-42' ], true ),
        'doc-42b' => new Audit_Drive_Item( 'doc-42b', AUDIT_DOCUMENT, [ 'root-42' ], false ),
        'bad-42' => new Audit_Drive_Item( 'bad-42', AUDIT_DOCUMENT, [ 'root-42' ], true ),
        'shortcut-42' => new Audit_Drive_Item( 'shortcut-42', AUDIT_SHORTCUT, [ 'root-42' ], true ),
        'root-43' => new Audit_Drive_Item( 'root-43', AUDIT_FOLDER, [], true ),
        'doc-43' => new Audit_Drive_Item( 'doc-43', AUDIT_DOCUMENT, [ 'root-43' ], true ),
    ];
    // Its public link is on the second page of its permissions.
    $GLOBALS['au_items']['paged-42'] = new Audit_Drive_Item( 'paged-42', AUDIT_DOCUMENT, [ 'root-42' ], false );
    $GLOBALS['au_pages'] = [ 'paged-42' => [ [ [ 'user', 'owner' ] ], [ [ 'anyone', 'anyone' ] ] ] ];
    $GLOBALS['au_fail']['bad-42'] = [ 'permissions' ];
}

audit_reset();
$GLOBALS['au_fail']['bad-42'] = [ 'permissions' ];
$service = new IARF_GDrive_Service();

// Counting reads every item once, skips shortcuts, and removes nothing.
$counted = IARF_Group_Documents_Audit::run( $service, [ 42, 43 ], false );
audit_check( false === $counted['applied'], 'A run without --apply says it did not apply.' );
audit_check( 8 === $counted['totals']['items'] && 5 === $counted['totals']['public_links'], 'Counting finds every public link once, on every page, and skips shortcuts.' );
audit_check( 1 === $counted['totals']['failed'] && 0 === $counted['totals']['removed'], 'A link that cannot be read is counted as a failure, not as none.' );
audit_check( [] === $GLOBALS['au_writes'], 'Counting changes nothing on Drive.' );
audit_check( 6 === $counted['groups'][0]['items'] && 3 === $counted['groups'][0]['public_links'] && 2 === $counted['groups'][1]['public_links'], 'Each group is counted on its own.' );

// With --apply, links come off where the group is open to its members only, and nowhere else.
$applied = IARF_Group_Documents_Audit::run( $service, [ 42, 43 ], true );
audit_check( true === $applied['applied'] && 3 === $applied['totals']['removed'], 'With --apply the links of a members-only group come off.' );
$taken = array_column( $GLOBALS['au_writes'], 1 );
sort( $taken );
audit_check( [ 'doc-42', 'paged-42', 'sub-42' ] === $taken && [ 'anyone' ] === array_values( array_unique( array_column( $GLOBALS['au_writes'], 2 ) ) ), 'Only the public permission of each item is taken off.' );
audit_check( 0 === $applied['groups'][1]['removed'] && 2 === $applied['groups'][1]['public_links'], 'A group open to anyone with the link keeps its links, even with --apply.' );

// A folder Drive will not list is reported, and what is inside it is not claimed as checked.
audit_reset();
$GLOBALS['au_fail']['sub-42'] = [ 'list' ];
$unreadable = IARF_Group_Documents_Audit::run( $service, [ 42 ], false );
audit_check( 1 === $unreadable['totals']['folders_unreadable'] && 5 === $unreadable['totals']['items'], 'A folder that cannot be listed is reported, and its contents are not counted.' );

// A walk that stops at the folder limit says so, for the group and for the totals; a walk to its end does not.
audit_reset();
$capped = IARF_Group_Documents_Audit::run( $service, [ 42 ], false, 1 );
audit_check( true === $capped['groups'][0]['truncated'] && true === $capped['totals']['truncated'], 'A walk stopped at the folder limit is reported as truncated.' );
audit_reset();
$whole = IARF_Group_Documents_Audit::run( $service, [ 42 ], false );
audit_check( false === $whole['groups'][0]['truncated'] && false === $whole['totals']['truncated'], 'A group walked to its end is not reported as truncated.' );

// The command is loaded only under WP-CLI, which is where the loader reads it.
$loader = (string) file_get_contents( $plugin . 'inc/class-iarf-plugin-loader.php' );
audit_check( 1 === preg_match( '#if \( defined\( \'WP_CLI\' \) && WP_CLI \) \{\s*require_once \$base \. \'inc/services/class-group-documents-audit\.php\';\s*\}#', $loader ), 'The loader reads the audit command only under WP-CLI.' );

echo "Group documents public links audit checks passed ({$checks} assertions).\n";
