<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
    private string $code;
    private string $message;
    private array $data;
    public function __construct( string $code = '', string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function home_url( string $path = '/' ): string { return 'https://example.test' . $path; }
function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_unslash( $value ) { return $value; }
function current_time( string $type, bool $gmt = false ): string { return '2026-12-26 00:00:00'; }
function register_rest_route( string $namespace, string $route, array $handlers ): void { $GLOBALS['redirect_test_routes'][ $namespace . $route ] = $handlers; }
function rest_ensure_response( $value ) { return $value; }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-access.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
function current_user_can( string $capability ): bool { return $capability === 'manage_options' && ! empty( $GLOBALS['redirect_test_admin'] ); }
function is_super_admin( $user_id = 0 ): bool { return false; }
function get_current_user_id(): int { return (int) ( $GLOBALS['redirect_test_user_id'] ?? 0 ); }
function groups_is_user_member( int $user_id, int $group_id ): bool { return ! empty( $GLOBALS['redirect_test_member'][ $user_id . ':' . $group_id ] ); }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return false; }
function get_option( string $option, $default = false ) { return $option === 'iarf_group_page_redirects_db_version' ? '1.0.0' : $default; }
function get_posts( array $args ): array {
    $pages = $GLOBALS['redirect_test_pages'] ?? [];
    return ( $args['fields'] ?? '' ) === 'ids'
        ? array_map( static fn( $page ) => (int) $page->ID, $pages )
        : $pages;
}
function get_post_meta( int $post_id, string $key, bool $single = true ) { return $GLOBALS['redirect_test_meta'][ $post_id ][ $key ] ?? ''; }
function groups_get_group( array $args ) { return $GLOBALS['redirect_test_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function buddypress() { return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity' ] ]; }

final class RedirectAuditWpdb {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    /** @var array<string,string> */
    public array $engines = [
        'wp_iarf_group_page_redirects' => 'InnoDB',
        'wp_posts' => 'InnoDB',
        'wp_postmeta' => 'InnoDB',
    ];
    /** @var array<string,array<string,mixed>> */
    public array $redirects = [];
    public int $source_lookups = 0;
    /** Statements that inspect the table's schema (SHOW TABLES, SHOW TABLE STATUS, SHOW INDEX). */
    public int $schema_inspections = 0;
    public function esc_like( string $value ): string { return $value; }
    public function prepare( string $sql, ...$args ): string { return $sql . ' /*args:' . json_encode( $args ) . '*/'; }
    public function get_var( string $sql ) {
        if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) return 1;
        if ( str_contains( $sql, 'SHOW TABLES' ) ) {
            $this->schema_inspections++;
            return 'wp_iarf_group_page_redirects';
        }
        return null;
    }
    public function query( string $sql ) { return 1; }
    public function delete( string $table, array $where, $format = null ) { return 1; }
    public function get_row( string $sql, $output = null ) {
        if ( str_contains( $sql, 'SHOW TABLE STATUS' ) ) {
            $this->schema_inspections++;
            preg_match( '/args:(\[[^*]+\])/', $sql, $match );
            $table = isset( $match[1] ) ? (string) ( json_decode( $match[1], true )[0] ?? '' ) : '';
            return (object) [ 'Engine' => $this->engines[ $table ] ?? '' ];
        }
        if ( str_contains( $sql, 'WHERE source_path' ) ) {
            $this->source_lookups++;
            preg_match( '/args:(\[[^*]+\])/', $sql, $match );
            $source = isset( $match[1] ) ? (string) ( json_decode( $match[1], true )[0] ?? '' ) : '';
            return $this->redirects[ $source ] ?? null;
        }
        return null;
    }
    public function get_results( string $sql, $output = null ): array {
        if ( str_contains( $sql, 'SHOW INDEX' ) ) {
            $this->schema_inspections++;
            return [ (object) [ 'Key_name' => 'source_path', 'Non_unique' => 0 ] ];
        }
        if ( str_contains( $sql, 'FROM wp_posts' ) ) return [ [
            'ID' => 91,
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Historic post',
            'post_content' => 'See /network/groups/example/old-page/.',
        ] ];
        if ( str_contains( $sql, 'FROM wp_bp_activity' ) ) return [ [
            'id' => 4295,
            'item_id' => 77,
            'type' => 'activity_update',
            'content' => 'See /groups/example/old-page/.',
        ] ];
        return [];
    }
}

