<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
const IARF_NETWORK_MEDIA_VISIBILITY_META = '_iarf_network_media_visibility';
const IARF_NETWORK_MEDIA_OBJECT_META = '_iarf_network_media_object_id';
const IARF_NETWORK_MEDIA_GROUP_META = '_iarf_network_media_group_id';

// 1 site administrator, 2 Editor, 3 member who uploaded the files, 4 another member.
$GLOBALS['media_caps'] = [
    1 => [ 'manage_options' ],
    2 => [ 'edit_others_posts', 'edit_others_pages', 'upload_files' ],
    3 => [],
    4 => [],
];
$GLOBALS['media_current_user'] = 0;
$GLOBALS['media_posts'] = [];
$GLOBALS['media_thread_members'] = [];

function user_can( $user_id, $capability, ...$arguments ): bool {
    return in_array( $capability, $GLOBALS['media_caps'][ (int) $user_id ] ?? [], true );
}
function get_current_user_id(): int { return (int) $GLOBALS['media_current_user']; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_post_type( $post_id ) { return $GLOBALS['media_posts'][ (int) $post_id ]['type'] ?? false; }
function get_post_meta( $post_id, $key, $single = false ) { return $GLOBALS['media_posts'][ (int) $post_id ]['meta'][ $key ] ?? ''; }
function get_post_field( $field, $post_id ) { return $GLOBALS['media_posts'][ (int) $post_id ]['author'] ?? 0; }
function iarf_chat_user_can_access_thread( $user_id, $thread_id ): bool {
    return in_array( (int) $user_id, $GLOBALS['media_thread_members'][ (int) $thread_id ] ?? [], true );
}
// Media access must not depend on the all-media helper, which still counts Editors.
function iarf_user_can_view_all_media( $user_id = 0 ): bool {
    throw new LogicException( 'Media access must not consult iarf_user_can_view_all_media().' );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php';

// Stand-in registry. Like the real one, a lookup reaches the database once and repeats come from memory, so the counts
// below show what a list costs. The fixtures above have no registry object, so the legacy path decides for them.
$GLOBALS['media_objects'] = [];
$GLOBALS['media_references'] = [];
final class IARF_Media_Registry {
    public static array $queries = [ 'object' => 0, 'references' => 0 ];
    private static array $objects = [];
    private static array $references = [];

    public static function get_object_by_attachment_id( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( ! array_key_exists( $attachment_id, self::$objects ) ) {
            self::$queries['object']++;
            self::$objects[ $attachment_id ] = $GLOBALS['media_objects'][ $attachment_id ] ?? null;
        }
        return self::$objects[ $attachment_id ];
    }

    /** @param int[] $object_ids */
    public static function prime_references( array $object_ids ): void {
        $missing = array_filter(
            array_unique( array_map( 'intval', $object_ids ) ),
            static fn( int $id ): bool => $id > 0 && ! array_key_exists( $id, self::$references )
        );
        if ( ! $missing ) return;
        self::$queries['references']++;
        foreach ( $missing as $id ) self::$references[ $id ] = $GLOBALS['media_references'][ $id ] ?? [];
    }

    public static function get_references( $object_id ) {
        $object_id = (int) $object_id;
        if ( ! array_key_exists( $object_id, self::$references ) ) {
            self::$queries['references']++;
            self::$references[ $object_id ] = $GLOBALS['media_references'][ $object_id ] ?? [];
        }
        return self::$references[ $object_id ];
    }
}

// The two database calls a list makes. _prime_post_caches() records its arguments; wpdb evaluates the prepared
// candidate query over the fixture posts. LIKE matches case-insensitively, as the default table collation does.
$GLOBALS['media_prime_calls'] = [];
function _prime_post_caches( $ids, $update_term_cache = true, $update_meta_cache = true ): void {
    $GLOBALS['media_prime_calls'][] = [ 'ids' => count( $ids ), 'terms' => $update_term_cache, 'meta' => $update_meta_cache ];
}

final class Media_Prepared_Query {
    public function __construct( public string $sql, public array $args ) {}
}

final class Media_Wpdb {
    public string $postmeta = 'wp_postmeta';
    public string $posts = 'wp_posts';
    public int $queries = 0;
    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
    public function prepare( string $query, ...$args ): Media_Prepared_Query { return new Media_Prepared_Query( $query, $args ); }
    public function get_col( Media_Prepared_Query $query ): array {
        $this->queries++;
        [ $type, $mark_key, $file_key ] = $query->args;
        $patterns = array_slice( $query->args, 3 );
        $ids = [];
        foreach ( $GLOBALS['media_posts'] as $id => $post ) {
            if ( ( $post['type'] ?? '' ) !== $type ) continue;
            $meta = $post['meta'] ?? [];
            $matches = array_key_exists( $mark_key, $meta );
            if ( ! $matches && array_key_exists( $file_key, $meta ) ) {
                foreach ( $patterns as $pattern ) {
                    if ( media_like( (string) $meta[ $file_key ], $pattern ) ) {
                        $matches = true;
                        break;
                    }
                }
            }
            if ( $matches ) $ids[] = (string) $id;
        }
        return $ids;
    }
}
$GLOBALS['wpdb'] = new Media_Wpdb();

function media_like( string $value, string $pattern ): bool {
    $regex = '';
    foreach ( str_split( $pattern ) as $char ) {
        $regex .= match ( $char ) {
            '%' => '.*',
            '_' => '.',
            default => preg_quote( $char, '/' ),
        };
    }
    return (bool) preg_match( '/\A' . $regex . '\z/is', $value );
}

function media_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['media_passes'] = ( $GLOBALS['media_passes'] ?? 0 ) + 1;
}

// Chat attachment: visible to the two participants only.
$GLOBALS['media_thread_members'] = [ 500 => [ 3, 4 ] ];
$chat_object = [ 'id' => 101, 'state' => 'ready', 'owner_user_id' => 0 ];
$chat_references = [ [
    'reference_type'   => 'chat_thread',
    'reference_id'     => 500,
    'reference_sub_id' => 9,
    'role'             => 'message_attachment',
    'group_id'         => 0,
    'visibility'       => 'chat_private',
] ];
media_assert( IARF_Media_Access_Policy::can_view_object( $chat_object, $chat_references, 3 ), 'a chat participant reads the chat attachment' );
media_assert( IARF_Media_Access_Policy::can_view_object( $chat_object, $chat_references, 4 ), 'the other chat participant reads the chat attachment' );
media_assert( ! IARF_Media_Access_Policy::can_view_object( $chat_object, $chat_references, 2 ), 'an Editor who is not in the chat cannot read the chat attachment' );
media_assert( ! IARF_Media_Access_Policy::can_view_object( $chat_object, $chat_references, 1 ), 'a site administrator who is not in the chat cannot read the chat attachment' );

// Administrators-only application document.
$admin_object = [ 'id' => 102, 'state' => 'ready', 'owner_user_id' => 0 ];
$admin_references = [ [ 'reference_type' => 'application', 'reference_id' => 7, 'visibility' => 'admin_private' ] ];
media_assert( ! IARF_Media_Access_Policy::can_view_object( $admin_object, $admin_references, 2 ), 'an Editor cannot read an administrators-only document' );
media_assert( ! IARF_Media_Access_Policy::can_view_object( $admin_object, $admin_references, 4 ), 'a member cannot read an administrators-only document' );
media_assert( IARF_Media_Access_Policy::can_view_object( $admin_object, $admin_references, 1 ), 'a site administrator reads an administrators-only document' );

// A member's private upload.
$upload_object = [ 'id' => 103, 'state' => 'ready', 'owner_user_id' => 3 ];
$upload_references = [ [
    'reference_type'  => 'activity_upload',
    'reference_id'    => 77,
    'visibility'      => 'user_private',
    'owner_user_id'   => 3,
] ];
media_assert( IARF_Media_Access_Policy::can_view_object( $upload_object, $upload_references, 3 ), 'the owner reads a private upload' );
media_assert( ! IARF_Media_Access_Policy::can_view_object( $upload_object, $upload_references, 2 ), 'an Editor cannot read another member\'s private upload' );
media_assert( IARF_Media_Access_Policy::can_view_object( $upload_object, $upload_references, 1 ), 'a site administrator reads a private upload' );

// The legacy attachment path used by the file route.
$GLOBALS['media_posts'] = [
    201 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'admin_private' ] ],
    202 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'user_private' ] ],
    203 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'members' ] ],
    204 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'chat_private' ] ],
];
$restricted = static function( int $attachment_id, int $viewer ): bool {
    $GLOBALS['media_current_user'] = $viewer;
    return IARF_Media_Derivative_Service::is_restricted_attachment( $attachment_id );
};
media_assert( $restricted( 201, 2 ), 'an Editor is refused an administrators-only attachment' );
media_assert( ! $restricted( 201, 1 ), 'a site administrator opens an administrators-only attachment' );
media_assert( $restricted( 202, 2 ), 'an Editor is refused another member\'s private attachment' );
media_assert( ! $restricted( 202, 3 ), 'the uploader opens their own private attachment' );
media_assert( ! $restricted( 202, 1 ), 'a site administrator opens a private attachment' );
media_assert( $restricted( 204, 2 ), 'an Editor is refused a chat attachment on the legacy path' );
media_assert( $restricted( 204, 1 ), 'a site administrator is refused a chat attachment on the legacy path' );
media_assert( ! $restricted( 204, 3 ), 'the sender opens their own chat attachment on the legacy path' );
media_assert( ! $restricted( 203, 2 ), 'an Editor still opens a members-only attachment' );
media_assert( ! $restricted( 203, 4 ), 'a member still opens a members-only attachment' );

