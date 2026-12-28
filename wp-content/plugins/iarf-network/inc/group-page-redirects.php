<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Durable aliases for Network group custom-page permalinks.
 *
 * This deliberately is not an option or post-meta collection: sources are a
 * site-wide namespace, administrators must be able to repair them, and the
 * database needs to arbitrate simultaneous attempts to claim one path.
 * Schema installation is controlled by the WP-CLI command below; ordinary web
 * requests only read an already verified schema.
 */
final class IARF_Group_Page_Redirects {
    private const DB_VERSION = '1.0.0';
    private const DB_OPTION = 'iarf_group_page_redirects_db_version';
    private const ORIGIN_AUTOMATIC = 'automatic_group_page';
    private const ORIGIN_MANUAL = 'manual';
    private const MAX_PATH_LENGTH = 767;
    private const MAX_CHAIN_LENGTH = 16;

    private static $schema_ready = null;
    /** @var array{path:string,resolution:mixed}|null One request's answer, shared by the hooks that ask; see resolve_request_once(). */
    private static $request_resolution = null;
    /** @var array<string,bool> Service preflight permits the subsequent core
     * revision hook to copy standard-page metadata without taking the same
     * advisory lock recursively. */
    private static $authorized_revision_meta_restores = [];

    public static function register_hooks() {
        // `init` runs before BuddyPress turns an unknown group action into the
        // group root. The later hooks cover hosts whose stack resolves the
        // action during parse/template processing instead.
        add_action( 'init', [ __CLASS__, 'maybe_redirect_request' ], 0 );
        add_action( 'parse_request', [ __CLASS__, 'maybe_redirect_request' ], 0 );
        add_action( 'template_redirect', [ __CLASS__, 'maybe_redirect_request' ], 0 );
        add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ], 30 );
        add_action( 'deleted_post', [ __CLASS__, 'delete_automatic_redirects_for_page' ], 10, 2 );

        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iarf-group-page-redirect', 'IARF_Group_Page_Redirect_Command' );
        }
    }

    public static function table_name() {
        global $wpdb;
        return isset( $wpdb->prefix ) ? $wpdb->prefix . 'iarf_group_page_redirects' : '';
    }

    public static function db_version() {
        return self::DB_VERSION;
    }

    /**
     * Read-only readiness check. In particular, do not call dbDelta from an
     * ordinary request: a deployment must explicitly run the controlled CLI
     * migration after its database backup/preflight.
     */
    public static function schema_ready( $refresh = false ) {
        if ( ! $refresh && self::$schema_ready !== null ) return self::$schema_ready;
        global $wpdb;
        if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! function_exists( 'get_option' ) ) {
            return self::$schema_ready = false;
        }
        if ( (string) get_option( self::DB_OPTION, '' ) !== self::DB_VERSION ) {
            return self::$schema_ready = false;
        }

        $table = self::table_name();
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $exists !== $table ) return self::$schema_ready = false;

        return self::$schema_ready = self::schema_table_and_index_ready();
    }

    /**
     * What a page load checks. The stored version is written only after the full
     * inspection above has passed (install_schema, or the migration command), so a
     * page load runs no SHOW query. Writes keep schema_ready(), which inspects again.
     */
    private static function stored_version_ready() {
        return IARF_Schema_Version::is_current( self::DB_OPTION, self::DB_VERSION );
    }

    /** Explicit DDL entry point, called only by the controlled CLI migration. */
    public static function install_schema() {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) ) {
            return new WP_Error( 'group_page_redirect_schema_unavailable', __( 'The WordPress database is unavailable.', 'iarf-network' ) );
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();
        // ASCII storage is intentional. normalize_path percent-encodes every
        // segment, allowing an exact unique index over the full 767-byte path
        // even on older InnoDB installations with a 767-byte index limit.
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_path varchar(767) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            target_path varchar(767) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            origin varchar(32) NOT NULL,
            group_id bigint(20) unsigned NOT NULL DEFAULT 0,
            page_id bigint(20) unsigned NOT NULL DEFAULT 0,
            is_enabled tinyint(1) NOT NULL DEFAULT 1,
            is_permanent tinyint(1) NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY source_path (source_path),
            KEY target_path (target_path(191)),
            KEY page_origin (page_id, origin),
            KEY group_origin (group_id, origin)
        ) ENGINE=InnoDB {$charset_collate};";
        dbDelta( $sql );

        self::$schema_ready = null;
        if ( ! self::schema_table_and_index_ready() ) {
            return new WP_Error( 'group_page_redirect_schema_failed', __( 'The group-page redirect table, InnoDB engine, or unique source index was not installed.', 'iarf-network' ) );
        }
        if ( ! self::transactional_route_storage_ready() ) {
            return new WP_Error( 'group_page_redirect_transactional_storage_required', __( 'Group-page permalink changes require InnoDB for the redirect, posts, and postmeta tables.', 'iarf-network' ) );
        }
        update_option( self::DB_OPTION, self::DB_VERSION, true );
        self::$schema_ready = true;
        return true;
    }

    private static function schema_table_and_index_ready() {
        global $wpdb;
        $table = self::table_name();
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $exists !== $table ) return false;
        if ( ! self::table_is_innodb( $table ) ) return false;
        foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}" ) as $index ) {
            if ( (string) ( $index->Key_name ?? '' ) === 'source_path' && (int) ( $index->Non_unique ?? 1 ) === 0 ) return true;
        }
        return false;
    }

    /** Operational data for preflight; reads only and names no user content. */
    public static function transactional_storage_status() {
        global $wpdb;
        $redirect_table = self::table_name();
        $postmeta_table = isset( $wpdb->postmeta ) ? (string) $wpdb->postmeta : '';
        $posts_table = isset( $wpdb->posts ) ? (string) $wpdb->posts : '';
        $redirect_engine = self::table_engine( $redirect_table );
        $postmeta_engine = self::table_engine( $postmeta_table );
        $posts_engine = self::table_engine( $posts_table );
        return [
            'redirect_table' => $redirect_table,
            'redirect_engine' => $redirect_engine,
            'postmeta_table' => $postmeta_table,
            'postmeta_engine' => $postmeta_engine,
            'posts_table' => $posts_table,
            'posts_engine' => $posts_engine,
            'transactional_ready' => strtolower( $redirect_engine ) === 'innodb'
                && strtolower( $postmeta_engine ) === 'innodb'
                && strtolower( $posts_engine ) === 'innodb',
        ];
    }

    private static function transactional_route_storage_ready() {
        return ! empty( self::transactional_storage_status()['transactional_ready'] );
    }

    private static function table_is_innodb( $table ) {
        return strtolower( self::table_engine( $table ) ) === 'innodb';
    }

    private static function table_engine( $table ) {
        global $wpdb;
        if ( $table === '' || ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) return '';
        $row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ) );
        return (string) ( $row->Engine ?? '' );
    }

    public static function migration_required_error() {
        return new WP_Error(
            'group_page_redirect_migration_required',
            __( 'Group-page redirects are unavailable until `wp iarf-group-page-redirect migrate --yes` completes.', 'iarf-network' ),
            [ 'status' => 503 ]
        );
    }

    private static function transactional_storage_required_error() {
        return new WP_Error(
            'group_page_redirect_transactional_storage_required',
            __( 'Group-page permalink changes require InnoDB for the redirect, posts, and postmeta tables. Run redirect preflight before retrying.', 'iarf-network' ),
            [ 'status' => 503 ]
        );
    }

    /**
     * Normalize an absolute same-origin path. Sources and targets deliberately
     * cannot carry query strings, fragments, hosts, schemes, dot segments,
     * encoded separators, or controls. Request query strings are preserved at
     * redirect execution time, never persisted as part of the route identity.
     */
    public static function normalize_path( $value, $allow_root = false ) {
        if ( ! is_scalar( $value ) ) {
            return new WP_Error( 'invalid_redirect_path', __( 'A redirect path must be text.', 'iarf-network' ) );
        }
        $value = trim( (string) $value );
        if ( $value === '' || preg_match( '/[\\x00-\\x1F\\x7F]/', $value ) ) {
            return new WP_Error( 'invalid_redirect_path', __( 'A redirect path is required and cannot contain control characters.', 'iarf-network' ) );
        }
        if ( str_contains( $value, '?' ) || str_contains( $value, '#' ) || str_contains( $value, '\\' )
            || ! str_starts_with( $value, '/' ) || str_starts_with( $value, '//' ) ) {
            return new WP_Error( 'invalid_redirect_path', __( 'Use an absolute same-site path without a host, query string, or fragment.', 'iarf-network' ) );
        }
        $parsed = function_exists( 'wp_parse_url' ) ? wp_parse_url( $value ) : parse_url( $value );
        if ( $parsed === false || ! is_array( $parsed )
            || isset( $parsed['scheme'] ) || isset( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) || isset( $parsed['port'] )
            || isset( $parsed['query'], $parsed['fragment'] ) ) {
            return new WP_Error( 'invalid_redirect_path', __( 'Use an absolute same-site path without a host, query string, or fragment.', 'iarf-network' ) );
        }

        $trimmed = trim( $value, '/' );
        if ( $trimmed === '' ) {
            return $allow_root ? '/' : new WP_Error( 'invalid_redirect_path', __( 'The redirect source cannot be the site root.', 'iarf-network' ) );
        }
        $segments = explode( '/', $trimmed );
        $normalized = [];
        foreach ( $segments as $segment ) {
            if ( $segment === '' || preg_match( '/%(?![0-9A-Fa-f]{2})/', $segment ) ) {
                return new WP_Error( 'invalid_redirect_path', __( 'Redirect paths cannot contain empty or malformed segments.', 'iarf-network' ) );
            }
            $decoded = rawurldecode( $segment );
            // Treat nested encoding as an encoded separator/dot too. Web
            // servers and proxy layers do not all agree on decode depth, so
            // accepting %252F here would make route identity ambiguous.
            $fully_decoded = $decoded;
            for ( $pass = 0; $pass < self::MAX_PATH_LENGTH; $pass++ ) {
                $next = rawurldecode( $fully_decoded );
                if ( $next === $fully_decoded ) break;
                $fully_decoded = $next;
            }
            if ( $fully_decoded === '' || $fully_decoded === '.' || $fully_decoded === '..'
                || str_contains( $fully_decoded, '/' ) || str_contains( $fully_decoded, '\\' )
                || preg_match( '/[\\x00-\\x1F\\x7F]/', $fully_decoded ) ) {
                return new WP_Error( 'invalid_redirect_path', __( 'Redirect paths cannot contain dot or encoded separator segments.', 'iarf-network' ) );
            }
            $normalized[] = rawurlencode( $decoded );
        }
        $path = '/' . implode( '/', $normalized ) . '/';
        if ( strlen( $path ) > self::MAX_PATH_LENGTH ) {
            return new WP_Error( 'invalid_redirect_path', __( 'This redirect path is too long.', 'iarf-network' ) );
        }
        return $path;
    }

    public static function normalize_navigation_slug( $value ) {
        if ( ! is_scalar( $value ) ) {
            return new WP_Error( 'invalid_navigation_slug', __( 'The navigation slug must be text.', 'iarf-network' ) );
        }
        $slug = trim( (string) $value );
        if ( $slug === '' ) return '';
        if ( strlen( $slug ) > 80 || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
            return new WP_Error( 'invalid_navigation_slug', __( 'Use 1–80 lowercase letters, numbers, and hyphens for the navigation slug.', 'iarf-network' ) );
        }
        if ( function_exists( 'iarf_group_page_reserved_navigation_slugs' )
            && in_array( $slug, iarf_group_page_reserved_navigation_slugs(), true ) ) {
            return new WP_Error( 'reserved_navigation_slug', __( 'That navigation slug is reserved for a built-in group route.', 'iarf-network' ) );
        }
        return $slug;
    }

    /** @return array{form:string,group_slug:string,page_slug:string}|null */
    public static function parse_group_page_path( $path ) {
        $path = self::normalize_path( $path );
        if ( is_wp_error( $path ) ) return null;
        $segments = explode( '/', trim( $path, '/' ) );
        if ( count( $segments ) === 4 && $segments[0] === 'network' && $segments[1] === 'groups' ) {
            return [ 'form' => 'network', 'group_slug' => $segments[2], 'page_slug' => $segments[3] ];
        }
        if ( count( $segments ) === 3 && $segments[0] === 'groups' ) {
            return [ 'form' => 'legacy', 'group_slug' => $segments[1], 'page_slug' => $segments[2] ];
        }
        return null;
    }

    public static function is_reserved_native_group_path( $path ) {
        $parsed = self::parse_group_page_path( $path );
        return $parsed !== null && function_exists( 'iarf_group_page_reserved_navigation_slugs' )
            && in_array( $parsed['page_slug'], iarf_group_page_reserved_navigation_slugs(), true );
    }

    /** Manual repairs are intentionally limited to the Network app namespace
     * plus the legacy group form. They cannot hijack wp-admin, login, REST, or
     * arbitrary WordPress pages. */
    public static function is_allowed_manual_source_path( $path ) {
        $path = self::normalize_path( $path );
        if ( is_wp_error( $path ) ) return false;
        return str_starts_with( $path, '/network/' ) || self::parse_group_page_path( $path ) !== null;
    }

    public static function is_allowed_manual_target_path( $path ) {
        $path = self::normalize_path( $path, true );
        return ! is_wp_error( $path ) && ( $path === '/network/' || str_starts_with( $path, '/network/' ) );
    }

    /** Cheap request-time namespace guard: ordinary WordPress paths never
     * reach the redirect registry. */
    private static function is_redirect_request_namespace( $normalized_path ) {
        return str_starts_with( $normalized_path, '/network/' )
            || ( ( $parsed = self::parse_group_page_path( $normalized_path ) ) && $parsed['form'] === 'legacy' );
    }

    public static function group_page_paths( $group_slug, $page_slug ) {
        $group_slug = rawurlencode( (string) $group_slug );
        $page_slug = rawurlencode( (string) $page_slug );
        return [
            'network' => '/network/groups/' . $group_slug . '/' . $page_slug . '/',
            'legacy'  => '/groups/' . $group_slug . '/' . $page_slug . '/',
        ];
    }

    /** Resolve the same pinned flat route used by group navigation. */
    public static function current_navigation_slug( $page, $group_id ) {
        if ( ! $page || empty( $page->ID ) ) return new WP_Error( 'invalid_navigation_slug', __( 'The group page has no route.', 'iarf-network' ) );
        $group_id = (int) $group_id;
        $pages = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => [ 'publish', 'future', 'draft', 'pending', 'private', 'trash' ],
            'meta_key'         => '_bp_group_id',
            'meta_value'       => $group_id,
            'posts_per_page'   => -1,
            'suppress_filters' => true,
        ] );
        $slug = function_exists( 'iarf_group_page_navigation_slug' )
            ? iarf_group_page_navigation_slug( $page, $pages )
            : (string) ( $page->post_name ?? '' );
        return self::normalize_navigation_slug( $slug );
    }

    /** Validate a standard published restore while holding the same boundary
     * used for normal page publication. */
    public static function validate_live_canonical_restore( $page, $group, $slug ) {
        return self::mutate_page_with_navigation_slug( $page, $group, $slug, $slug, static function() { return true; } );
    }

    public static function authorize_revision_meta_restore( $post_id, $revision_id ) {
        self::$authorized_revision_meta_restores[ (int) $post_id . ':' . (int) $revision_id ] = true;
    }

    public static function revoke_revision_meta_restore( $post_id, $revision_id ) {
        unset( self::$authorized_revision_meta_restores[ (int) $post_id . ':' . (int) $revision_id ] );
    }

    public static function revision_meta_restore_is_authorized( $post_id, $revision_id ) {
        return ! empty( self::$authorized_revision_meta_restores[ (int) $post_id . ':' . (int) $revision_id ] );
    }

    /**
     * A compact pure helper used both by persistence and focused tests. It
     * detects self/indirect loops while allowing callers to collapse chains to
     * their terminal target before persisting a new route.
     */
    public static function resolve_redirect_chain( $target, array $redirects, $source = '' ) {
        $target = self::normalize_path( $target, true );
        if ( is_wp_error( $target ) ) return $target;
        $source = $source === '' ? '' : self::normalize_path( $source );
        if ( is_wp_error( $source ) ) return $source;
        $map = [];
        foreach ( $redirects as $redirect ) {
            if ( ! is_array( $redirect ) || empty( $redirect['source_path'] ) || empty( $redirect['target_path'] ) ) continue;
            $map[ (string) $redirect['source_path'] ] = (string) $redirect['target_path'];
        }
        $seen = [];
        $cursor = $target;
        for ( $i = 0; $i < self::MAX_CHAIN_LENGTH; $i++ ) {
            if ( $source !== '' && $cursor === $source ) {
                return new WP_Error( 'redirect_cycle', __( 'This redirect would create a loop.', 'iarf-network' ) );
            }
            if ( isset( $seen[ $cursor ] ) ) return new WP_Error( 'redirect_cycle', __( 'This redirect chain contains a loop.', 'iarf-network' ) );
            $seen[ $cursor ] = true;
            if ( ! isset( $map[ $cursor ] ) ) return $cursor;
            $cursor = $map[ $cursor ];
        }
        return new WP_Error( 'redirect_chain_too_long', __( 'This redirect chain is too long.', 'iarf-network' ) );
    }

    public static function build_destination_url( $target_path, $raw_query = '' ) {
        $target_path = self::normalize_path( $target_path, true );
        if ( is_wp_error( $target_path ) ) return $target_path;
        $url = home_url( $target_path );
        $raw_query = ltrim( (string) $raw_query, '?' );
        return $raw_query === '' ? $url : $url . '?' . $raw_query;
    }

    public static function maybe_redirect_request() {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) return;
        if ( ! in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), [ 'GET', 'HEAD' ], true ) ) return;
        $request_uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
        if ( $request_uri === '' ) return;
        $request_path = wp_parse_url( wp_unslash( $request_uri ), PHP_URL_PATH );
        if ( ! is_string( $request_path ) || $request_path === '' ) return;
        $resolution = self::resolve_request_once( $request_path );
        if ( ! is_array( $resolution ) ) return;

        $query = (string) wp_parse_url( wp_unslash( $request_uri ), PHP_URL_QUERY );
        $destination = self::build_destination_url( $resolution['target_path'], $query );
        if ( is_wp_error( $destination ) ) return;
        if ( empty( $resolution['public'] ) ) {
            nocache_headers();
            header( 'X-Robots-Tag: noindex, nofollow', true );
        }
        wp_safe_redirect( $destination, (int) $resolution['status'] );
        exit;
    }

    /**
     * The redirect for this request's path, read from the registry once. The init,
     * parse_request and template_redirect hooks all ask in one request. The static
     * is per request: PHP clears static properties when each request ends. A redirect
     * written during the request empties it (forget_request_resolution()).
     *
     * @return array{target_path:string,status:int,public:bool}|null
     */
    private static function resolve_request_once( $request_path ) {
        if ( self::$request_resolution !== null && self::$request_resolution['path'] === $request_path ) {
            return self::$request_resolution['resolution'];
        }

        $resolution = self::resolve_request_path( $request_path );
        // Keep /network/... intact on ordinary installs. For a WordPress home
        // installed under a subdirectory, retry the subdirectory-relative
        // path only if the literal request did not claim a redirect.
        $home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        if ( ! $resolution && $home_path !== '' && $home_path !== '/'
            && str_starts_with( $request_path . '/', rtrim( $home_path, '/' ) . '/' ) ) {
            $resolution = self::resolve_request_path( substr( $request_path, strlen( rtrim( $home_path, '/' ) ) ) );
        }
        self::$request_resolution = [ 'path' => $request_path, 'resolution' => $resolution ];
        return $resolution;
    }

    /** Every write to the registry calls this: an answer kept for this request may no longer match it. */
    private static function forget_request_resolution() {
        self::$request_resolution = null;
    }

    /** @return array{target_path:string,status:int,public:bool}|null */
    public static function resolve_request_path( $path ) {
        $source = self::normalize_path( $path );
        if ( is_wp_error( $source ) || ! self::is_redirect_request_namespace( $source )
            || self::is_reserved_native_group_path( $source ) ) return null;
        if ( ! self::stored_version_ready() ) return null;

        $records = [];
        $cursor = $source;
        $seen = [];
        for ( $i = 0; $i < self::MAX_CHAIN_LENGTH; $i++ ) {
            if ( isset( $seen[ $cursor ] ) ) return null;
            $seen[ $cursor ] = true;
            $record = self::get_redirect_by_source( $cursor );
            if ( ! $record || empty( $record['is_enabled'] ) ) break;
            $records[] = $record;
            $cursor = (string) $record['target_path'];
        }
        if ( ! $records || isset( $seen[ $cursor ] ) && count( $records ) >= self::MAX_CHAIN_LENGTH ) return null;

        $is_public = true;
        foreach ( $records as $record ) {
            $group_id = (int) ( $record['group_id'] ?? 0 );
            if ( $group_id > 0 ) {
                $group = function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
                if ( ! $group || empty( $group->id ) || ! self::can_access_group( $group ) ) return null;
                $is_public = $is_public && ( (string) ( $group->status ?? '' ) === 'public' );
            }
        }

        $target_page = self::find_live_canonical_group_page( $cursor );
        // A manually authored redirect must not turn a draft, private, or
        // trashed custom-page address into a discoverable destination.
        if ( ! $target_page && self::find_live_canonical_group_page( $cursor, false ) ) return null;
        if ( $target_page ) {
            if ( ! self::can_access_group( $target_page['group'] ) ) return null;
            $is_public = $is_public && ( (string) ( $target_page['group']->status ?? '' ) === 'public' );
        }
        foreach ( $records as $record ) {
            if ( (string) $record['origin'] !== self::ORIGIN_AUTOMATIC ) continue;
            if ( ! $target_page || (int) $record['page_id'] !== (int) $target_page['page']->ID ) return null;
        }

        $first = reset( $records );
        return [
            'target_path' => $cursor,
            'status'      => $is_public && ! empty( $first['is_permanent'] ) ? 301 : 302,
            'public'      => $is_public,
        ];
    }

    public static function can_access_group( $group ) {
        return iarf_viewer_can_access_group( $group );
    }

    /**
     * Resolve only an actually live standard group page. Drafts, trash,
     * headings, and external-link pages intentionally have no redirect target.
     */
    public static function find_live_canonical_group_page( $path, $published_only = true ) {
        $parsed = self::parse_group_page_path( $path );
        if ( ! $parsed || self::is_reserved_native_group_path( $path ) ) return null;
        // The old pre-Network address has no independently live endpoint: it
        // is an exact equivalent of the Network canonical route for ownership
        // checks. Treating both forms identically prevents a manual legacy
        // alias from hijacking a current page.
        if ( $parsed['form'] === 'legacy' ) {
            $path = '/network/groups/' . $parsed['group_slug'] . '/' . $parsed['page_slug'] . '/';
            $parsed = self::parse_group_page_path( $path );
        }
        if ( ! $parsed || $parsed['form'] !== 'network' ) return null;
        if ( ! function_exists( 'get_posts' ) || ! function_exists( 'groups_get_group' ) ) return null;
        $pages = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => $published_only ? 'publish' : [ 'publish', 'future', 'draft', 'pending', 'private', 'trash' ],
            'posts_per_page'   => -1,
            'suppress_filters' => true,
            'meta_key'         => '_bp_group_id',
        ] );
        $by_group = [];
        foreach ( (array) $pages as $page ) {
            if ( ( get_post_meta( $page->ID, '_iarf_page_type', true ) ?: 'standard' ) !== 'standard' ) continue;
            $group_id = (int) get_post_meta( $page->ID, '_bp_group_id', true );
            if ( $group_id > 0 ) $by_group[ $group_id ][] = $page;
        }
        foreach ( $by_group as $group_id => $group_pages ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            if ( ! $group || empty( $group->id ) || (string) $group->slug !== rawurldecode( $parsed['group_slug'] ) ) continue;
            foreach ( $group_pages as $page ) {
                $slug = function_exists( 'iarf_group_page_navigation_slug' )
                    ? iarf_group_page_navigation_slug( $page, $group_pages )
                    : (string) $page->post_name;
                if ( hash_equals( (string) $slug, rawurldecode( $parsed['page_slug'] ) ) ) {
                    return [ 'group' => $group, 'page' => $page, 'slug' => $slug ];
                }
            }
        }
        return null;
    }

    public static function group_for_path( $path ) {
        $parsed = self::parse_group_page_path( $path );
        if ( ! $parsed || ! function_exists( 'get_posts' ) || ! function_exists( 'groups_get_group' ) ) return null;
        // Look only at groups owning custom pages. This keeps a broad manual
        // path from becoming a group-existence oracle.
        $page_ids = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'trash' ],
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'suppress_filters' => true,
        ] );
        foreach ( (array) $page_ids as $page_id ) {
            $group_id = (int) get_post_meta( $page_id, '_bp_group_id', true );
            if ( $group_id <= 0 ) continue;
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            if ( $group && ! empty( $group->id ) && (string) $group->slug === rawurldecode( $parsed['group_slug'] ) ) return $group;
        }
        return null;
    }

    public static function validate_canonical_navigation_slug( $group_id, $page_id, $slug ) {
        $slug = self::normalize_navigation_slug( $slug );
        if ( is_wp_error( $slug ) ) return $slug;
        if ( $slug === '' ) return true;
        $group_id = (int) $group_id;
        $page_id = (int) $page_id;
        $group = function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
        if ( ! $group || empty( $group->id ) ) return new WP_Error( 'invalid_group_page', __( 'The page is not assigned to a valid group.', 'iarf-network' ) );

        $pages = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => [ 'publish', 'future', 'draft', 'pending', 'private', 'trash' ],
            'meta_key'         => '_bp_group_id',
            'meta_value'       => $group_id,
            'posts_per_page'   => -1,
            'suppress_filters' => true,
        ] );
        foreach ( (array) $pages as $candidate ) {
            if ( (int) $candidate->ID === $page_id ) continue;
            if ( ( get_post_meta( $candidate->ID, '_iarf_page_type', true ) ?: 'standard' ) !== 'standard' ) continue;
            $candidate_slug = function_exists( 'iarf_group_page_navigation_slug' )
                ? iarf_group_page_navigation_slug( $candidate, $pages )
                : (string) $candidate->post_name;
            if ( hash_equals( $slug, (string) $candidate_slug ) ) {
                return new WP_Error( 'navigation_slug_conflict', __( 'Another group page already owns that navigation slug.', 'iarf-network' ), [ 'status' => 409 ] );
            }
        }
        if ( ! self::schema_ready() ) return self::migration_required_error();
        foreach ( self::group_page_paths( $group->slug, $slug ) as $canonical_path ) {
            $existing = self::get_redirect_by_source( $canonical_path );
            if ( $existing && ( (string) $existing['origin'] !== self::ORIGIN_AUTOMATIC || (int) $existing['page_id'] !== $page_id ) ) {
                return new WP_Error( 'navigation_slug_redirect_conflict', __( 'That navigation slug is retained by an existing redirect.', 'iarf-network' ), [ 'status' => 409 ] );
            }
        }
        return true;
    }

    /** Atomically preserve old Network and pre-Network aliases on a rename. */
    public static function change_page_navigation_slug( $page, $group, $old_slug, $new_slug ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        if ( ! self::transactional_route_storage_ready() ) return self::transactional_storage_required_error();
        if ( ! $page || empty( $page->ID ) || ! $group || empty( $group->id ) ) {
            return new WP_Error( 'invalid_group_page', __( 'The page is not assigned to a valid group.', 'iarf-network' ) );
        }
        $old_slug = self::normalize_navigation_slug( $old_slug );
        $new_slug = self::normalize_navigation_slug( $new_slug );
        if ( is_wp_error( $old_slug ) || is_wp_error( $new_slug ) || $old_slug === '' || $new_slug === '' ) {
            return new WP_Error( 'invalid_navigation_slug', __( 'A valid navigation slug is required.', 'iarf-network' ) );
        }
        if ( $old_slug === $new_slug ) return true;
        return self::mutate_page_with_navigation_slug( $page, $group, $old_slug, $new_slug, static function() { return true; } );
    }

    /**
     * Keeps the editor's post/content write and its route claim in one DB
     * transaction and one group advisory lock. Manual group-route creates use
     * the same lock, so a late source collision rolls back rather than leaving
     * an error response after a saved page body.
     */
    public static function mutate_page_with_navigation_slug( $page, $group, $old_slug, $new_slug, $mutator ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        if ( ! self::transactional_route_storage_ready() ) return self::transactional_storage_required_error();
        if ( ! is_callable( $mutator ) || ! $page || empty( $page->ID ) || ! $group || empty( $group->id ) ) {
            return new WP_Error( 'invalid_group_page', __( 'The page route mutation is invalid.', 'iarf-network' ) );
        }
        $old_slug = self::normalize_navigation_slug( $old_slug );
        $new_slug = self::normalize_navigation_slug( $new_slug );
        if ( is_wp_error( $old_slug ) || is_wp_error( $new_slug ) || $old_slug === '' || $new_slug === '' ) {
            return new WP_Error( 'invalid_navigation_slug', __( 'A valid navigation slug is required.', 'iarf-network' ) );
        }
        $slug_changed = $old_slug !== $new_slug;

        return self::with_group_route_lock( (int) $group->id, function() use ( $page, $group, $old_slug, $new_slug, $slug_changed, $mutator ) {
            return self::within_transaction( function() use ( $page, $group, $old_slug, $new_slug, $slug_changed, $mutator ) {
                // Revalidate only after acquiring the same lock used by a
                // manual group-route claim; this is the no-partial-save gate.
                $validation = self::validate_canonical_navigation_slug( (int) $group->id, (int) $page->ID, $new_slug );
                if ( is_wp_error( $validation ) ) return $validation;
                $mutation = call_user_func( $mutator );
                if ( is_wp_error( $mutation ) || $mutation === false ) {
                    return is_wp_error( $mutation ) ? $mutation : new WP_Error( 'group_page_update_failed', __( 'The group page could not be saved.', 'iarf-network' ) );
                }
                return $slug_changed ? self::apply_navigation_slug_change( $page, $group, $old_slug, $new_slug ) : true;
            }, (int) $page->ID );
        } );
    }

    /** Requires the group advisory lock and an open transaction. */
    private static function apply_navigation_slug_change( $page, $group, $old_slug, $new_slug ) {
        $old_paths = self::group_page_paths( $group->slug, $old_slug );
        $new_paths = self::group_page_paths( $group->slug, $new_slug );
        $new_network_path = $new_paths['network'];

        // A page can return to one of its own historic addresses. The Network
        // form becomes canonical again, while its legacy equivalent remains a
        // safe redirect to that canonical Network form.
        foreach ( $new_paths as $form => $new_path ) {
            $claim = self::get_redirect_by_source( $new_path, true );
            if ( ! $claim ) continue;
            if ( (string) $claim['origin'] !== self::ORIGIN_AUTOMATIC || (int) $claim['page_id'] !== (int) $page->ID ) {
                return new WP_Error( 'navigation_slug_redirect_conflict', __( 'That navigation slug is retained by an existing redirect.', 'iarf-network' ), [ 'status' => 409 ] );
            }
            if ( $form === 'network' && ! self::delete_redirect_row( (int) $claim['id'] ) ) {
                return new WP_Error( 'redirect_delete_failed', __( 'The canonical route could not be released from its historic alias.', 'iarf-network' ) );
            }
        }
        foreach ( $old_paths as $source_path ) {
            $claim = self::get_redirect_by_source( $source_path, true );
            if ( $claim && ( (string) $claim['origin'] !== self::ORIGIN_AUTOMATIC || (int) $claim['page_id'] !== (int) $page->ID ) ) {
                return new WP_Error( 'redirect_source_conflict', __( 'The old page address is already claimed by another redirect.', 'iarf-network' ), [ 'status' => 409 ] );
            }
        }

        if ( false === update_post_meta( (int) $page->ID, '_iarf_navigation_slug', $new_slug )
            && (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ) !== $new_slug ) {
            return new WP_Error( 'navigation_slug_update_failed', __( 'The page navigation slug could not be saved.', 'iarf-network' ) );
        }
        global $wpdb;
        $table = self::table_name();
        $now = current_time( 'mysql', true );
        self::forget_request_resolution();
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET target_path=%s, updated_at=%s WHERE page_id=%d AND origin=%s",
            $new_network_path,
            $now,
            (int) $page->ID,
            self::ORIGIN_AUTOMATIC
        ) );
        if ( $updated === false ) return new WP_Error( 'redirect_update_failed', __( 'Existing page aliases could not be updated.', 'iarf-network' ) );
        foreach ( $old_paths as $source_path ) {
            // Renaming repeatedly retains a single flattened alias per
            // historic source. The bulk update above has already pointed a
            // page-owned alias at the newly canonical route.
            if ( self::get_redirect_by_source( $source_path, true ) ) continue;
            $inserted = self::insert_redirect( [
                'source_path'  => $source_path,
                'target_path'  => $new_network_path,
                'origin'       => self::ORIGIN_AUTOMATIC,
                'group_id'     => (int) $group->id,
                'page_id'      => (int) $page->ID,
                'is_enabled'   => 1,
                'is_permanent' => 1,
                'created_by'   => get_current_user_id(),
            ] );
            if ( is_wp_error( $inserted ) ) return $inserted;
        }
        return true;
    }

    /** Atomically claim an explicit canonical route for a newly created page. */
    public static function claim_initial_page_navigation_slug( $page, $group, $slug ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        if ( ! self::transactional_route_storage_ready() ) return self::transactional_storage_required_error();
        if ( ! $page || empty( $page->ID ) || ! $group || empty( $group->id ) ) {
            return new WP_Error( 'invalid_group_page', __( 'The page is not assigned to a valid group.', 'iarf-network' ) );
        }
        return self::with_group_route_lock( (int) $group->id, function() use ( $page, $group, $slug ) {
            return self::within_transaction( function() use ( $page, $group, $slug ) {
                $validation = self::validate_canonical_navigation_slug( (int) $group->id, (int) $page->ID, $slug );
                if ( is_wp_error( $validation ) ) return $validation;
                if ( false === update_post_meta( (int) $page->ID, '_iarf_navigation_slug', $slug )
                    && (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ) !== (string) $slug ) {
                    return new WP_Error( 'navigation_slug_update_failed', __( 'The page navigation slug could not be saved.', 'iarf-network' ) );
                }
                return true;
            }, (int) $page->ID );
        } );
    }

    public static function list_redirects( $search = '' ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        global $wpdb;
        $table = self::table_name();
        $search = trim( (string) $search );
        $sql = "SELECT * FROM {$table}";
        if ( $search !== '' ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $sql .= $wpdb->prepare( ' WHERE source_path LIKE %s OR target_path LIKE %s OR origin LIKE %s', $like, $like, $like );
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT 500';
        return array_map( [ __CLASS__, 'public_record' ], (array) $wpdb->get_results( $sql, ARRAY_A ) );
    }

    public static function create_manual_redirect( $params ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        $params = is_array( $params ) ? $params : [];
        $source = self::normalize_path( $params['source_path'] ?? '' );
        $target = self::normalize_path( $params['target_path'] ?? '', true );
        if ( is_wp_error( $source ) ) return $source;
        if ( is_wp_error( $target ) ) return $target;
        if ( ! self::is_allowed_manual_source_path( $source ) || ! self::is_allowed_manual_target_path( $target ) ) {
            return new WP_Error( 'redirect_path_out_of_scope', __( 'Manual redirects must start and end inside Network paths; legacy /groups/{group}/{page}/ sources are also supported.', 'iarf-network' ) );
        }
        if ( self::is_reserved_native_group_path( $source ) ) {
            return new WP_Error( 'reserved_redirect_source', __( 'Built-in group routes cannot be used as redirect sources.', 'iarf-network' ) );
        }
        if ( $source === $target ) return new WP_Error( 'redirect_self_reference', __( 'A redirect cannot point to itself.', 'iarf-network' ) );
        $group = self::group_for_path( $source );
        $permanent = isset( $params['is_permanent'] ) ? (bool) $params['is_permanent'] : false;
        $create = function() use ( $source, $target, $group, $permanent ) {
            return self::within_transaction( function() use ( $source, $target, $group, $permanent ) {
                // This runs under the same lock as a page slug change. A
                // legacy source is translated by the lookup below, so both
                // equivalent forms are protected from a late manual claim.
                if ( self::find_live_canonical_group_page( $source ) ) {
                    return new WP_Error( 'redirect_canonical_conflict', __( 'A live custom group page already owns that source path.', 'iarf-network' ), [ 'status' => 409 ] );
                }
                if ( self::get_redirect_by_source( $source, true ) ) {
                    return new WP_Error( 'redirect_source_conflict', __( 'That redirect source is already in use.', 'iarf-network' ), [ 'status' => 409 ] );
                }
                $resolved_target = self::resolve_chain_from_database( $target, $source, true );
                if ( is_wp_error( $resolved_target ) ) return $resolved_target;
                $inserted = self::insert_redirect( [
                    'source_path'  => $source,
                    'target_path'  => $resolved_target,
                    'origin'       => self::ORIGIN_MANUAL,
                    'group_id'     => $group ? (int) $group->id : 0,
                    'page_id'      => 0,
                    'is_enabled'   => 1,
                    'is_permanent' => $permanent ? 1 : 0,
                    'created_by'   => get_current_user_id(),
                ] );
                return is_wp_error( $inserted ) ? $inserted : self::public_record( $inserted );
            } );
        };
        return $group ? self::with_group_route_lock( (int) $group->id, $create ) : $create();
    }

    public static function update_manual_redirect( $id, $params ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        $id = (int) $id;
        $params = is_array( $params ) ? $params : [];
        return self::within_transaction( function() use ( $id, $params ) {
            $record = self::get_redirect_by_id( $id, true );
            if ( ! $record ) return new WP_Error( 'redirect_not_found', __( 'Redirect not found.', 'iarf-network' ), [ 'status' => 404 ] );
            if ( (string) $record['origin'] !== self::ORIGIN_MANUAL ) {
                return new WP_Error( 'automatic_redirect_locked', __( 'Automatic custom-page aliases are managed by permalink changes and cannot be edited here.', 'iarf-network' ), [ 'status' => 409 ] );
            }
            $target = array_key_exists( 'target_path', $params )
                ? self::normalize_path( $params['target_path'], true )
                : (string) $record['target_path'];
            if ( is_wp_error( $target ) ) return $target;
            if ( ! self::is_allowed_manual_target_path( $target ) ) {
                return new WP_Error( 'redirect_path_out_of_scope', __( 'Manual redirect targets must remain inside Network paths.', 'iarf-network' ) );
            }
            if ( $target === (string) $record['source_path'] ) return new WP_Error( 'redirect_self_reference', __( 'A redirect cannot point to itself.', 'iarf-network' ) );
            $target = self::resolve_chain_from_database( $target, (string) $record['source_path'], true );
            if ( is_wp_error( $target ) ) return $target;
            $enabled = array_key_exists( 'is_enabled', $params ) ? ! empty( $params['is_enabled'] ) : ! empty( $record['is_enabled'] );
            $permanent = array_key_exists( 'is_permanent', $params ) ? ! empty( $params['is_permanent'] ) : ! empty( $record['is_permanent'] );
            global $wpdb;
            $table = self::table_name();
            self::forget_request_resolution();
            $changed = $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET target_path=%s, is_enabled=%d, is_permanent=%d, updated_at=%s WHERE id=%d",
                $target, $enabled ? 1 : 0, $permanent ? 1 : 0, current_time( 'mysql', true ), $id
            ) );
            if ( $changed === false ) return new WP_Error( 'redirect_update_failed', __( 'The redirect could not be updated.', 'iarf-network' ) );
            return self::public_record( self::get_redirect_by_id( $id ) );
        } );
    }

    public static function delete_manual_redirect( $id ) {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        $id = (int) $id;
        return self::within_transaction( function() use ( $id ) {
            $record = self::get_redirect_by_id( $id, true );
            if ( ! $record ) return new WP_Error( 'redirect_not_found', __( 'Redirect not found.', 'iarf-network' ), [ 'status' => 404 ] );
            if ( (string) $record['origin'] !== self::ORIGIN_MANUAL ) {
                return new WP_Error( 'automatic_redirect_locked', __( 'Automatic custom-page aliases are retained with the page and cannot be deleted here.', 'iarf-network' ), [ 'status' => 409 ] );
            }
            if ( ! self::delete_redirect_row( $id ) ) return new WP_Error( 'redirect_delete_failed', __( 'The redirect could not be deleted.', 'iarf-network' ) );
            return [ 'success' => true ];
        } );
    }

    /**
     * A trashed page keeps its aliases so restore remains safe. Once WordPress
     * permanently deletes the page, however, its automatic aliases have no
     * possible live destination and must release their route claims. Manual
     * redirects remain administrator-owned records and are never removed here.
     */
    public static function delete_automatic_redirects_for_page( $post_id, $post = null ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || ! self::schema_ready() ) return;
        if ( ! $post && function_exists( 'get_post' ) ) $post = get_post( $post_id );
        if ( ! $post || (string) ( $post->post_type ?? '' ) !== 'bp_group_page' ) return;

        self::forget_request_resolution();
        global $wpdb;
        $wpdb->delete(
            self::table_name(),
            [ 'page_id' => $post_id, 'origin' => self::ORIGIN_AUTOMATIC ],
            [ '%d', '%s' ]
        );
    }

    public static function audit_stale_post_links() {
        if ( ! self::schema_ready() ) return self::migration_required_error();
        global $wpdb;
        $posts = $wpdb->posts;
        $rows = $wpdb->get_results(
            "SELECT ID, post_type, post_status, post_title, post_content FROM {$posts}
             WHERE post_status NOT IN ('trash', 'auto-draft', 'inherit')
               AND (post_content LIKE '%/groups/%' OR post_content LIKE '%/network/groups/%')
             ORDER BY ID ASC",
            ARRAY_A
        );
        $matches = [];
        foreach ( (array) $rows as $row ) {
            self::append_audit_matches( (string) $row['post_content'], [
                'content_type'   => 'wp_post',
                'content_id'     => (int) $row['ID'],
                'content_status' => (string) $row['post_status'],
                'content_label'  => (string) $row['post_title'],
                'post_type'      => (string) $row['post_type'],
            ], $matches );
        }

        // Stale links also stand in BuddyPress activity, not only in
        // wp_posts. Scan group activity only; the response
        // exposes a type/id projection, never activity content or action text.
        $activity_table = self::group_activity_table_name();
        if ( $activity_table !== '' ) {
            $activity_rows = $wpdb->get_results(
                "SELECT id, item_id, type, content FROM {$activity_table}
                 WHERE component = 'groups' AND is_spam = 0
                   AND (content LIKE '%/groups/%' OR content LIKE '%/network/groups/%')
                 ORDER BY id ASC",
                ARRAY_A
            );
            foreach ( (array) $activity_rows as $row ) {
                self::append_audit_matches( (string) $row['content'], [
                    'content_type'   => 'bp_activity',
                    'content_id'     => (int) $row['id'],
                    'content_status' => (string) $row['type'],
                    'content_label'  => 'Group activity #' . (int) $row['id'],
                    'group_id'        => (int) $row['item_id'],
                ], $matches );
            }
        }
        return [ 'count' => count( $matches ), 'matches' => $matches ];
    }

    /** @param array<string,mixed> $projection @param array<int,array<string,mixed>> $matches */
    private static function append_audit_matches( $content, array $projection, array &$matches ) {
        if ( ! preg_match_all( '~/(?:network/)?groups/[^/?#\\s"\']+/[^/?#\\s"\']+/?~i', (string) $content, $found ) ) return;
        foreach ( array_unique( $found[0] ) as $candidate ) {
            $path = self::normalize_path( $candidate );
            if ( is_wp_error( $path ) ) continue;
            $redirect = self::get_redirect_by_source( $path );
            if ( ! $redirect ) continue;
            $matches[] = array_merge( $projection, [
                'source_path' => $path,
                'target_path' => (string) $redirect['target_path'],
                'redirect_id' => (int) $redirect['id'],
            ] );
        }
    }

    private static function group_activity_table_name() {
        if ( ! function_exists( 'buddypress' ) ) return '';
        $bp = buddypress();
        $table = (string) ( $bp->activity->table_name ?? '' );
        // Identifiers cannot be prepared. BuddyPress supplies this value, but
        // still reject anything that is not a normal WP table identifier.
        return preg_match( '/^[A-Za-z0-9_]+$/', $table ) ? $table : '';
    }

    public static function register_rest_routes() {
        $permission = static function() { return current_user_can( 'manage_options' ) || is_super_admin(); };
        register_rest_route( 'iarf/v1', '/admin/redirects', [
            [
                'methods' => 'GET',
                'callback' => static function( $request ) { return rest_ensure_response( self::list_redirects( (string) $request->get_param( 'search' ) ) ); },
                'permission_callback' => $permission,
                'args' => [ 'search' => [ 'type' => 'string', 'maxLength' => 767 ] ],
            ],
            [
                'methods' => 'POST',
                'callback' => static function( $request ) { return rest_ensure_response( self::create_manual_redirect( $request->get_json_params() ) ); },
                'permission_callback' => $permission,
                'args' => self::manual_redirect_args( true ),
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/redirects/(?P<id>\\d+)', [
            [
                'methods' => 'POST',
                'callback' => static function( $request ) { return rest_ensure_response( self::update_manual_redirect( (int) $request['id'], $request->get_json_params() ) ); },
                'permission_callback' => $permission,
                'args' => self::manual_redirect_args( false ),
            ],
            [
                'methods' => 'DELETE',
                'callback' => static function( $request ) { return rest_ensure_response( self::delete_manual_redirect( (int) $request['id'] ) ); },
                'permission_callback' => $permission,
            ],
        ] );
        register_rest_route( 'iarf/v1', '/admin/redirects/audit', [
            'methods' => 'GET',
            'callback' => static function() { return rest_ensure_response( self::audit_stale_post_links() ); },
            'permission_callback' => $permission,
        ] );
    }

    private static function manual_redirect_args( $creating ) {
        $args = [
            'target_path' => [ 'type' => 'string', 'maxLength' => self::MAX_PATH_LENGTH, 'required' => $creating ],
            'is_enabled' => [ 'type' => 'boolean' ],
            'is_permanent' => [ 'type' => 'boolean' ],
        ];
        if ( $creating ) $args['source_path'] = [ 'type' => 'string', 'maxLength' => self::MAX_PATH_LENGTH, 'required' => true ];
        return $args;
    }

    private static function get_redirect_by_source( $source_path, $for_update = false ) {
        global $wpdb;
        $table = self::table_name();
        $sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE source_path=%s LIMIT 1", $source_path );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        return $wpdb->get_row( $sql, ARRAY_A );
    }

    private static function get_redirect_by_id( $id, $for_update = false ) {
        global $wpdb;
        $table = self::table_name();
        $sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d LIMIT 1", (int) $id );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        return $wpdb->get_row( $sql, ARRAY_A );
    }

    private static function resolve_chain_from_database( $target, $source, $for_update = false ) {
        $records = [];
        $cursor = $target;
        for ( $i = 0; $i < self::MAX_CHAIN_LENGTH; $i++ ) {
            $record = self::get_redirect_by_source( $cursor, $for_update );
            if ( ! $record ) return self::resolve_redirect_chain( $target, $records, $source );
            $records[] = $record;
            $cursor = (string) $record['target_path'];
        }
        return new WP_Error( 'redirect_chain_too_long', __( 'This redirect chain is too long.', 'iarf-network' ) );
    }

    private static function insert_redirect( array $record ) {
        self::forget_request_resolution();
        global $wpdb;
        $table = self::table_name();
        $now = current_time( 'mysql', true );
        $result = $wpdb->insert( $table, [
            'source_path' => $record['source_path'],
            'target_path' => $record['target_path'],
            'origin' => $record['origin'],
            'group_id' => (int) $record['group_id'],
            'page_id' => (int) $record['page_id'],
            'is_enabled' => ! empty( $record['is_enabled'] ) ? 1 : 0,
            'is_permanent' => ! empty( $record['is_permanent'] ) ? 1 : 0,
            'created_by' => (int) $record['created_by'],
            'created_at' => $now,
            'updated_at' => $now,
        ], [ '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ] );
        if ( $result === false ) {
            $message = str_contains( strtolower( (string) $wpdb->last_error ), 'duplicate' )
                ? __( 'That redirect source is already in use.', 'iarf-network' )
                : __( 'The redirect could not be saved.', 'iarf-network' );
            return new WP_Error( 'redirect_source_conflict', $message, [ 'status' => 409 ] );
        }
        return self::get_redirect_by_id( (int) $wpdb->insert_id );
    }

    private static function delete_redirect_row( $id ) {
        self::forget_request_resolution();
        global $wpdb;
        return false !== $wpdb->delete( self::table_name(), [ 'id' => (int) $id ], [ '%d' ] );
    }

    private static function within_transaction( $callback, $affected_post_id = 0 ) {
        global $wpdb;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'redirect_transaction_failed', __( 'The redirect transaction could not start.', 'iarf-network' ) );
        }
        try {
            $result = call_user_func( $callback );
            if ( is_wp_error( $result ) ) {
                $wpdb->query( 'ROLLBACK' );
                self::clean_rolled_back_post_cache( $affected_post_id );
                return $result;
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                self::clean_rolled_back_post_cache( $affected_post_id );
                return new WP_Error( 'redirect_transaction_failed', __( 'The redirect transaction could not commit.', 'iarf-network' ) );
            }
            return $result;
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            self::clean_rolled_back_post_cache( $affected_post_id );
            return new WP_Error( 'redirect_transaction_failed', __( 'The redirect transaction failed.', 'iarf-network' ) );
        }
    }

    /** WordPress can cache an uncommitted post/meta value before rollback. */
    private static function clean_rolled_back_post_cache( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return;
        if ( function_exists( 'clean_post_cache' ) ) clean_post_cache( $post_id );
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $post_id, 'post_meta' );
            wp_cache_delete( $post_id, 'posts' );
        }
    }

    /**
     * Canonical custom-page routes are stored in post meta, so a database
     * unique index alone cannot serialize two new canonical claims. A short
     * MySQL advisory lock provides the same-group exclusion boundary while
     * keeping the redirect rows themselves protected by their unique index.
     */
    private static function with_group_route_lock( $group_id, $callback ) {
        global $wpdb;
        $name = 'iarf_group_page_route_' . (int) $group_id;
        $locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) );
        if ( (int) $locked !== 1 ) {
            return new WP_Error( 'navigation_slug_lock_timeout', __( 'Another page address change is in progress. Please try again.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        try {
            return call_user_func( $callback );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
        }
    }

    private static function public_record( $record ) {
        if ( ! is_array( $record ) ) return null;
        return [
            'id' => (int) $record['id'],
            'source_path' => (string) $record['source_path'],
            'target_path' => (string) $record['target_path'],
            'origin' => (string) $record['origin'],
            'origin_label' => (string) $record['origin'] === self::ORIGIN_AUTOMATIC ? 'Automatic custom-page alias' : 'Manual',
            'group_id' => (int) $record['group_id'],
            'page_id' => (int) $record['page_id'],
            'is_enabled' => ! empty( $record['is_enabled'] ),
            'is_permanent' => ! empty( $record['is_permanent'] ),
            'is_editable' => (string) $record['origin'] === self::ORIGIN_MANUAL,
            'created_at' => (string) $record['created_at'],
            'updated_at' => (string) $record['updated_at'],
        ];
    }
}