function redirect_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group-page redirect behavior failed: {$message}\n" );
        exit( 1 );
    }
}

function iarf_group_page_reserved_navigation_slugs(): array {
    return [ 'members', 'manage', 'events', 'activity', 'admin' ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-page-redirects.php';

IARF_Group_Page_Redirects::register_rest_routes();
$redirect_collection = $GLOBALS['redirect_test_routes']['iarf/v1/admin/redirects'];
redirect_assert( $redirect_collection[0]['permission_callback']() === false, 'redirect administration requires manage_options or network-admin authority' );
$GLOBALS['redirect_test_admin'] = true;
redirect_assert( $redirect_collection[0]['permission_callback']() === true, 'redirect administration permits manage_options' );
$GLOBALS['redirect_test_admin'] = false;

$normalized = IARF_Group_Page_Redirects::normalize_path( '/network/groups/by-laws-working-group/mandate' );
redirect_assert( $normalized === '/network/groups/by-laws-working-group/mandate/', 'paths receive one canonical leading/trailing slash form' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_path( 'https://example.test/network/groups/a/b/' ) ), 'absolute URLs are rejected' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_path( '/network/groups/a/b/?next=x' ) ), 'stored query strings are rejected' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_path( '/network/groups/a/%2e%2e/' ) ), 'encoded dot segments are rejected' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_path( '/network/groups/a/%2Fsecret/' ) ), 'encoded separators are rejected' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_path( '/network/groups/a/%252Fsecret/' ) ), 'nested encoded separators are rejected before proxy decode differences can make routes ambiguous' );
redirect_assert( IARF_Group_Page_Redirects::is_reserved_native_group_path( '/network/groups/example/members/' ), 'native group routes cannot become redirect sources' );
redirect_assert( ! IARF_Group_Page_Redirects::is_allowed_manual_source_path( '/wp-admin/' ) && ! IARF_Group_Page_Redirects::is_allowed_manual_target_path( '/wp-admin/' ), 'manual redirects cannot hijack WordPress administration paths' );

$network = IARF_Group_Page_Redirects::parse_group_page_path( '/network/groups/example/old-page/' );
$legacy = IARF_Group_Page_Redirects::parse_group_page_path( '/groups/example/old-page/' );
redirect_assert( $network['form'] === 'network' && $legacy['form'] === 'legacy', 'both Network and safe pre-Network path forms are recognized' );
redirect_assert(
    IARF_Group_Page_Redirects::build_destination_url( '/network/groups/example/new-page/', 'utm=letter&x=1' )
        === 'https://example.test/network/groups/example/new-page/?utm=letter&x=1',
    'request query strings are preserved at execution rather than stored in targets'
);

$chain = [
    [ 'source_path' => '/network/groups/example/a/', 'target_path' => '/network/groups/example/b/' ],
    [ 'source_path' => '/network/groups/example/b/', 'target_path' => '/network/groups/example/c/' ],
];
redirect_assert(
    IARF_Group_Page_Redirects::resolve_redirect_chain( '/network/groups/example/a/', $chain ) === '/network/groups/example/c/',
    'redirect chains collapse to the terminal target'
);
redirect_assert(
    is_wp_error( IARF_Group_Page_Redirects::resolve_redirect_chain( '/network/groups/example/a/', $chain, '/network/groups/example/c/' ) ),
    'indirect cycles are rejected before persistence'
);
redirect_assert(
    is_wp_error( IARF_Group_Page_Redirects::resolve_redirect_chain( '/network/groups/example/a/', [], '/network/groups/example/a/' ) ),
    'self redirects are rejected before persistence'
);