// Lists: the REST list, the media library's query and the Media screen leave out what the viewer may not open,
// and keep the rest with the query's own paging and count. Members still see their own uploads.
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-upload-visibility.php';

function iarf_rest_is_client_request( $request ): bool {
    return (bool) $request->is_client();
}
function is_admin(): bool {
    return (bool) ( $GLOBALS['media_admin_screen'] ?? false );
}

final class Media_List_Request {
    public function __construct( private bool $client = true ) {}
    public function is_client(): bool { return $this->client; }
    public function get_route(): string { return '/wp/v2/media'; }
}

// Returns the attachments that match the query, picked as WordPress picks them: a single ID (attachment_id, then p,
// then page_id) first, then a named list (post__in). The excluded list (post__not_in) applies only when neither is set.
final class WP_Query {
    public array $posts = [];
    public function __construct( array $args = [] ) {
        $single = (int) ( $args['attachment_id'] ?? 0 );
        if ( ! $single ) $single = (int) ( $args['p'] ?? 0 );
        if ( ! $single ) $single = (int) ( $args['page_id'] ?? 0 );
        $named = array_map( 'intval', (array) ( $args['post__in'] ?? [] ) );
        $excluded = array_map( 'intval', (array) ( $args['post__not_in'] ?? [] ) );
        foreach ( $GLOBALS['media_posts'] as $id => $post ) {
            $id = (int) $id;
            if ( $single ) {
                if ( $id !== $single ) continue;
            } elseif ( $named ) {
                if ( ! in_array( $id, $named, true ) ) continue;
            } elseif ( in_array( $id, $excluded, true ) ) {
                continue;
            }
            if ( ( $post['type'] ?? '' ) !== ( $args['post_type'] ?? 'post' ) ) continue;
            if ( isset( $args['author'] ) && (int) $args['author'] !== (int) $post['author'] ) continue;
            $this->posts[] = (object) [ 'ID' => $id ];
        }
    }
}

