<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function groups_get_groupmeta( $group_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['gdrive_group_meta'][ (int) $group_id ][ $key ] ?? '';
}

function delete_transient( $key ) {
    unset( $key );
    return true;
}

// The actor is a group administrator: the containment rules below are what these cases test, and a manager is not
// further limited by who may change a folder's items.
function get_current_user_id(): int { return 1; }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return true; }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return false; }
function is_super_admin( $user_id = null ): bool { return false; }
// The site answers "anyone with the link", so the sharing cases below create links as they always did.
function get_option( string $name, $default = false ) { return $GLOBALS['gdrive_options'][ $name ] ?? ( 'iarf_docs_open_to' === $name ? 'anyone' : $default ); }
function add_option( string $name, $value = '', $deprecated = '', $autoload = true ): bool { $GLOBALS['gdrive_options'][ $name ] ??= $value; return true; }
function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['gdrive_options'][ $name ] = $value; return true; }
function current_user_can( string $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['gdrive_test_admin'] );
}

class Fake_Google_Client {
    public $use_batch = false;

    public function setUseBatch( $use_batch ) {
        $this->use_batch = (bool) $use_batch;
    }
}

class Fake_Drive_File {
    public $id;
    public $name;
    public $mimeType;
    public $webViewLink;
    public $thumbnailLink;
    public $modifiedTime;
    private $parents;
    public $shortcutTarget = '';

    public function __construct( $id, array $parents, $name = '', $mime = 'application/pdf' ) {
        $this->id = (string) $id;
        $this->parents = $parents;
        $this->name = $name !== '' ? (string) $name : (string) $id;
        $this->mimeType = (string) $mime;
        $this->webViewLink = 'https://drive.google.test/file/' . rawurlencode( (string) $id );
        $this->thumbnailLink = '';
        $this->modifiedTime = '2026-07-01T12:00:00Z';
    }

    public function getParents() {
        return $this->parents;
    }

    public function getMimeType() {
        return $this->mimeType;
    }

    public function getShortcutDetails() {
        return '' === $this->shortcutTarget ? null : new Fake_Drive_Shortcut_Details( $this->shortcutTarget );
    }
}

class Fake_Drive_Shortcut_Details {
    private $targetId;

    public function __construct( $targetId ) {
        $this->targetId = (string) $targetId;
    }

    public function getTargetId() {
        return $this->targetId;
    }
}

class Fake_Drive_File_List {
    private $files;
    private $next;

    public function __construct( array $files, string $next = '' ) {
        $this->files = $files;
        $this->next = $next;
    }

    public function getFiles() {
        return $this->files;
    }

    public function getNextPageToken() {
        return $this->next;
    }
}

class Fake_Drive_Request {
    public $file_id;

    public function __construct( $file_id ) {
        $this->file_id = (string) $file_id;
    }
}

class Fake_Drive_Files_Resource {
    private $client;

    public function __construct( Fake_Google_Client $client ) {
        $this->client = $client;
    }

    public function update( $file_id, $metadata, array $params = [] ) {
        $GLOBALS['gdrive_mutations'][] = [ 'method' => 'files.update', 'id' => (string) $file_id, 'values' => $metadata->values, 'params' => $params ];
        return $GLOBALS['gdrive_metadata'][ (string) $file_id ] ?? new WP_Error( 'not_found' );
    }

    public function listFiles( array $params ) {
        $GLOBALS['gdrive_list_calls'][] = $params;
        if ( isset( $GLOBALS['gdrive_candidate_pages'] ) ) {
            $page = $GLOBALS['gdrive_candidate_pages'][ (string) ( $params['pageToken'] ?? '' ) ] ?? [ [], '' ];
            return new Fake_Drive_File_List( (array) $page[0], (string) $page[1] );
        }
        return new Fake_Drive_File_List( (array) ( $GLOBALS['gdrive_candidates'] ?? [] ) );
    }