redirect_assert( IARF_Group_Page_Redirects::normalize_navigation_slug( 'start-here-mandate-and-work-plan' ) === 'start-here-mandate-and-work-plan', 'strict custom page navigation slugs are accepted' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_navigation_slug( 'Start Here' ) ), 'navigation slugs do not silently normalize unsafe editor input' );
redirect_assert( is_wp_error( IARF_Group_Page_Redirects::normalize_navigation_slug( 'members' ) ), 'reserved native slugs are rejected for custom pages' );

$public_group = (object) [ 'id' => 11, 'status' => 'public' ];
$private_group = (object) [ 'id' => 12, 'status' => 'private' ];
redirect_assert( IARF_Group_Page_Redirects::can_access_group( $public_group ), 'published public aliases retain public page access' );
redirect_assert( ! IARF_Group_Page_Redirects::can_access_group( $private_group ), 'private aliases do not disclose a route to non-members' );
$GLOBALS['redirect_test_user_id'] = 7;
$GLOBALS['redirect_test_member']['7:12'] = true;
redirect_assert( IARF_Group_Page_Redirects::can_access_group( $private_group ), 'private aliases use the same member access decision as the page API' );

$GLOBALS['redirect_test_pages'] = [ (object) [ 'ID' => 88, 'post_name' => 'current-page' ] ];
$GLOBALS['redirect_test_meta'][88] = [ '_bp_group_id' => 77, '_iarf_page_type' => 'standard' ];
$GLOBALS['redirect_test_groups'][77] = (object) [ 'id' => 77, 'slug' => 'example', 'status' => 'public' ];
redirect_assert(
    IARF_Group_Page_Redirects::find_live_canonical_group_page( '/groups/example/current-page/' )['page']->ID === 88,
    'legacy group-page sources resolve to their equivalent live Network canonical page for ownership checks'
);

$GLOBALS['wpdb'] = new RedirectAuditWpdb();
$GLOBALS['wpdb']->redirects = [
    '/network/groups/example/old-page/' => [
        'id' => 31,
        'source_path' => '/network/groups/example/old-page/',
        'target_path' => '/network/groups/example/current-page/',
    ],
    '/groups/example/old-page/' => [
        'id' => 32,
        'source_path' => '/groups/example/old-page/',
        'target_path' => '/network/groups/example/current-page/',
    ],
];
redirect_assert( IARF_Group_Page_Redirects::schema_ready( true ), 'audit fixture has an indexed InnoDB redirect registry' );
$GLOBALS['wpdb']->engines['wp_iarf_group_page_redirects'] = 'MyISAM';
redirect_assert( ! IARF_Group_Page_Redirects::schema_ready( true ), 'redirect schema readiness fails closed when the registry table is not InnoDB' );
$GLOBALS['wpdb']->engines['wp_iarf_group_page_redirects'] = 'InnoDB';
redirect_assert( IARF_Group_Page_Redirects::schema_ready( true ), 'redirect schema readiness recovers only after the InnoDB registry check passes' );
$GLOBALS['wpdb']->redirects['/groups/example/current-page/'] = [
    'id' => 41,
    'source_path' => '/groups/example/current-page/',
    'target_path' => '/network/groups/example/other-page/',
    'origin' => 'manual',
    'page_id' => 0,
];
redirect_assert(
    is_wp_error( IARF_Group_Page_Redirects::validate_canonical_navigation_slug( 77, 88, 'current-page' ) ),
    'canonical slug validation reserves both Network and equivalent legacy source forms'
);
redirect_assert(
    is_wp_error( IARF_Group_Page_Redirects::create_manual_redirect( [
        'source_path' => '/groups/example/current-page/',
        'target_path' => '/network/groups/example/other-page/',
    ] ) ),
    'manual legacy sources cannot claim a live canonical group-page equivalent'
);
unset( $GLOBALS['wpdb']->redirects['/groups/example/current-page/'] );
$audit = IARF_Group_Page_Redirects::audit_stale_post_links();
redirect_assert(
    $audit['count'] === 2
        && $audit['matches'][0]['content_type'] === 'wp_post'
        && $audit['matches'][0]['content_id'] === 91
        && $audit['matches'][1]['content_type'] === 'bp_activity'
        && $audit['matches'][1]['content_id'] === 4295
        && ! array_key_exists( 'content', $audit['matches'][1] ),
    'audit projects stale post and BuddyPress group activity links by type/id without returning content bodies'
);
$GLOBALS['wpdb']->source_lookups = 0;
IARF_Group_Page_Redirects::resolve_request_path( '/wp-admin/plugins.php' );
redirect_assert( $GLOBALS['wpdb']->source_lookups === 0, 'ordinary WordPress paths are rejected before any redirect-registry lookup' );
$GLOBALS['wpdb']->engines['wp_postmeta'] = 'MyISAM';
redirect_assert( ! IARF_Group_Page_Redirects::transactional_storage_status()['transactional_ready'], 'permalink mutation preflight fails closed when postmeta is not InnoDB' );