final class Media_Screen_Query {
    public function __construct( public array $query_vars, private bool $main = true ) {}
    public function is_main_query(): bool { return $this->main; }
    public function get( string $name ) { return $this->query_vars[ $name ] ?? ( in_array( $name, [ 'post__in', 'post__not_in' ], true ) ? [] : '' ); }
    public function set( string $name, $value ): void { $this->query_vars[ $name ] = $value; }
}

// 205 is site media, 206 is a member's private upload, 207 is a members-only upload by another member.
$GLOBALS['media_posts'][205] = [ 'type' => 'attachment', 'author' => 1, 'meta' => [] ];
$GLOBALS['media_posts'][206] = [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'user_private' ] ];
$GLOBALS['media_posts'][207] = [ 'type' => 'attachment', 'author' => 4, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'members' ] ];
$visible_ids = static fn( array $args ): array => array_map( static fn( $post ) => $post->ID, ( new WP_Query( $args ) )->posts );

media_assert( method_exists( 'IARF_Member_Upload_Visibility', 'restrict_rest_list' ), 'the REST media list is not restricted' );

$GLOBALS['media_current_user'] = 2;
$editor_args = IARF_Member_Upload_Visibility::restrict_rest_list( [ 'post_type' => 'attachment', 'posts_per_page' => 2, 'paged' => 2 ], new Media_List_Request() );
media_assert( $editor_args['post__not_in'] === [ 201, 202, 204, 206 ], 'an Editor\'s REST list does not leave out the media the Editor may not open' );
media_assert( $editor_args['posts_per_page'] === 2 && $editor_args['paged'] === 2, 'the page the REST list asked for was changed' );
media_assert( $visible_ids( $editor_args ) === [ 203, 205, 207 ], 'an Editor\'s REST list shows media the Editor may not open' );