/** Controlled operational interface; no post or remote content is edited. */
class IARF_Group_Page_Redirect_Command {
    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        WP_CLI::log( wp_json_encode( [
            'schema_ready' => IARF_Group_Page_Redirects::schema_ready( true ),
            'required_version' => IARF_Group_Page_Redirects::db_version(),
            'transactional_storage' => IARF_Group_Page_Redirects::transactional_storage_status(),
            'command' => 'wp iarf-group-page-redirect migrate --yes',
        ], JSON_PRETTY_PRINT ) );
        WP_CLI::success( 'Preflight complete. No data was changed.' );
    }

    public function migrate( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Refusing to run DDL without the explicit --yes flag.' );
        $result = IARF_Group_Page_Redirects::install_schema();
        if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
        WP_CLI::success( 'Group-page redirect schema is ready.' );
    }

    public function create( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Refusing to create a redirect without the explicit --yes flag.' );
        $status = (string) ( $assoc_args['status'] ?? '302' );
        if ( ! in_array( $status, [ '301', '302' ], true ) ) WP_CLI::error( 'Use --status=301 or --status=302.' );
        $result = IARF_Group_Page_Redirects::create_manual_redirect( [
            'source_path' => (string) ( $assoc_args['source'] ?? '' ),
            'target_path' => (string) ( $assoc_args['target'] ?? '' ),
            'is_permanent' => $status === '301',
        ] );
        if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
        WP_CLI::log( wp_json_encode( $result, JSON_PRETTY_PRINT ) );
        WP_CLI::success( 'Manual redirect created.' );
    }

    public function audit( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $result = IARF_Group_Page_Redirects::audit_stale_post_links();
        if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
        WP_CLI::log( wp_json_encode( $result, JSON_PRETTY_PRINT ) );
        WP_CLI::success( 'Audit complete. No posts were edited.' );
    }
}