    public function get( $file_id, array $params ) {
        unset( $params );
        if ( $this->client->use_batch ) return new Fake_Drive_Request( $file_id );
        if ( array_key_exists( (string) $file_id, $GLOBALS['gdrive_throwing_ids'] ?? [] ) ) {
            throw new Exception( 'Drive answer', (int) $GLOBALS['gdrive_throwing_ids'][ (string) $file_id ] );
        }
        return $GLOBALS['gdrive_metadata'][ (string) $file_id ] ?? new WP_Error( 'not_found' );
    }
}

class Fake_Drive_Batch {
    private $requests = [];

    public function add( $request, $key = false ) {
        $this->requests[ (string) $key ] = $request;
    }

    public function execute() {
        $GLOBALS['gdrive_batch_executions'] = (int) ( $GLOBALS['gdrive_batch_executions'] ?? 0 ) + 1;
        $GLOBALS['gdrive_batch_request_count'] = (int) ( $GLOBALS['gdrive_batch_request_count'] ?? 0 )
            + count( $this->requests );
        $responses = [];
        foreach ( $this->requests as $key => $request ) {
            $failure = $GLOBALS['gdrive_batch_failures'][ $request->file_id ] ?? null;
            $responses[ 'response-' . $key ] = null !== $failure
                ? new Exception( 'Drive batch answer', (int) $failure )
                : ( $GLOBALS['gdrive_metadata'][ $request->file_id ] ?? new WP_Error( 'not_found' ) );
        }
        return $responses;
    }
}

class Fake_Drive_Permissions_Resource {
    public function create( $file_id, $permission, array $params = [] ) {
        $GLOBALS['gdrive_mutations'][] = [ 'method' => 'permissions.create', 'id' => (string) $file_id, 'values' => $permission->values, 'params' => $params ];
        return true;
    }
}

class Google_Service_Drive_DriveFile {
    public $values;

    public function __construct( array $values = [] ) {
        $this->values = $values;
    }
}

class Google_Service_Drive_Permission {
    public $values;

    public function __construct( array $values = [] ) {
        $this->values = $values;
    }
}

class Google_Service_Drive {
    public $files;

    public function __construct( Fake_Google_Client $client ) {
        $this->files = new Fake_Drive_Files_Resource( $client );
        $this->permissions = new Fake_Drive_Permissions_Resource();
    }

    public function createBatch() {
        return new Fake_Drive_Batch();
    }
}

class Free_Library_Google_Drive_API {
    private static $instance;
    private $client;

    private function __construct() {
        $this->client = new Fake_Google_Client();
    }