$GLOBALS['media_current_user'] = 3;
$uploader_args = IARF_Member_Upload_Visibility::restrict_rest_list( [ 'post_type' => 'attachment', 'author' => 3 ], new Media_List_Request() );
media_assert( $visible_ids( $uploader_args ) === [ 202, 203, 204, 206 ],'a member lost their own uploads from their list, or kept an admin-only file' );

$GLOBALS['media_current_user'] = 1;
$admin_args = IARF_Member_Upload_Visibility::restrict_rest_list( [ 'post_type' => 'attachment' ], new Media_List_Request() );
media_assert( [ 204 ] === ( $admin_args['post__not_in'] ?? null ), 'an administrator\'s REST list leaves out more or less than the files of other people\'s conversations' );

$GLOBALS['media_current_user'] = 2;
media_assert( ! array_key_exists( 'post__not_in', IARF_Member_Upload_Visibility::restrict_rest_list( [ 'post_type' => 'attachment' ], new Media_List_Request( false ) ) ), 'an internal dispatch lost media it asked for' );

$library_args = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', 'posts_per_page' => 40 ] );
media_assert( $visible_ids( $library_args ) === [ 203, 205, 207 ], 'the media library query shows media the Editor may not open' );

$GLOBALS['media_admin_screen'] = true;
$screen = new Media_Screen_Query( [ 'post_type' => 'attachment', 'posts_per_page' => 20, 'paged' => 1 ] );
IARF_Member_Upload_Visibility::restrict_admin_list( $screen );
media_assert( $visible_ids( $screen->query_vars ) === [ 203, 205, 207 ], 'the Media screen shows media the Editor may not open' );
$other_query = new Media_Screen_Query( [ 'post_type' => 'attachment' ], false );
IARF_Member_Upload_Visibility::restrict_admin_list( $other_query );
media_assert( ! array_key_exists( 'post__not_in', $other_query->query_vars ), 'a query that is not the main one was narrowed' );
$GLOBALS['media_admin_screen'] = false;