$redirect_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-page-redirects.php' );
$service_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php' );
redirect_assert(
    str_contains( $redirect_source, 'foreach ( self::group_page_paths( $group->slug, $slug ) as $canonical_path )' )
        && str_contains( $redirect_source, 'mutate_page_with_navigation_slug' )
        && str_contains( $redirect_source, 'clean_rolled_back_post_cache' ),
    'both canonical path forms are reserved and a failed combined route mutation clears potentially stale post/meta caches'
);
redirect_assert(
    str_contains( $service_source, 'IARF_Group_Page_Redirects::mutate_page_with_navigation_slug(' )
        && str_contains( $service_source, '$persist_page' ),
    'slug edits use the combined lock-and-transaction page mutation boundary rather than saving page content before alias reservation'
);

$GLOBALS['redirect_test_groups'][77] = (object) [ 'id' => 77, 'slug' => 'private-club', 'status' => 'private' ];
$GLOBALS['redirect_test_user_id']   = 0;
redirect_assert( ! IARF_Group_Page_Redirects::can_access_group( $GLOBALS['redirect_test_groups'][77] ), 'a signed-out visitor cannot read a private group through the page redirects' );
$GLOBALS['redirect_test_user_id'] = 5;
$GLOBALS['redirect_test_member']['5:77'] = true;
redirect_assert( IARF_Group_Page_Redirects::can_access_group( $GLOBALS['redirect_test_groups'][77] ), 'a member of a private group can read it through the page redirects' );

// A group page load reads the stored version and no table inspection, and the three hooks that ask share one lookup.
// Each new request starts with nothing kept from the last one.
foreach ( [ 'schema_ready', 'request_resolution' ] as $property ) {
    if ( property_exists( IARF_Group_Page_Redirects::class, $property ) ) {
        ( new ReflectionProperty( IARF_Group_Page_Redirects::class, $property ) )->setValue( null, null );
    }
}
$GLOBALS['wpdb']->schema_inspections = 0;
$GLOBALS['wpdb']->source_lookups = 0;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/groups/example/unknown-page/';
IARF_Group_Page_Redirects::maybe_redirect_request();
IARF_Group_Page_Redirects::maybe_redirect_request();
IARF_Group_Page_Redirects::maybe_redirect_request();
redirect_assert( 0 === $GLOBALS['wpdb']->schema_inspections, 'a group page load inspected the redirect table (' . $GLOBALS['wpdb']->schema_inspections . ' statements)' );
redirect_assert( 1 === $GLOBALS['wpdb']->source_lookups, 'the three hooks of one request read the registry ' . $GLOBALS['wpdb']->source_lookups . ' times, not once' );
// A redirect written during the request empties the answer kept for it, so the next hook reads the registry again.
IARF_Group_Page_Redirects::delete_automatic_redirects_for_page( 88, (object) [ 'post_type' => 'bp_group_page' ] );
IARF_Group_Page_Redirects::maybe_redirect_request();
redirect_assert( 2 === $GLOBALS['wpdb']->source_lookups, 'a redirect written during the request did not empty the answer kept for it' );
unset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] );

echo "Group page redirect behavior passed.\n";
