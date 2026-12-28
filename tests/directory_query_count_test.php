<?php
/**
 * Measures one directory page with a counting wpdb stand-in.
 *
 * One page with include=schema issues (same count for 5 and 50 members):
 *  1. schema option rows for all filter fields (get_results, status subquery)
 *  2. IARF_Profile_Visibility field settings (get_results)
 *  3. user metadata for the option owners (get_results)
 *  4. BP_User_Query ID select (get_col)
 *  5. BP_User_Query count (get_var)
 *  6. BP_User_Query account rows via WP_User_Query (get_results)
 *  7. cache_users account rows (get_results; metadata already cached)
 *  8. member types term query via bp_get_object_terms (get_results)
 *  9. batched card field rows (get_results)
 *
 * Uploaded-avatar media priming can add up to three fixed batched registry
 * reads independent of member count; approval lookup is similarly fixed.
 */

if ( isset( $argv[1] ) && '--run' === $argv[1] ) {
    define( 'ABSPATH', __DIR__ . '/' );
    $count = (int) ( $argv[2] ?? 5 );
    $GLOBALS['qc_users'] = $count;
    $GLOBALS['qc_queries'] = [];
    $GLOBALS['qc_hooks'] = [];
    $GLOBALS['qc_cache'] = [];
    $GLOBALS['qc_levels'] = [];
    $GLOBALS['qc_data'] = [];
    for ( $id = 1; $id <= $count; $id++ ) {
        $GLOBALS['qc_levels'][ $id ] = 0 === $id % 2
            ? [ 15 => 'adminsonly', 16 => 'public' ]
            : [ 15 => 'public', 16 => 'adminsonly' ];
        $GLOBALS['qc_data'][15][ $id ] = 0 === $id % 2 ? 'Beta' : 'Alpha';
        $GLOBALS['qc_data'][16][ $id ] = 'Biography ' . $id;
    }

    final class QCError {
        public function __construct( public string $code, public string $message = '', public array $data = [] ) {}
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
    function is_wp_error( $value ) { return $value instanceof QCError; }
    function maybe_unserialize( $value ) {
        if ( ! is_string( $value ) ) return $value;
        $decoded = @unserialize( $value );
        return false === $decoded && 'b:0;' !== $value ? $value : $decoded;
    }
    function get_current_user_id() { return 7; }
    function current_user_can( $capability ) { return false; }
    function iarf_user_is_site_administrator( $id ) { return false; }
    function iarf_unapproved_user_ids() { return []; }
    function iarf_rest_is_client_request( $request ) { return true; }
    function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
    function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ) {
        $GLOBALS['qc_hooks'][ $hook ][ $priority ][] = [ $callback, $accepted ];
        return true;
    }
    function remove_filter( $hook, $callback, $priority = 10 ) {
        if ( empty( $GLOBALS['qc_hooks'][ $hook ][ $priority ] ) ) return true;
        $GLOBALS['qc_hooks'][ $hook ][ $priority ] = array_values( array_filter(
            $GLOBALS['qc_hooks'][ $hook ][ $priority ],
            static fn( $entry ) => $entry[0] !== $callback
        ) );
        return true;
    }
    function has_filter( $hook, $callback = false ) {
        foreach ( $GLOBALS['qc_hooks'][ $hook ] ?? [] as $callbacks ) {
            if ( ! $callback && [] !== $callbacks ) return true;
            foreach ( $callbacks as $entry ) if ( $entry[0] === $callback ) return true;
        }
        return false;
    }
    function apply_filters( $hook, $value, ...$args ) {
        $groups = $GLOBALS['qc_hooks'][ $hook ] ?? [];
        ksort( $groups );
        foreach ( $groups as $callbacks ) {
            foreach ( $callbacks as [ $callback, $accepted ] ) {
                $value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
            }
        }
        return $value;
    }
    function apply_filters_ref_array( $hook, $args ) { return apply_filters( $hook, $args[0] ?? null, ...array_slice( $args, 1 ) ); }
    function wp_cache_get( $key, $group = '' ) { return $GLOBALS['qc_cache'][ $group ][ $key ] ?? false; }
    function wp_cache_set( $key, $value, $group = '' ) { $GLOBALS['qc_cache'][ $group ][ $key ] = $value; return true; }
    function buddypress() {
        return (object) [
            'profile' => (object) [
                'table_name_fields' => 'wp_bp_xprofile_fields',
                'table_name_meta' => 'wp_bp_xprofile_meta',
                'table_name_data' => 'wp_bp_xprofile_data',
            ],
            'members' => (object) [ 'id' => 'members', 'table_name_last_activity' => 'wp_bp_activity' ],
            'avatar' => (object) [ 'show_avatars' => true ],
        ];
    }
    function bp_core_get_status_sql( $prefix = '' ) { return $prefix . 'user_status = 0 AND ' . $prefix . 'spam = 0 AND ' . $prefix . 'deleted = 0'; }
    function bp_is_active( $component ) { return false; }
    function friends_get_friend_user_ids( $user_id ) { return []; }
    function bp_xprofile_fullname_field_id() { return 1; }
    function bp_xprofile_get_meta( $id, $type, $key, $single = true ) {
        $meta = [
            15 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
            16 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
        ];
        return $meta[ (int) $id ][ $key ] ?? ( 'member_type' === $key ? [] : '' );
    }
    function bp_xprofile_get_hidden_fields_for_user( $owner, $viewer ) { return []; }
    function update_meta_cache( $type, $ids ) {
        $uncached = [];
        foreach ( (array) $ids as $id ) {
            $id = (int) $id;
            if ( false === wp_cache_get( $id, 'user_meta' ) ) $uncached[] = $id;
        }
        if ( [] === $uncached ) return [];
        $placeholders = implode( ',', array_fill( 0, count( $uncached ), '%d' ) );
        $prepared = $GLOBALS['wpdb']->prepare( "SELECT user_id, meta_key, meta_value FROM wp_usermeta WHERE user_id IN ({$placeholders})", ...$uncached );
        $rows = $GLOBALS['wpdb']->get_results( $prepared );
        $cache = [];
        foreach ( $rows as $row ) $cache[ (int) $row->user_id ][ $row->meta_key ] = $row->meta_value;
        foreach ( $uncached as $id ) wp_cache_set( $id, $cache[ $id ] ?? [], 'user_meta' );
        return $cache;
    }
    function get_user_meta( $id, $key = '', $single = false ) {
        $cache = wp_cache_get( (int) $id, 'user_meta' );
        if ( '' === $key ) return is_array( $cache ) ? $cache : [];
        $raw = is_array( $cache ) ? ( $cache[ $key ] ?? '' ) : '';
        return $single ? maybe_unserialize( $raw ) : [ maybe_unserialize( $raw ) ];
    }
    function bp_get_user_meta( $id, $key, $single = false ) { return get_user_meta( $id, $key, $single ); }
    function cache_users( $ids ) {
        update_meta_cache( 'user', $ids );
        $uncached = [];
        foreach ( (array) $ids as $id ) if ( false === wp_cache_get( (int) $id, 'users' ) ) $uncached[] = (int) $id;
        if ( [] === $uncached ) return;
        $placeholders = implode( ',', array_fill( 0, count( $uncached ), '%d' ) );
        $prepared = $GLOBALS['wpdb']->prepare( "SELECT * FROM wp_users WHERE ID IN ({$placeholders})", ...$uncached );
        $rows = $GLOBALS['wpdb']->get_results( $prepared );
        foreach ( $rows as $row ) wp_cache_set( (int) $row->ID, $row, 'users' );
    }
    function get_userdata( $id ) { return wp_cache_get( (int) $id, 'users' ); }
    function bp_get_member_type_tax_name() { return 'bp_member_type'; }
    function bp_get_object_terms( $object_ids, $taxonomies, $args = [] ) {
        $GLOBALS['wpdb']->get_results( 'SELECT term_taxonomy_id, object_id FROM wp_term_relationships' );
        $terms = [];
        foreach ( (array) $object_ids as $id ) $terms[] = (object) [ 'object_id' => (int) $id, 'name' => 'member' ];
        return $terms;
    }
    function bp_get_member_type( $id, $single = true, $use_db = true ) {
        $cached = wp_cache_get( (int) $id, 'bp_member_member_type' );
        if ( false === $cached ) return false;
        if ( ! is_array( $cached ) || [] === $cached ) return false;
        return $single ? end( $cached ) : $cached;
    }
    function bp_get_member_types( $args = [], $output = 'names', $operator = 'and' ) {
        return [ 'member' => (object) [ 'name' => 'member', 'show_label' => true, 'labels' => [ 'singular_name' => 'Member' ] ] ];
    }
    function bp_get_user_has_avatar( $id ) { return false; }
    function bp_core_fetch_avatar( $args ) { return ''; }
    class QCMediaService {
        public static function prime_user_avatars( $ids, $profiles = [] ) {}
    }
    class_alias( 'QCMediaService', 'IARF_User_Avatar_Media_Service' );
    class WP_REST_Request {
        private array $params = [];
        public function __construct( $method = 'GET', $route = '/' ) {}
        public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
        public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    }
    class WP_User_Query { public function __construct( $args ) {} public function get_results() { return []; } }
    class QCCatalogue { public function is_applicable( array $field, int $owner ): bool { return true; } }
    class BP_User_Query {
        public array $query_vars;
        public array $results = [];
        public int $total_users = 0;
        public array $user_ids = [];
        public array $uid_clauses = [];
        public string $uid_table = 'wp_users';
        public string $uid_name = 'ID';
        public function __construct( $args ) {
            $this->query_vars = $args;
            apply_filters( 'bp_pre_user_query_construct', $this );
            $sql = [ 'select' => 'SELECT u.ID as id FROM wp_users u', 'where' => [ '1=1' ] ];
            $this->uid_clauses = apply_filters( 'bp_user_query_uid_clauses', $sql, $this );
            $ids = range( 1, $GLOBALS['qc_users'] );
            $GLOBALS['wpdb']->get_col( 'SELECT u.ID as id FROM wp_users u' );
            $GLOBALS['wpdb']->get_var( 'SELECT COUNT(DISTINCT u.ID) FROM wp_users u' );
            $this->total_users = count( $ids );
            $per_page = (int) ( $args['per_page'] ?? 20 );
            $page = max( 1, (int) ( $args['page'] ?? 1 ) );
            $this->user_ids = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
            if ( [] !== $this->user_ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $this->user_ids ), '%d' ) );
                $prepared = $GLOBALS['wpdb']->prepare( "SELECT ID, display_name, user_nicename, user_email, user_url FROM wp_users WHERE ID IN ({$placeholders})", ...$this->user_ids );
                foreach ( $GLOBALS['wpdb']->get_results( $prepared ) as $row ) $this->results[ (int) $row->ID ] = $row;
            }
        }
    }
    class QCDatabase {
        public string $users = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public string $prefix = 'wp_';
        public string $last_error = '';
        private array $pending = [];
        public function prepare( $sql, ...$args ) { $this->pending = [ (string) $sql, $args ]; return (string) $sql; }
        private function record( string $method, $sql ) {
            $args = $this->pending[1] ?? [];
            $this->pending = [];
            $GLOBALS['qc_queries'][] = [ 'method' => $method, 'sql' => preg_replace( '/\s+/', ' ', trim( (string) $sql ) ), 'args' => $args ];
            return $args;
        }
        public function get_col( $sql ) { $this->record( 'get_col', $sql ); return range( 1, $GLOBALS['qc_users'] ); }
        public function get_var( $sql ) { $this->record( 'get_var', $sql ); return $GLOBALS['qc_users']; }
        public function get_results( $sql ) {
            $args = $this->record( 'get_results', $sql );
            $sql = (string) $sql;
            if ( str_contains( $sql, 'wp_term_relationships' ) ) return [];
            if ( str_contains( $sql, 'wp_bp_xprofile_fields' ) ) {
                $rows = [];
                foreach ( [ 15 => 'selectbox', 16 => 'textarea' ] as $id => $type ) {
                    foreach ( [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ] as $key => $value ) {
                        $rows[] = (object) [ 'id' => (string) $id, 'type' => $type, 'meta_key' => $key, 'meta_value' => $value ];
                    }
                }
                return $rows;
            }
            if ( str_contains( $sql, 'FROM wp_usermeta' ) ) {
                $rows = [];
                foreach ( $args as $id ) {
                    $id = (int) $id;
                    $rows[] = (object) [ 'user_id' => $id, 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( $GLOBALS['qc_levels'][ $id ] ?? [] ) ];
                    $rows[] = (object) [ 'user_id' => $id, 'meta_key' => 'nickname', 'meta_value' => 'User ' . $id ];
                }
                return $rows;
            }
            if ( str_contains( $sql, 'FROM wp_bp_xprofile_data d' ) ) {
                if ( str_contains( $sql, 'd.field_id IN (' ) ) {
                    $rows = [];
                    foreach ( $args as $field_id ) {
                        foreach ( $GLOBALS['qc_data'][ (int) $field_id ] ?? [] as $id => $value ) {
                            $rows[] = (object) [ 'field_id' => (int) $field_id, 'user_id' => (int) $id, 'value' => $value ];
                        }
                    }
                    return $rows;
                }
                if ( preg_match_all( '/\( d\.field_id = %d AND d\.user_id IN \(([^)]*)\) \)/', $sql, $matches ) ) {
                    $rows = [];
                    $offset = 0;
                    foreach ( $matches[1] as $list ) {
                        $field_id = (int) $args[ $offset++ ];
                        $owners = array_slice( $args, $offset, substr_count( $list, '%d' ) );
                        $offset += count( $owners );
                        foreach ( $owners as $id ) {
                            if ( isset( $GLOBALS['qc_data'][ $field_id ][ (int) $id ] ) ) {
                                $rows[] = (object) [ 'field_id' => $field_id, 'user_id' => (int) $id, 'value' => $GLOBALS['qc_data'][ $field_id ][ (int) $id ] ];
                            }
                        }
                    }
                    return $rows;
                }
                if ( str_contains( $sql, 'd.value = %s' ) ) return [];
            }
            if ( str_contains( $sql, 'FROM wp_users' ) ) {
                $ids = [] !== $args ? array_map( 'intval', $args ) : range( 1, $GLOBALS['qc_users'] );
                $rows = [];
                foreach ( $ids as $id ) {
                    $rows[] = (object) [
                        'ID' => $id, 'user_login' => 'user' . $id, 'user_nicename' => 'user-' . $id,
                        'user_email' => 'user' . $id . '@example.org', 'display_name' => 'User ' . $id,
                        'user_url' => '', 'user_registered' => '2026-01-01 00:00:00', 'user_status' => 0,
                        'spam' => 0, 'deleted' => 0,
                    ];
                }
                return $rows;
            }
            return [];
        }
    }
    $GLOBALS['wpdb'] = new QCDatabase();
    $base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
    require_once $base . 'directory/class-directory-configuration.php';
    require_once $base . 'directory/class-directory-schema.php';
    require_once $base . 'directory/class-directory-member-query.php';
    require_once $base . 'directory/class-directory-member-values.php';
    require_once $base . 'directory/class-directory-field-options.php';
    require_once $base . 'directory/class-directory-service.php';
    $field = static fn( string $key, int $id, string $kind ): array => [
        'field_key' => $key, 'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
        'semantic_role' => null, 'name' => $key, 'kind' => $kind,
        'policy' => [ 'enabled' => true, 'archived' => false ],
        'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
        'member_types' => [], 'choices' => [ [ 'value' => 'Alpha', 'label' => 'Alpha' ], [ 'value' => 'Beta', 'label' => 'Beta' ] ],
    ];
    $composition = IARF_Directory_Configuration::empty();
    $composition['filters'] = [ [ 'field_key' => 'profile.region', 'label' => 'Region' ] ];
    $composition['details'] = [ [ 'field_key' => 'profile.region', 'label' => 'Region', 'icon' => 'globe' ], [ 'field_key' => 'profile.bio', 'label' => 'Biography', 'icon' => 'user' ] ];
    $composition['summary_field'] = 'profile.bio';
    $composition['member_types'] = [ [ 'slug' => 'member', 'label' => 'Member' ] ];
    $settings = new class( $composition, $field ) {
        public function __construct( private array $composition, private $field ) {}
        public function current() {
            return [
                'snapshot' => [ 'configuration' => [ 'registration' => [ 'enabled' => false ] ], 'revision' => 'config' ],
                'catalogue' => [
                    'fields' => [
                        'profile.region' => ( $this->field )( 'profile.region', 15, 'single_choice' ),
                        'profile.bio' => ( $this->field )( 'profile.bio', 16, 'textarea' ),
                    ],
                    'catalogue_revision' => 'catalogue',
                ],
                'composition' => $this->composition,
                'source' => 'configured',
                'member_types' => [ [ 'id' => 'member', 'label' => 'Member' ] ],
            ];
        }
    };
    $service = new IARF_Directory_Service( $settings, new QCCatalogue() );
    $result = $service->members( [ 'page' => 1, 'per_page' => $count, 'include' => 'schema' ] );
    if ( is_wp_error( $result ) ) {
        fwrite( STDERR, 'Query count read failed: ' . $result->get_error_code() . "\n" );
        exit( 1 );
    }
    if ( count( $result['items'] ) !== $count || ! isset( $result['schema'] ) ) {
        fwrite( STDERR, "Query count read returned the wrong page.\n" );
        exit( 1 );
    }
    echo json_encode( [ 'count' => count( $GLOBALS['qc_queries'] ), 'queries' => $GLOBALS['qc_queries'] ], JSON_UNESCAPED_SLASHES ), "\n";
    exit( 0 );
}