// A named list (post__in) loses the hidden uploads, because WordPress ignores post__not_in once post__in is set. The
// REST controller passes its include parameter as post__in. An emptied list names ID 0, which matches nothing.
$GLOBALS['media_current_user'] = 2;
$named = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', 'post__in' => [ 201, 203, 205 ] ] );
media_assert( $named['post__in'] === [ 203, 205 ], 'a named list still names an upload the Editor may not open' );
media_assert( $visible_ids( $named ) === [ 203, 205 ], 'a named list did not show the uploads the Editor may open' );
$named_hidden = IARF_Member_Upload_Visibility::restrict_rest_list( [ 'post_type' => 'attachment', 'post__in' => [ 201, 202 ] ], new Media_List_Request() );
media_assert( $named_hidden['post__in'] === [ 0 ] && $visible_ids( $named_hidden ) === [], 'a named list of uploads the Editor may not open showed them' );
media_assert( $visible_ids( IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', 'post__in' => [] ] ) ) === [ 203, 205, 207 ], 'an empty named list changed the Editor\'s list' );

// WordPress answers a single ID before the lists, so a hidden one must not be named by p, attachment_id or page_id.
foreach ( [ 'p', 'attachment_id', 'page_id' ] as $single ) {
    $single_args = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', $single => 201 ] );
    media_assert( $visible_ids( $single_args ) === [], "a hidden upload named by {$single} did not give an empty list" );
}
$single_visible = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', 'p' => 203 ] );
media_assert( $visible_ids( $single_visible ) === [ 203 ], 'a visible upload named by its ID was lost' );

// The Media screen takes these variables from the address (wp() reads public query variables from $_GET), so the rule holds there too.
$GLOBALS['media_admin_screen'] = true;
foreach ( [ 'p', 'attachment_id', 'page_id' ] as $single ) {
    $screen_single = new Media_Screen_Query( [ 'post_type' => 'attachment', $single => 201 ] );
    IARF_Member_Upload_Visibility::restrict_admin_list( $screen_single );
    media_assert( $visible_ids( $screen_single->query_vars ) === [], "the Media screen did not give an empty list for a hidden upload named by {$single}" );
}
$GLOBALS['media_admin_screen'] = false;

// Within one request a viewer's answer is worked out once: a second list asks the database for nothing.
$GLOBALS['media_current_user'] = 4;
$before = $GLOBALS['wpdb']->queries;
IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment' ] );
IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment', 'post__in' => [ 201, 203 ] ] );
media_assert( $GLOBALS['wpdb']->queries - $before === 1, 'a viewer\'s uploads were worked out more than once in one request' );

// The candidate query and the Network rule must name the same uploads. The query is wider only where the rule is
// narrower (an empty or "0" mark, a folder in another letter case), and the per-upload check rejects those.
$GLOBALS['media_posts'] += [
    301 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1' ] ],
    302 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'iarf-app-media/2026/12/a.jpg' ] ],
    303 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'iarf-activity/2026/12/b.jpg' ] ],
    304 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'uploads/2026/12/c.jpg' ] ],
    305 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'old/iarf-app-media/d.jpg' ] ],
    306 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'iarf-app-media' ] ],
    307 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [] ],
    308 => [ 'type' => 'post', 'author' => 3, 'meta' => [ '_iarf_app_media' => '1' ] ],
    309 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '' ] ],
    310 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '0' ] ],
    311 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_wp_attached_file' => 'IARF-APP-MEDIA/e.jpg' ] ],
    312 => [ 'type' => 'attachment', 'author' => 3, 'meta' => [ '_iarf_app_media' => '', '_wp_attached_file' => 'iarf-app-media/2026/12/f.jpg' ] ],
];
$all_ids = array_keys( $GLOBALS['media_posts'] );
$network_rule = array_values( array_filter( $all_ids, static fn( int $id ): bool => IARF_Media_Derivative_Service::is_network_attachment( $id ) ) );
$candidates = IARF_Media_Derivative_Service::network_attachment_ids();
sort( $candidates );
media_assert( $network_rule === [ 201, 202, 203, 204, 206, 207, 301, 302, 303, 312 ], 'the Network rule named different uploads' );
media_assert( array_values( array_intersect( $candidates, $all_ids ) ) === [ 201, 202, 203, 204, 206, 207, 301, 302, 303, 309, 310, 311, 312 ], 'the candidate query and the Network rule disagree' );
media_assert( ! $restricted( 309, 2 ) && ! $restricted( 310, 2 ) && ! $restricted( 311, 2 ), 'an upload the Network rule does not name was refused' );