    public static function instance() {
        if ( ! self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    public function is_authorized() {
        return true;
    }

    public function get_client() {
        return $this->client;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/gdrive-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

function gdrive_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['gdrive_test_passes'] = $passes;
}

$GLOBALS['gdrive_candidates'] = [
    new Fake_Drive_File( 'direct-file', [ 'trustee-root' ], 'Board direct' ),
    new Fake_Drive_File( 'nested-file-one', [ 'nested-folder' ], 'Board nested one' ),
    new Fake_Drive_File( 'nested-file-two', [ 'nested-folder' ], 'Board nested two' ),
    new Fake_Drive_File( 'outside-file', [ 'outside-folder' ], 'Board outside' ),
    new Fake_Drive_File( 'unknown-file', [ 'missing-folder' ], 'Board unknown' ),
];
$GLOBALS['gdrive_metadata'] = [
    'direct-file'    => new Fake_Drive_File( 'direct-file', [ 'trustee-root' ] ),
    'nested-file-one'=> new Fake_Drive_File( 'nested-file-one', [ 'nested-folder' ] ),
    'nested-folder'  => new Fake_Drive_File( 'nested-folder', [ 'parent-folder' ] ),
    'parent-folder'  => new Fake_Drive_File( 'parent-folder', [ 'trustee-root' ] ),
    'outside-folder' => new Fake_Drive_File( 'outside-folder', [ 'outside-root' ] ),
    'outside-root'   => new Fake_Drive_File( 'outside-root', [] ),
];
$GLOBALS['gdrive_list_calls'] = [];
$GLOBALS['gdrive_batch_executions'] = 0;
$GLOBALS['gdrive_batch_request_count'] = 0;

$service = new IARF_GDrive_Service();
gdrive_assert( $service->is_active(), 'the fake Drive dependency is active' );
$results = $service->search_within_roots( 'Board', [ 'trustee-root', '../invalid' ], 10 );
gdrive_assert( ! is_wp_error( $results ), 'root-contained search completes successfully' );
gdrive_assert(
    array_column( $results, 'id' ) === [ 'direct-file', 'nested-file-one', 'nested-file-two' ],
    'only direct and nested candidates under the authorized root are returned'
);
gdrive_assert(
    count( $GLOBALS['gdrive_list_calls'] ) === 1
        && str_contains( $GLOBALS['gdrive_list_calls'][0]['q'], "name contains 'Board'" ),
    'candidate discovery performs one focused name query instead of a global folder scan'
);
gdrive_assert(
    (int) $GLOBALS['gdrive_list_calls'][0]['pageSize'] === 20,
    'candidate discovery remains proportionate to the requested result limit'
);
gdrive_assert(
    $GLOBALS['gdrive_batch_executions'] === 2,
    'nested ancestry resolves in one batch per depth'
);
gdrive_assert(
    $GLOBALS['gdrive_batch_request_count'] === 5,
    'shared ancestors are fetched once and missing metadata fails closed'
);
gdrive_assert(
    Free_Library_Google_Drive_API::instance()->get_client()->use_batch === false,
    'the shared Google client leaves batch mode after the search'
);

$calls_before_invalid = count( $GLOBALS['gdrive_list_calls'] );
gdrive_assert(
    $service->search_within_roots( 'Board', [ '../invalid' ], 10 ) === [],
    'invalid or absent roots fail closed'
);
gdrive_assert(
    count( $GLOBALS['gdrive_list_calls'] ) === $calls_before_invalid,
    'a rootless search never queries Drive'
);

$authorization_service = new IARF_GDrive_Service();
gdrive_assert(
    $authorization_service->object_is_within_roots( 'direct-file', [ 'trustee-root' ] ) === true,
    'a directly contained object is authorized'
);
gdrive_assert(
    $authorization_service->object_is_within_roots( 'nested-file-one', [ 'trustee-root' ] ) === true,
    'a deeply nested object is authorized'
);
gdrive_assert(
    $authorization_service->object_is_within_roots( 'trustee-root', [ 'trustee-root' ], true ) === true,
    'a configured root can be authorized for parent operations'
);
gdrive_assert(
    $authorization_service->object_is_within_roots( 'trustee-root', [ 'trustee-root' ], false ) === false,
    'a configured root cannot be mutated as a child object'
);
gdrive_assert(
    $authorization_service->object_is_within_roots( 'outside-file', [ 'trustee-root' ] ) === false,
    'an object below another root is rejected'
);
gdrive_assert(
    $authorization_service->object_is_within_roots( 'unknown-file', [ 'trustee-root' ] ) === false,
    'missing ancestry metadata fails closed'
);
gdrive_assert(
    is_wp_error( $authorization_service->object_is_within_roots( '../invalid', [ 'trustee-root' ] ) ),
    'an invalid Drive ID is rejected before lookup'
);


// Group scope: a group may act only on Drive objects inside its folders.
function gdrive_fake_shortcut( string $id, array $parents, string $target ): Fake_Drive_File {
    $file = new Fake_Drive_File( $id, $parents, 'Link', 'application/vnd.google-apps.shortcut' );
    $file->shortcutTarget = $target;
    return $file;
}

$GLOBALS['gdrive_group_meta'] = [ 42 => [ 'iarf_gdrive_folders' => [ [ 'id' => 'group-root', 'name' => 'Group' ] ] ], 43 => [] ];
$GLOBALS['gdrive_test_admin'] = false;
$GLOBALS['gdrive_throwing_ids'] = [];
$GLOBALS['gdrive_mutations'] = [];
$GLOBALS['gdrive_metadata'] += [
    'group-root'          => new Fake_Drive_File( 'group-root', [], 'Group root', 'application/vnd.google-apps.folder' ),
    'group-folder'        => new Fake_Drive_File( 'group-folder', [ 'group-root' ], 'Group folder', 'application/vnd.google-apps.folder' ),
    'group-file'          => new Fake_Drive_File( 'group-file', [ 'group-folder' ], 'Group minutes' ),
    'foreign-root'        => new Fake_Drive_File( 'foreign-root', [], 'Foreign root', 'application/vnd.google-apps.folder' ),
    'foreign-folder'      => new Fake_Drive_File( 'foreign-folder', [ 'foreign-root' ], 'Foreign folder', 'application/vnd.google-apps.folder' ),
    'foreign-file'        => new Fake_Drive_File( 'foreign-file', [ 'foreign-folder' ], 'Trustee minutes' ),
    'shortcut-to-foreign' => gdrive_fake_shortcut( 'shortcut-to-foreign', [ 'group-folder' ], 'foreign-file' ),
    'shortcut-from-foreign' => gdrive_fake_shortcut( 'shortcut-from-foreign', [ 'foreign-folder' ], 'group-file' ),
    'shortcut-dangling'   => gdrive_fake_shortcut( 'shortcut-dangling', [ 'group-folder' ], 'vanished-file' ),
];
$GLOBALS['gdrive_candidates'][] = new Fake_Drive_File( 'group-candidate', [ 'group-folder' ], 'Board group' );

$svc = static fn(): IARF_GDrive_Service => new IARF_GDrive_Service();
$roots = $svc()->group_root_ids( 42 );
gdrive_assert( $roots === [ 'group-root' ], 'a group\'s Drive roots are its configured folders' );
gdrive_assert( $svc()->group_root_ids( 43 ) === [], 'a group without a configured folder has no Drive roots' );

gdrive_assert( $svc()->resolve_group_object( 'group-file', 42 ) === 'group-file', 'a file inside the group folders is accepted' );
gdrive_assert( $svc()->resolve_group_object( 'group-folder', 42, true ) === 'group-folder', 'a folder inside the group folders is accepted as a parent' );
gdrive_assert( $svc()->resolve_group_object( 'group-root', 42, true ) === 'group-root', 'a configured root is accepted as a parent' );
gdrive_assert( is_wp_error( $svc()->resolve_group_object( 'group-root', 42, false ) ), 'a configured root cannot be the object of an action' );

$outside = $svc()->resolve_group_object( 'foreign-file', 42 );
$missing = $svc()->resolve_group_object( 'no-such-file', 42 );
gdrive_assert( is_wp_error( $outside ) && is_wp_error( $missing ), 'a file outside the group folders is refused' );
gdrive_assert(
    $outside->get_error_code() === $missing->get_error_code()
        && $outside->get_error_message() === $missing->get_error_message()
        && $outside->get_error_data() === $missing->get_error_data(),
    'a file outside the group folders gets the same refusal as a file that does not exist'
);
gdrive_assert( is_wp_error( $svc()->resolve_group_object( 'shortcut-to-foreign', 42 ) ), 'a shortcut inside the group cannot reach a file outside it' );
gdrive_assert( $svc()->resolve_group_object( 'shortcut-from-foreign', 42 ) === 'group-file', 'a shortcut is resolved to its target, and the target is what is checked' );
gdrive_assert( is_wp_error( $svc()->resolve_group_object( 'shortcut-dangling', 42 ) ), 'a shortcut whose target cannot be read is refused' );
gdrive_assert( is_wp_error( $svc()->resolve_group_object( '../group-file', 42 ) ), 'an invalid Drive ID is refused before lookup' );
gdrive_assert( is_wp_error( $svc()->resolve_group_object( 'group-file', 43 ) ), 'a group without a folder has no reach into Drive' );

$GLOBALS['gdrive_throwing_ids'] = [ 'group-file' => 503 ];
gdrive_assert( is_wp_error( $svc()->resolve_group_object( 'group-file', 42 ) ), 'a Drive error is refused rather than allowed' );
$GLOBALS['gdrive_throwing_ids'] = [];

$searchIds = static fn( array $results ): array => array_column( $results, 'id' );
gdrive_assert( $searchIds( $svc()->search_for_group( 'Board', 42 ) ) === [ 'group-candidate' ], 'a group member searches only inside the group folders' );
gdrive_assert( $svc()->search_for_group( 'Board', 43 ) === [], 'a group without a folder finds nothing' );

// Meeting material: an administrator may reach any object; everyone else is bound to the folders.
gdrive_assert( is_wp_error( $svc()->resolve_meeting_object( 'foreign-file', 42 ) ), 'meeting material is bound to the group folders for a member' );
$GLOBALS['gdrive_test_admin'] = true;
gdrive_assert( $svc()->resolve_meeting_object( 'foreign-file', 42 ) === 'foreign-file', 'an administrator may use any Drive object for meeting material' );
gdrive_assert( in_array( 'outside-file', $searchIds( $svc()->search_for_group( 'Board', 42 ) ), true ), 'an administrator searches the whole connected Drive for meetings' );
$GLOBALS['gdrive_test_admin'] = false;

// Group documents: a shortcut is judged by where it lies when it is changed, and by its target when it is read or shared.
$docs = ( new ReflectionClass( 'IARF_Group_Service' ) )->newInstanceWithoutConstructor();
$act = static function( callable $action ): array {
    $GLOBALS['gdrive_mutations'] = [];
    $result = $action();
    return [ $result, $GLOBALS['gdrive_mutations'] ];
};

[ $result, $calls ] = $act( static fn() => $docs->docs_delete_file( 42, 'shortcut-from-foreign' ) );
gdrive_assert( is_wp_error( $result ) && 'docs_object_outside_group' === $result->get_error_code() && [] === $calls, 'a group cannot delete a shortcut that lies outside its folders, even when it points inside' );
[ $result, $calls ] = $act( static fn() => $docs->docs_delete_file( 42, 'shortcut-to-foreign' ) );
gdrive_assert( ! is_wp_error( $result ) && [ 'shortcut-to-foreign' ] === $searchIds( $calls ), 'a group deletes its own shortcut without touching the file it points to' );

[ $result, $calls ] = $act( static fn() => $docs->docs_rename_file( 42, 'shortcut-from-foreign', 'Renamed' ) );
gdrive_assert( is_wp_error( $result ) && [] === $calls, 'a group cannot rename a shortcut that lies outside its folders' );
[ $result, $calls ] = $act( static fn() => $docs->docs_rename_file( 42, 'shortcut-to-foreign', 'Renamed' ) );
gdrive_assert( ! is_wp_error( $result ) && [ 'shortcut-to-foreign' ] === $searchIds( $calls ), 'a group renames its own shortcut, not the file it points to' );

[ $result, $calls ] = $act( static fn() => $docs->docs_move_file( 42, 'shortcut-from-foreign', 'group-folder' ) );
gdrive_assert( is_wp_error( $result ) && [] === $calls, 'a group cannot move a shortcut that lies outside its folders' );
[ $result, $calls ] = $act( static fn() => $docs->docs_move_file( 42, 'shortcut-to-foreign', 'group-folder' ) );
gdrive_assert( ! is_wp_error( $result ) && [ 'shortcut-to-foreign' ] === $searchIds( $calls ) && 'group-folder' === ( $calls[0]['params']['addParents'] ?? '' ), 'a group moves its own shortcut into its folders' );

[ $result, $calls ] = $act( static fn() => $docs->docs_share_file( 42, 'shortcut-from-foreign' ) );
gdrive_assert( ! is_wp_error( $result ) && [ 'group-file' ] === $searchIds( $calls ), 'sharing a shortcut shares its target, which lies inside the group' );
[ $result, $calls ] = $act( static fn() => $docs->docs_share_file( 42, 'shortcut-to-foreign' ) );
gdrive_assert( is_wp_error( $result ) && [] === $calls, 'sharing a shortcut to a file outside the group is refused' );

$GLOBALS['gdrive_test_admin'] = true;
[ $result, $calls ] = $act( static fn() => $docs->docs_delete_file( 42, 'foreign-file' ) );
gdrive_assert( is_wp_error( $result ) && [] === $calls, 'an administrator is held to the group folders in group documents' );
[ $result, $calls ] = $act( static fn() => $docs->docs_share_file( 42, 'foreign-file' ) );
gdrive_assert( is_wp_error( $result ) && [] === $calls, 'an administrator cannot share a file outside the group in group documents' );
$GLOBALS['gdrive_test_admin'] = false;

[ $result ] = $act( static fn() => $docs->docs_delete_file( 43, 'group-file' ) );
gdrive_assert( is_wp_error( $result ) && 'no_root' === $result->get_error_code(), 'a group without a folder cannot use group documents' );


// Drive did not answer: retryable, and it says nothing about the object. Drive reporting an object absent is a refusal.
$GLOBALS['gdrive_throwing_ids'] = [ 'group-file' => 503 ];
$unavailable = $svc()->resolve_group_object( 'group-file', 42 );
gdrive_assert(
    is_wp_error( $unavailable )
        && 'gdrive_unavailable' === $unavailable->get_error_code()
        && 503 === ( $unavailable->get_error_data()['status'] ?? 0 )
        && true === ( $unavailable->get_error_data()['retryable'] ?? false ),
    'a Drive request that failed is a retryable unavailable answer'
);
$GLOBALS['gdrive_throwing_ids'] = [ 'group-file' => 404 ];
$gone = $svc()->resolve_group_object( 'group-file', 42 );
gdrive_assert( is_wp_error( $gone ) && 'gdrive_object_unavailable' === $gone->get_error_code(), 'an object Drive reports as absent is refused like one that does not exist' );
$GLOBALS['gdrive_throwing_ids'] = [];

$GLOBALS['gdrive_batch_failures'] = [ 'group-folder' => 503 ];
$unknownAncestor = $svc()->object_is_within_roots( 'group-file', [ 'group-root' ] );
gdrive_assert( is_wp_error( $unknownAncestor ) && 'gdrive_unavailable' === $unknownAncestor->get_error_code(), 'an ancestor Drive did not answer for leaves containment unknown, not outside' );
gdrive_assert( 'gdrive_unavailable' === $svc()->resolve_group_object( 'group-file', 42 )->get_error_code(), 'a group action with an unreadable ancestor gets the retryable answer' );
$GLOBALS['gdrive_batch_failures'] = [ 'group-folder' => 404 ];
gdrive_assert( false === $svc()->object_is_within_roots( 'group-file', [ 'group-root' ] ), 'an ancestor Drive reports as absent leaves the object outside' );
gdrive_assert( 'gdrive_object_unavailable' === $svc()->resolve_group_object( 'group-file', 42 )->get_error_code(), 'an absent ancestor gives the same refusal as an outside object' );
$GLOBALS['gdrive_batch_failures'] = [ 'group-folder' => 503 ];
[ $result, $calls ] = $act( static fn() => $docs->docs_delete_file( 42, 'group-file' ) );
gdrive_assert( is_wp_error( $result ) && 'gdrive_unavailable' === $result->get_error_code() && [] === $calls, 'a group document action that Drive could not check is retryable and changes nothing' );
$GLOBALS['gdrive_batch_failures'] = [];

function _x( $text, $context, $domain = 'default' ) {
    unset( $context, $domain );
    return $text;
}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}
function get_user_meta( $user_id, $key = '', $single = false ) {
    unset( $user_id, $key, $single );
    return 'approved';
}

foreach ( [ 'class-search-query', 'class-search-access-context', 'class-search-result', 'class-search-provider', 'class-search-provider-base', 'class-search-provider-drive', 'class-search-provider-group-documents' ] as $search_class_file ) {
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/' . $search_class_file . '.php';
}

// A search over name matches reads the next Drive page while the group has nothing yet.
$paging_service = new IARF_GDrive_Service();
$GLOBALS['gdrive_list_calls'] = [];
$outside_files = [];
for ( $index = 1; $index <= 24; $index++ ) {
    $outside_files[] = new Fake_Drive_File( 'archive-' . $index, [ 'outside-root' ], 'Minutes archive ' . $index );
}
$GLOBALS['gdrive_candidate_pages'] = [
    ''         => [ $outside_files, 'page-two' ],
    'page-two' => [ [ new Fake_Drive_File( 'board-minutes', [ 'trustee-root' ], 'Board minutes' ) ], '' ],
];
$paged_results = $paging_service->search_within_roots( 'minutes', [ 'trustee-root' ], 10 );
gdrive_assert( array_column( $paged_results, 'id' ) === [ 'board-minutes' ], 'a group file beyond the first page of name matches is found' );
gdrive_assert( count( $GLOBALS['gdrive_list_calls'] ) === 2, 'the next page is read only while the group has no match yet' );
gdrive_assert( $paging_service->last_search_was_truncated() === false, 'a search that reached the end of Drive is not reported as limited' );

// Six pages of 50 outside files: the search stops after 200 candidates and says that there may be more.
$GLOBALS['gdrive_list_calls'] = [];
$bulk_pages = [];
for ( $page = 0; $page < 6; $page++ ) {
    $bulk = [];
    for ( $index = 1; $index <= 50; $index++ ) {
        $bulk[] = new Fake_Drive_File( 'bulk-' . $page . '-' . $index, [ 'outside-root' ], 'Minutes bulk ' . $page . '-' . $index );
    }
    $bulk_pages[ $page === 0 ? '' : 'bulk-' . $page ] = [ $bulk, 'bulk-' . ( $page + 1 ) ];
}
$GLOBALS['gdrive_candidate_pages'] = $bulk_pages;
gdrive_assert( $paging_service->search_within_roots( 'minutes', [ 'trustee-root' ], 10 ) === [], 'a search that reaches its candidate cap without a match returns no files' );
gdrive_assert( $paging_service->last_search_was_truncated() === true, 'a search that stops at its candidate cap reports that there may be more' );
gdrive_assert( count( $GLOBALS['gdrive_list_calls'] ) === 4, 'the candidate cap stops the reads after 200 files' );
unset( $GLOBALS['gdrive_candidate_pages'] );

// A group that never saved its Documents switch has folders, so its tab and its search agree.
$documents_context = IARF_Search_Access_Context::current();
$documents_provider = new IARF_Search_Provider_Group_Documents();
$documents_group = (object) [ 'id' => 42 ];
$GLOBALS['gdrive_group_meta'][42]['iarf_docs_enabled'] = '';
gdrive_assert(
    $documents_provider->descriptor( $documents_context, 'group', $documents_group ) !== null,
    'a group that never saved its Documents switch still offers document search'
);
$GLOBALS['gdrive_group_meta'][42]['iarf_docs_enabled'] = '0';
gdrive_assert(
    $documents_provider->descriptor( $documents_context, 'group', $documents_group ) === null,
    'a group that switched its documents off offers no document search'
);
$GLOBALS['gdrive_group_meta'][42]['iarf_docs_enabled'] = '1';
gdrive_assert(
    $documents_provider->descriptor( $documents_context, 'group', $documents_group ) !== null,
    'a group that switched its documents on offers document search'
);
unset( $GLOBALS['gdrive_group_meta'][42]['iarf_docs_enabled'] );

echo 'Drive root search tests passed (' . (int) $GLOBALS['gdrive_test_passes'] . " assertions).\n";