function directory_query_count_run( int $members ): array {
    $command = [ PHP_BINARY, __FILE__, '--run', (string) $members ];
    $process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
    if ( ! is_resource( $process ) ) throw new RuntimeException( 'Could not start query count process.' );
    $stdout = stream_get_contents( $pipes[1] );
    $stderr = stream_get_contents( $pipes[2] );
    fclose( $pipes[1] );
    fclose( $pipes[2] );
    $status = proc_close( $process );
    if ( 0 !== $status ) throw new RuntimeException( 'Query count process failed: ' . trim( (string) $stderr ) );
    $decoded = json_decode( trim( (string) $stdout ), true, 512, JSON_THROW_ON_ERROR );
    return is_array( $decoded ) ? $decoded : [];
}

$five = directory_query_count_run( 5 );
$fifty = directory_query_count_run( 50 );
if ( ! is_int( $five['count'] ?? null ) || ! is_int( $fifty['count'] ?? null ) ) throw new RuntimeException( 'Query count output is malformed.' );
if ( $five['count'] !== $fifty['count'] ) throw new RuntimeException( "Query counts differ: 5 members={$five['count']}, 50 members={$fifty['count']}" );
if ( $five['count'] > 30 ) throw new RuntimeException( "Too many queries for a directory page: {$five['count']}" );
if ( count( $five['queries'] ?? [] ) !== $five['count'] || count( $fifty['queries'] ?? [] ) !== $fifty['count'] ) throw new RuntimeException( 'Query list length differs from count.' );
echo "Directory query count test passed: both 5 and 50 members use {$five['count']} queries.\n";