// The library as on dev: 3,276 attachments, 320 of them Network uploads. Uploads 1001 to 1160 have a registry object,
// owned by user 7 and private to them; 1161 to 1320 are legacy uploads, 80 members-only and 80 private to user 7.
// Viewer 6 is a member, 5 an Editor and 7 the owner. Each viewer's answer is worked out in the same request.
$GLOBALS['media_posts'] = [];
$GLOBALS['media_objects'] = [];
$GLOBALS['media_references'] = [];
$GLOBALS['media_caps'][5] = [ 'edit_others_posts', 'edit_others_pages', 'upload_files' ];
$GLOBALS['media_caps'][6] = [];
$GLOBALS['media_caps'][7] = [];
$upload_ids = range( 1001, 1320 );
foreach ( $upload_ids as $id ) {
    if ( $id <= 1160 ) {
        $object_id = 5000 + $id;
        $GLOBALS['media_posts'][ $id ] = [ 'type' => 'attachment', 'author' => 7, 'meta' => [ '_iarf_app_media' => '1' ] ];
        $GLOBALS['media_objects'][ $id ] = [ 'id' => $object_id, 'state' => 'ready', 'owner_user_id' => 7, 'legacy_attachment_id' => $id ];
        $GLOBALS['media_references'][ $object_id ] = [ [ 'reference_type' => 'activity_upload', 'reference_id' => 900000 + $id, 'visibility' => 'user_private', 'owner_user_id' => 7 ] ];
    } else {
        $visibility = $id % 2 === 0 ? 'members' : 'user_private';
        $GLOBALS['media_posts'][ $id ] = [ 'type' => 'attachment', 'author' => 7, 'meta' => [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => $visibility ] ];
    }
}
for ( $n = 1; $n <= 2956; $n++ ) {
    $GLOBALS['media_posts'][ 2000 + $n ] = [ 'type' => 'attachment', 'author' => 1, 'meta' => [ '_wp_attached_file' => "uploads/2026/12/photo-{$n}.jpg" ] ];
}
$hidden_from_members = array_values( array_filter( $upload_ids, static fn( int $id ): bool => $id <= 1160 || $id % 2 === 1 ) );
$stats = static fn(): array => [
    'queries' => $GLOBALS['wpdb']->queries,
    'objects' => IARF_Media_Registry::$queries['object'],
    'references' => IARF_Media_Registry::$queries['references'],
    'prime' => count( $GLOBALS['media_prime_calls'] ),
];
$hidden_among_uploads = static fn( array $args ): array => array_values( array_intersect( (array) ( $args['post__not_in'] ?? [] ), $upload_ids ) );

$GLOBALS['media_current_user'] = 6;
$before = $stats();
$member_args = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment' ] );
$after = $stats();
$budget = [
    'ID query' => $after['queries'] - $before['queries'],
    'post and meta prime' => $after['prime'] - $before['prime'],
    'object lookups' => $after['objects'] - $before['objects'],
    'reference batches' => $after['references'] - $before['references'],
];
media_assert( $budget === [ 'ID query' => 1, 'post and meta prime' => 1, 'object lookups' => 320, 'reference batches' => 1 ], 'the Media list made other queries for 320 uploads: ' . json_encode( $budget ) );
$prime = end( $GLOBALS['media_prime_calls'] );
media_assert( $prime['ids'] === 320 && $prime['terms'] === false && $prime['meta'] === true, 'the upload posts and meta were not primed in one batch' );
media_assert( $hidden_among_uploads( $member_args ) === $hidden_from_members, 'a member\'s list hid the wrong uploads' );

$before = $stats();
IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment' ] );
media_assert( $stats() === $before, 'a second list for the same member asked the database again' );

$GLOBALS['media_current_user'] = 5;
$before = $stats();
$editor_args = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment' ] );
$after = $stats();
media_assert( $after['queries'] - $before['queries'] === 1 && $after['objects'] === $before['objects'] && $after['references'] === $before['references'], 'an Editor\'s list did not reuse the lookups already made in this request' );
media_assert( $hidden_among_uploads( $editor_args ) === $hidden_from_members, 'an Editor saw another member\'s private uploads in the list' );

$GLOBALS['media_current_user'] = 7;
$owner_args = IARF_Member_Upload_Visibility::restrict_library_list( [ 'post_type' => 'attachment' ] );
media_assert( $hidden_among_uploads( $owner_args ) === [], 'the owner lost their own uploads from their list' );

printf( "Query budget, 320 Network uploads among 3,276 attachments: %d ID query, %d post and meta prime (two queries in WordPress), %d object lookups, %d reference batch.\n", $budget['ID query'], $budget['post and meta prime'], $budget['object lookups'], $budget['reference batches'] );
echo 'Media Editor bypass tests passed (' . (int) $GLOBALS['media_passes'] . " assertions).\n";
