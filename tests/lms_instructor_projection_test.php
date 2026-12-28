<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'WP_Error' ) ) {
    final class WP_Error {
        private string $code;
        private string $message;
        private $data;

        public function __construct( string $code = '', string $message = '', $data = null ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool {
        return $value instanceof WP_Error;
    }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: '';
    }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ): string {
        return trim( strip_tags( (string) $value ) );
    }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
    function wp_kses_post( $value ): string {
        return (string) $value;
    }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $value ): string {
        return trim( (string) $value );
    }
}
if ( ! function_exists( 'home_url' ) ) {
    function home_url( $path = '' ): string {
        return 'https://example.test' . (string) $path;
    }
}
if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        $GLOBALS['iarf_instructor_metrics']['get_userdata']++;
        if ( ! empty( $GLOBALS['wpdb']->config['provider_exception'] ) ) {
            throw new RuntimeException( 'Fixture provider failure.' );
        }
        return (object) [
            'display_name' => 'Network Person',
            'user_nicename' => 'network-person',
        ];
    }
}
if ( ! function_exists( 'xprofile_get_field_data' ) ) {
    function xprofile_get_field_data( $field, $user_id ) {
        $GLOBALS['iarf_instructor_metrics']['xprofile']++;
        return 'Provider biography';
    }
}
if ( ! function_exists( 'get_the_author_meta' ) ) {
    function get_the_author_meta( $field, $user_id ) {
        return 'WordPress biography';
    }
}
if ( ! function_exists( 'get_avatar_url' ) ) {
    function get_avatar_url( $user_id, $args = [] ): string {
        $GLOBALS['iarf_instructor_metrics']['avatar']++;
        return 'https://example.test/avatar/' . (int) $user_id;
    }
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
    function wp_get_attachment_image_url( $attachment_id, $size = 'medium' ): string {
        return 'https://example.test/media/' . (int) $attachment_id;
    }
}
if ( ! function_exists( 'free_library_get_local_file_url' ) ) {
	/**
	 * Return the finite local-reference presentation used by the fixture.
	 *
	 * @param string $path Canonical relative photo reference.
	 * @return string
	 */
	function free_library_get_local_file_url( $path ): string {
		return 'https://example.test/uploads/' . (string) $path;
	}
}
if ( ! function_exists( 'free_library_get_author_permalink' ) ) {
    function free_library_get_author_permalink( $slug ): string {
        $GLOBALS['iarf_instructor_metrics']['formatted_rows']++;
        return 'https://example.test/authors/' . rawurlencode( (string) $slug ) . '/';
    }
}
if ( ! function_exists( 'clean_post_cache' ) ) {
    function clean_post_cache( $post_id ): void {
        $GLOBALS['iarf_instructor_metrics']['cache_clean_calls']++;
        if ( ! empty( $GLOBALS['wpdb']->config['cache_exception'] ) ) throw new RuntimeException( 'Fixture cache failure.' );
    }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value, int $options = 0 ) {
        return json_encode( $value, $options );
    }
}
if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = 0 ): string {
        return '2026-10-04 12:00:00';
    }
}

class IARF_Instructor_Projection_DB {
    public string $prefix = 'wp_';
    public $last_error = '';
    public array $course;
    public array $roster;
    public array $prepared = [];
    public array $query_records = [];
    public array $transaction_records = [];
    public array $roster_diagnostic_at_entry = [];
    public array $projection_update_results = [];
    public int $roster_reads = 0;
    public int $projection_update_calls = 0;
    public int $projection_readback_calls = 0;
    public int $enrollment_reads = 0;
    public int $enrollment_inserts = 0;
    public int $enrollment_required_reads = 0;
    public array $enrollment = [];
    public array $engine_tables = [];
    public array $engine_diagnostic_at_entry = [];
    public array $classification_locks = [];
    public int $classification_engine_reads = 0;
    public bool $transaction_open = false;
    protected array $authors;
    public array $config;
    private ?array $snapshot = null;
    private int $next_roster_id = 501;

    public function __construct( array $config = [] ) {
        $this->config = $config;
        $this->authors = [
            11 => $this->author( 11, 'custom', 'person', 0, 'Custom One', 'custom-one', 'Biography One', 111 ),
            12 => $this->author( 12, 'custom', 'person', 0, 'Custom Two', 'custom-two', 'Biography Two', 112 ),
            13 => $this->author( 13, 'custom', 'person', 0, 'Organiser', 'organiser', 'Organiser biography', 113 ),
            44 => $this->author( 44, 'network', 'person', 44, 'Network Person', 'network-person', 'Stored biography', 0 ),
            45 => $this->author( 45, 'network', 'person', 0, 'Unlinked Network Person', 'unlinked-network-person', 'Stored biography', 0 ),
        ];
        $this->authors[44]['override_bio'] = 0;
        $this->authors[44]['override_photo'] = 0;
        $this->course = [
            'id' => 7,
            'instructor_id' => 91,
            'instructor_name_override' => 'Old instructor',
            'instructor_bio_override' => 'Old biography',
            'instructor_image_override' => 'https://example.test/old-image',
        ];
        if ( isset( $config['initial_projection'] ) ) {
            $this->course = array_merge( $this->course, $config['initial_projection'] );
        }
        $this->roster = [
            [
                'id' => 400,
                'course_id' => 7,
                'library_author_id' => 900,
                'role' => 'instructor',
                'display_name' => 'Previous instructor',
                'sort_order' => 0,
                'grant_access' => 0,
                'receive_notifications' => 0,
            ],
        ];
    }

    private function author( int $id, string $type, string $entity, int $user_id, string $name, string $slug, string $bio, int $photo_id ): array {
        return [
            'id' => $id,
            'author_type' => $type,
            'entity_type' => $entity,
            'network_user_id' => $user_id,
            'name' => $name,
            'slug' => $slug,
            'bio' => $bio,
            'override_bio' => 1,
            'photo_id' => $photo_id,
            'photo_gdrive_id' => '',
			'photo_path'      => $photo_id > 0 ? 'authors/fixture-' . $photo_id . '.jpg' : '',
            'override_photo' => 1,
        ];
    }

    private function shape( string $sql ): string {
        $sql = str_replace( chr( 96 ), '', trim( preg_replace( '/\s+/', ' ', $sql ) ) );
		if ( preg_match( '/^SELECT id, author_type, entity_type, network_user_id, name, slug, bio, override_bio, photo_path, override_photo FROM wp_free_library_authors WHERE id=\d+ LOCK IN SHARE MODE$/', $sql ) ) {
			return 'author_profile_lock';
		}
        if ( str_starts_with( $sql, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=' ) ) return 'engine_readiness';
        if ( str_contains( $sql, 'FROM wp_iarf_lms_course_contributors r' ) ) return 'course_contributor_select';
        if ( str_contains( $sql, 'FROM wp_free_library_authors WHERE id =' ) ) return 'author_lookup';
        if ( str_contains( $sql, 'FROM wp_iarf_lms_courses WHERE id =' ) && str_contains( $sql, 'instructor_name_override' ) ) return 'instructor_readback';
        if ( str_contains( $sql, 'FROM wp_iarf_lms_enrollment WHERE course_id =' ) ) return 'enrollment_lookup';
        if ( str_starts_with( $sql, 'DELETE FROM wp_iarf_lms_course_contributors' ) ) return 'course_contributor_delete';
        if ( str_starts_with( $sql, 'INSERT INTO wp_iarf_lms_enrollment' ) ) return 'enrollment_insert';
        if ( 'START TRANSACTION' === strtoupper( $sql ) ) return 'transaction_start';
        if ( in_array( strtoupper( $sql ), [ 'COMMIT', 'COMMIT AND NO CHAIN NO RELEASE' ], true ) ) return 'transaction_commit';
        if ( in_array( strtoupper( $sql ), [ 'ROLLBACK', 'ROLLBACK AND NO CHAIN NO RELEASE' ], true ) ) return 'transaction_rollback';
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_courses WHERE id = \d+ FOR UPDATE$/', $sql ) ) return 'course_lock';
        if ( preg_match( '/^UPDATE wp_iarf_lms_courses SET updated_at = UTC_TIMESTAMP\(\) WHERE id = \d+$/', $sql ) ) return 'course_stamp';
        return 'unsupported';
    }

    private function record( string $kind, string $shape ): void {
        if ( count( $this->query_records ) >= 64 ) {
            throw new RuntimeException( 'Fixture query limit exceeded.' );
        }
        $this->query_records[] = [ 'kind' => $kind, 'shape' => $shape ];
    }

    public function prepare( string $query, ...$arguments ): string {
        $bindings = 1 === count( $arguments ) && is_array( $arguments[0] )
            ? array_values( $arguments[0] )
            : $arguments;
        $shape = $this->shape( $query );
        $index = 0;
        $prepared = preg_replace_callback(
            '/%([idsf])/',
            static function ( array $match ) use ( $bindings, &$index ): string {
                if ( ! array_key_exists( $index, $bindings ) ) {
                    throw new RuntimeException( 'Fixture prepared binding missing.' );
                }
                $value = $bindings[$index++];
                if ( 'i' === $match[1] ) return chr( 96 ) . str_replace( chr( 96 ), chr( 96 ) . chr( 96 ), (string) $value ) . chr( 96 );
                if ( 'd' === $match[1] ) return (string) (int) $value;
                if ( 'f' === $match[1] ) return (string) (float) $value;
                return "'" . str_replace( "'", "''", (string) $value ) . "'";
            },
            $query
        );
        if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) {
            throw new RuntimeException( 'Fixture prepared binding count mismatch.' );
        }
        $this->prepared[] = [ 'shape' => $shape, 'bindings' => $bindings ];
        $this->record( 'prepare', $shape );
        return $prepared;
    }

    public function get_row( string $query, $output = null ) {
        $shape = $this->shape( $query );
        $this->record( 'get_row', $shape );
        $this->last_error = '';

        if ( 'author_profile_lock' === $shape ) {
            if ( ! preg_match( '/WHERE id=(\d+) LOCK IN SHARE MODE$/', $query, $match ) ) throw new RuntimeException( 'Fixture profile lock shape mismatch.' );
            $id = (int) $match[1];
            $this->classification_locks[] = $id;
            $author = array_key_exists( $id, $this->config['current_profiles'] ?? [] ) ? $this->config['current_profiles'][$id] : ( $this->authors[$id] ?? null );
            if ( ! is_array( $author ) ) return $author;
			return array_intersect_key(
				$author,
				array_flip(
					array(
						'id',
						'author_type',
						'entity_type',
						'network_user_id',
						'name',
						'slug',
						'bio',
						'override_bio',
						'photo_path',
						'override_photo',
					)
				)
			);
        }

        if ( 'author_lookup' === $shape ) {
            if ( ! preg_match( '/WHERE id = (\d+)$/', trim( preg_replace( '/\s+/', ' ', $query ) ), $match ) ) {
                throw new RuntimeException( 'Fixture author query shape mismatch.' );
            }
            $author = $this->authors[(int) $match[1]] ?? null;
            if ( ! $author ) return null;
            $author = array_merge( $author, $this->config['ordinary_profiles'][(int) $match[1]] ?? [] );
            return (object) array_intersect_key( $author, array_flip( [ 'id', 'author_type', 'entity_type', 'network_user_id' ] ) );
        }

        if ( 'instructor_readback' === $shape ) {
            $this->projection_readback_calls++;
            if ( 'error' === ( $this->config['readback'] ?? '' ) ) {
                $this->last_error = 'Fixture projection readback error.';
                return null;
            }
            if ( 'absent' === ( $this->config['readback'] ?? '' ) ) return null;
            $row = $this->course;
            if ( 'mismatch' === ( $this->config['readback'] ?? '' ) ) {
                $row['instructor_bio_override'] = 'Fixture mismatched value';
            }
            return ARRAY_A === $output ? $row : (object) $row;
        }

        if ( 'enrollment_lookup' === $shape ) {
            $this->enrollment_reads++;
            if ( str_contains( $query, 'FOR UPDATE' ) ) $this->enrollment_required_reads++;
            $row = $this->enrollment[44] ?? null;
            return null === $row || ARRAY_A === $output ? $row : (object) $row;
        }

        throw new RuntimeException( 'Fixture get_row query shape unsupported.' );
    }

    public function get_var( string $query ) {
        if ( 'engine_readiness' === $this->shape( $query ) ) {
            if ( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_free_library_authors'" === $query ) {
                $this->record( 'get_var', 'classification_engine_readiness' );
                $this->classification_engine_reads++;
                return 'InnoDB';
            }
            if ( ! preg_match( "/TABLE_NAME='(wp_iarf_lms_courses|wp_iarf_lms_course_contributors|wp_iarf_lms_enrollment)'$/", $query, $match ) ) {
                throw new RuntimeException( 'Fixture engine query shape unsupported.' );
            }
            $this->record( 'get_var', 'engine_readiness' );
            $this->engine_tables[] = $match[1];
            $this->engine_diagnostic_at_entry[] = $this->last_error;
            return 'InnoDB';
        }
        if ( 'course_lock' !== $this->shape( $query ) ) {
            throw new RuntimeException( 'Fixture get_var query shape unsupported.' );
        }
        $this->record( 'get_var', 'course_lock' );
        return $this->course['id'];
    }

    public function get_results( string $query ) {
        $shape = $this->shape( $query );
        if ( 'course_contributor_select' !== $shape ) {
            throw new RuntimeException( 'Fixture get_results query shape unsupported.' );
        }
        $this->record( 'get_results', $shape );
        $this->roster_diagnostic_at_entry[] = $this->last_error;
        $this->last_error = '';
        $this->roster_reads++;

        if ( 1 === $this->roster_reads ) {
            if ( 'null' === ( $this->config['roster_failure'] ?? '' ) ) return null;
            if ( 'diagnostic_array' === ( $this->config['roster_failure'] ?? '' ) ) {
                $this->last_error = 'Fixture contributor roster query error.';
                return [];
            }
        }

        $rows = [];
        foreach ( $this->roster as $relationship ) {
            if ( 7 !== (int) $relationship['course_id'] ) continue;
            $author = $this->authors[(int) $relationship['library_author_id']] ?? null;
            if ( ! $author ) continue;
            $author = array_merge( $author, $this->config['joined_profiles'][(int) $relationship['library_author_id']] ?? [] );
            $rows[] = (object) array_merge( $relationship, array_diff_key( $author, [ 'id' => true ] ) );
        }
        usort(
            $rows,
            static function ( object $left, object $right ): int {
                return [ (int) $left->course_id, (int) $left->sort_order, (int) $left->id ]
                    <=> [ (int) $right->course_id, (int) $right->sort_order, (int) $right->id ];
            }
        );
        return $rows;
    }

    public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
        if ( 'wp_iarf_lms_courses' !== $table || 7 !== (int) ( $where['id'] ?? 0 ) ) {
            throw new RuntimeException( 'Fixture update target unsupported.' );
        }
        $this->record( 'update', 'course_projection_update' );
        $this->projection_update_calls++;
        $this->last_error = '';
        if ( ! empty( $this->config['update_false'] ) ) {
            $this->projection_update_results[] = false;
            return false;
        }

        if ( ! empty( $this->config['silent_zero_drop'] ) ) {
            $this->projection_update_results[] = 0;
            return 0;
        }

        $changed = false;
        foreach ( $data as $field => $value ) {
            if ( ! array_key_exists( $field, $this->course ) || $this->course[$field] !== $value ) {
                $changed = true;
            }
        }
        if ( empty( $this->config['update_error'] ) ) {
            $this->course = array_merge( $this->course, $data );
        }
        if ( ! empty( $this->config['update_error'] ) ) {
            $this->last_error = 'Fixture projection update error.';
            $this->projection_update_results[] = 1;
            return 1;
        }
        $result = ! empty( $this->config['native_zero_update'] ) && ! $changed ? 0 : ( $changed ? 1 : 0 );
        $this->projection_update_results[] = $result;
        return $result;
    }

    public function delete( string $table, array $where, $where_format = null ): int|false {
        if ( 'wp_iarf_lms_course_contributors' !== $table ) {
            throw new RuntimeException( 'Fixture delete target unsupported.' );
        }
        $this->record( 'delete', 'course_organiser_delete' );
        $this->last_error = '';
        $before = count( $this->roster );
        $course_id = (int) ( $where['course_id'] ?? 0 );
        $role = (string) ( $where['role'] ?? '' );
        $this->roster = array_values(
            array_filter(
                $this->roster,
                static fn ( array $row ): bool => (int) $row['course_id'] !== $course_id || (string) $row['role'] !== $role
            )
        );
        return $before - count( $this->roster );
    }

    public function insert( string $table, array $data, $format = null ): int|false {
        if ( 'wp_iarf_lms_course_contributors' !== $table ) {
            throw new RuntimeException( 'Fixture insert target unsupported.' );
        }
        $this->record( 'insert', 'course_contributor_insert' );
        $this->last_error = '';
        $this->roster[] = [ 'id' => $this->next_roster_id++ ] + $data;
        if ( ! empty( $this->config['stale_before_roster_read'] ) ) {
            $this->last_error = 'Fixture stale diagnostic.';
        }
        return 1;
    }

    public function query( string $query, string $actor = 'service' ): int|false {
        $shape = $this->shape( $query );
        $sql = strtoupper( trim( preg_replace( '/\s+/', ' ', $query ) ) );
        $this->record( 'query', $shape );
        if ( in_array( $shape, [ 'transaction_start', 'transaction_commit', 'transaction_rollback' ], true ) ) {
            $this->transaction_records[] = [ 'command' => $shape, 'actor' => $actor ];
            $this->last_error = '';
            if ( 'transaction_start' === $shape ) {
                if ( $this->transaction_open ) return false;
                $this->snapshot = $this->persisted_state();
                $this->transaction_open = true;
                return 1;
            }
            if ( ! $this->transaction_open ) return false;
            if ( 'transaction_rollback' === $shape ) {
                if ( null !== $this->snapshot ) {
                    $this->course = $this->snapshot['course'];
                    $this->roster = $this->snapshot['roster'];
                    $this->enrollment = $this->snapshot['enrollment'];
                }
                $this->transaction_open = false;
                $this->snapshot = null;
                return 1;
            }
            $this->transaction_open = false;
            $this->snapshot = null;
            return 1;
        }

        if ( 'course_stamp' === $shape ) {
            $this->last_error = '';
            $this->course['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            return 1;
        }

        if ( 'course_contributor_delete' === $shape ) {
            if ( ! preg_match( '/course_id = (\d+) AND role != /i', $sql, $match ) ) {
                throw new RuntimeException( 'Fixture contributor delete shape mismatch.' );
            }
            $this->last_error = '';
            $course_id = (int) $match[1];
            $before = count( $this->roster );
            $this->roster = array_values(
                array_filter(
                    $this->roster,
                    static fn ( array $row ): bool => (int) $row['course_id'] !== $course_id || 'organiser' === (string) $row['role']
                )
            );
            return $before - count( $this->roster );
        }

        if ( 'enrollment_insert' === $shape ) {
            $this->last_error = '';
            $this->enrollment_inserts++;
            $this->enrollment[44] = [ 'id' => 701, 'user_id' => 44, 'course_id' => 7, 'status' => 'active', 'progress' => '[]', 'date_enrolled' => current_time( 'mysql' ) ];
            return 1;
        }

        throw new RuntimeException( 'Fixture query operation unsupported.' );
    }

    public function persisted_state(): array {
        return [
            'course' => $this->course,
            'roster' => $this->roster,
            'enrollment' => $this->enrollment,
        ];
    }
}

if ( ! defined( 'IARF_ENROLLMENT_ABSENT_PROBE' ) ) {
    // The Library is present in these fixtures: its main class and its transaction probe.
    if ( ! class_exists( 'Free_Library', false ) ) {
        final class Free_Library {}
    }
    final class Free_Library_Transaction_State {
        public static function is_active( $db ) {
            if ( method_exists( $db, 'transaction_state' ) ) return $db->transaction_state();
            return $db->transaction_open;
        }
    }
}

$service_file = getenv( 'IARF_CONTRIBUTOR_SERVICE_FILE' );
if ( false === $service_file || '' === $service_file ) {
    $service_file = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
}
if ( ! is_file( $service_file ) ) {
    fwrite( STDERR, "LMS instructor projection fixture could not load its producer.\n" );
    exit( 2 );
}
// A site with one biography field that everyone may read.
if ( ! function_exists( 'iarf_get_profile_semantic_fields' ) ) {
    function iarf_get_profile_semantic_fields(): array {
        return [ 'managed' => true, 'fields' => [ 'bio' => [ 'source' => [ 'provider' => 'buddypress', 'field_id' => 20 ] ] ], 'catalogue_revision' => 'fixture' ];
    }
    function bp_is_active( $component ): bool { return 'friends' === $component; }
    function bp_xprofile_fullname_field_id(): int { return 1; }
    function update_meta_cache( $type, $ids ): array { return []; }
    function get_user_meta( $user_id, $key = '', $single = false ) { return '' === $key ? [ 'nickname' => [ 'Somebody' ] ] : ''; }
}
require_once $service_file;
( new ReflectionProperty( IARF_Profile_Visibility::class, 'fields' ) )->setValue( null, [ 20 => [ 'default' => 'public', 'allow_custom' => 'allowed' ] ] );

if ( defined( 'IARF_INSTRUCTOR_FIXTURE_LIBRARY_ONLY' ) ) return;

// Whoever saves the course, and the record of somebody they name; lms_contributor_enrollment_test.php looks at both.
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id(): int { return 2; }
}
if ( ! class_exists( 'IARF_LMS_Learning_Audit_Service', false ) ) {
    final class IARF_LMS_Learning_Audit_Service { public static function record( ...$event ): bool { return true; } }
}

$legacy_only = in_array( '--legacy-only', $argv, true );
$repair_only = in_array( '--repair-only', $argv, true );
if ( $legacy_only && $repair_only ) {
    fwrite( STDERR, "Choose one fixture selector.\n" );
    exit( 2 );
}

set_error_handler(
    static function ( int $severity, string $message ): bool {
        return E_WARNING === $severity && str_contains( $message, 'foreach() argument' );
    }
);

$GLOBALS['iarf_instructor_metrics'] = [
    'formatted_rows' => 0,
    'get_userdata' => 0,
    'xprofile' => 0,
    'avatar' => 0,
    'cache_clean_calls' => 0,
];
$GLOBALS['iarf_instructor_assertions'] = 0;
$GLOBALS['iarf_instructor_failures'] = [];

function iarf_instructor_check( bool $condition, string $label ): void {
    $GLOBALS['iarf_instructor_assertions']++;
    if ( ! $condition ) {
        $GLOBALS['iarf_instructor_failures'][] = $label;
    }
}

function iarf_instructor_run( array $config, array $contributors, ?array $organisers = null, bool $manage_transaction = true, bool $caller_transaction = false ): array {
    $GLOBALS['iarf_instructor_metrics'] = [
        'formatted_rows' => 0,
        'get_userdata' => 0,
        'xprofile' => 0,
        'avatar' => 0,
        'cache_clean_calls' => 0,
    ];
    $wpdb = new IARF_Instructor_Projection_DB( $config );
    $GLOBALS['wpdb'] = $wpdb;
    if ( $caller_transaction ) {
        $wpdb->query( 'START TRANSACTION', 'caller' );
    }
    $before = $wpdb->persisted_state();
    $service = new IARF_LMS_Contributor_Service();
    $profiles = ! $manage_transaction && $caller_transaction && method_exists( $service, 'admit_course_profiles' ) ? $service->admit_course_profiles( $contributors, $organisers ) : null;
    $result = $service->save_for_course( 7, $contributors, $organisers, $manage_transaction, $profiles );
    return [
        'db' => $wpdb,
        'before' => $before,
        'result' => $result,
        'metrics' => $GLOBALS['iarf_instructor_metrics'],
    ];
}

function iarf_instructor_projection( int $instructor_id, string $name = '', string $bio = '', string $image = '' ): array {
    return [
        'instructor_id' => $instructor_id,
        'instructor_name_override' => $name,
        'instructor_bio_override' => $bio,
        'instructor_image_override' => $image,
    ];
}

function iarf_instructor_expect_success( array $run, string $label ): void {
    iarf_instructor_check( true === $run['result'], $label . ' returns success' );
    iarf_instructor_check( ! $run['db']->transaction_open, $label . ' completes its transaction' );
    iarf_instructor_check( 1 === $run['metrics']['cache_clean_calls'], $label . ' reaches cache cleanup once' );
}

function iarf_instructor_expect_failure( array $run, string $message, string $label, bool $owned = true ): void {
    $result = $run['result'];
    iarf_instructor_check( is_wp_error( $result ), $label . ' returns WP_Error' );
    if ( is_wp_error( $result ) ) {
        $data = $result->get_error_data();
        iarf_instructor_check( 'contributors_save_failed' === $result->get_error_code(), $label . ' keeps the save error code' );
        iarf_instructor_check( $message === $result->get_error_message(), $label . ' reports the finite error label' );
        iarf_instructor_check( is_array( $data ) && 500 === (int) ( $data['status'] ?? 0 ), $label . ' keeps the server status' );
    }
    iarf_instructor_check( 0 === $run['metrics']['cache_clean_calls'], $label . ' skips cache cleanup' );
    iarf_instructor_check( 0 === $run['db']->enrollment_reads, $label . ' skips enrollment reads' );
    iarf_instructor_check( 0 === $run['db']->enrollment_inserts, $label . ' skips enrollment writes' );
    if ( $owned ) {
        iarf_instructor_check( ! $run['db']->transaction_open, $label . ' closes the owned transaction' );
        iarf_instructor_check( $run['before'] === $run['db']->persisted_state(), $label . ' restores course and roster state' );
        iarf_instructor_check(
            [ 'transaction_start', 'transaction_rollback' ] === array_column( array_filter( $run['db']->transaction_records, static fn ( array $row ): bool => 'service' === $row['actor'] ), 'command' ),
            $label . ' rolls back only its owned transaction'
        );
    }
}

function iarf_instructor_run_legacy_cases(): void {
    $ordered = iarf_instructor_run(
        [],
        [
            [ 'library_author_id' => 11, 'role' => 'speaker', 'sort_order' => 8 ],
            [ 'library_author_id' => 12, 'role' => 'instructor', 'sort_order' => 2 ],
        ],
        [
            [ 'library_author_id' => 13, 'sort_order' => 0 ],
        ]
    );
    iarf_instructor_expect_success( $ordered, 'ordered custom roster' );
    iarf_instructor_check(
		iarf_instructor_projection( 0, 'Custom Two', 'Biography Two', 'https://example.test/uploads/authors/fixture-112.jpg' ) === array_intersect_key( $ordered['db']->course, iarf_instructor_projection( 0 ) ),
        'ordered custom roster selects the first non-organiser by sort order'
    );
    iarf_instructor_check( 6 === $ordered['metrics']['formatted_rows'], 'ordered custom roster formats both contributors and the organiser for projection and sync reads' );
    iarf_instructor_check(
        [ 'transaction_start', 'transaction_commit' ] === array_column( array_filter( $ordered['db']->transaction_records, static fn ( array $row ): bool => 'service' === $row['actor'] ), 'command' ),
        'ordered custom roster keeps the owned transaction flow'
    );

    $network = iarf_instructor_run(
        [],
        [ [ 'library_author_id' => 44, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_success( $network, 'Network instructor projection' );
    iarf_instructor_check(
        iarf_instructor_projection( 44 ) === array_intersect_key( $network['db']->course, iarf_instructor_projection( 0 ) ),
        'Network instructor ID clears all custom overrides'
    );
    iarf_instructor_check( ( $network['db']->enrollment_required_reads > 0 ? 2 : 1 ) === $network['db']->enrollment_reads && 1 === $network['db']->enrollment_inserts, 'Network contributor access synchronization remains active' );
    iarf_instructor_check( $network['metrics']['get_userdata'] > 0 && $network['metrics']['xprofile'] > 0 && $network['metrics']['avatar'] > 0, 'Network profile providers remain in the existing formatter' );

    $empty = iarf_instructor_run( [], [] );
    iarf_instructor_expect_success( $empty, 'empty contributor projection' );
    iarf_instructor_check(
        iarf_instructor_projection( 0 ) === array_intersect_key( $empty['db']->course, iarf_instructor_projection( 0 ) ),
        'empty contributor roster clears all four legacy fields'
    );

    $provider = iarf_instructor_run(
        [ 'provider_exception' => true ],
        [ [ 'library_author_id' => 44, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_failure( $provider, 'Fixture provider failure.', 'provider exception' );
    iarf_instructor_check( 1 === $provider['metrics']['get_userdata'], 'provider exception reaches the existing formatter catch' );
    iarf_instructor_check( 0 === $provider['db']->projection_update_calls, 'provider exception stops before projection update' );
}

function iarf_instructor_run_repair_cases(): void {
    $clears_stale = iarf_instructor_run(
        [ 'stale_before_roster_read' => true ],
        [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_success( $clears_stale, 'required roster read after stale diagnostic' );
    iarf_instructor_check( isset( $clears_stale['db']->roster_diagnostic_at_entry[0] ) && '' === $clears_stale['db']->roster_diagnostic_at_entry[0], 'required roster read clears last_error before querying' );
    $roster_query = array_values(
        array_filter(
            $clears_stale['db']->prepared,
            static fn ( array $entry ): bool => 'course_contributor_select' === $entry['shape']
        )
    );
    iarf_instructor_check(
        2 === count( $roster_query )
            && [ 7 ] === $roster_query[0]['bindings']
            && [ 7 ] === $roster_query[1]['bindings'],
        'projection and subsequent sync reads each request exactly the selected course'
    );
    iarf_instructor_check( 1 === $clears_stale['db']->projection_readback_calls, 'successful projection performs stored-row readback' );
    iarf_instructor_check( 1 === count( array_filter( $clears_stale['db']->query_records, static fn( array $record ): bool => 'course_stamp' === $record['shape'] ) ), 'changed projection stamps updated_at once' );

	$unchanged_projection = iarf_instructor_projection( 0, 'Custom One', 'Biography One', 'https://example.test/uploads/authors/fixture-111.jpg' );
    $unchanged = iarf_instructor_run(
        [ 'native_zero_update' => true, 'initial_projection' => $unchanged_projection ],
        [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_success( $unchanged, 'unchanged native update result' );
    iarf_instructor_check( [ 0 ] === $unchanged['db']->projection_update_results, 'unchanged native projection returns zero affected rows' );
    iarf_instructor_check( 0 === count( array_filter( $unchanged['db']->query_records, static fn( array $record ): bool => 'course_stamp' === $record['shape'] ) ), 'unchanged native projection writes no updated_at stamp' );
    iarf_instructor_check( 1 === $unchanged['db']->projection_readback_calls, 'zero affected rows still require readback' );

    $roster_null = iarf_instructor_run(
        [ 'roster_failure' => 'null' ],
        [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_failure( $roster_null, 'Could not read course contributors.', 'null required roster result' );
    iarf_instructor_check( 1 === $roster_null['db']->roster_reads && 0 === $roster_null['metrics']['formatted_rows'], 'null required roster stops before formatting' );
    iarf_instructor_check( 0 === $roster_null['db']->projection_update_calls, 'null required roster stops before projection update' );

    $roster_diagnostic = iarf_instructor_run(
        [ 'roster_failure' => 'diagnostic_array' ],
        [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_failure( $roster_diagnostic, 'Could not read course contributors.', 'diagnostic roster array' );
    iarf_instructor_check( 1 === $roster_diagnostic['db']->roster_reads && 0 === $roster_diagnostic['metrics']['formatted_rows'], 'diagnostic roster array stops before formatting' );
    iarf_instructor_check( 0 === $roster_diagnostic['db']->projection_update_calls, 'diagnostic roster array stops before projection update' );

    foreach (
        [
            [ 'config' => [ 'update_false' => true ], 'label' => 'false projection update' ],
            [ 'config' => [ 'update_error' => true ], 'label' => 'diagnostic projection update' ],
        ] as $case
    ) {
        $run = iarf_instructor_run(
            $case['config'],
            [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
        );
        iarf_instructor_expect_failure( $run, 'Could not update the course instructor.', $case['label'] );
        iarf_instructor_check( 1 === $run['db']->projection_update_calls, $case['label'] . ' checks the write result' );
        iarf_instructor_check( 0 === $run['db']->projection_readback_calls, $case['label'] . ' stops before readback' );
    }

    foreach (
        [
            [ 'mode' => 'error', 'label' => 'failed projection readback' ],
            [ 'mode' => 'absent', 'label' => 'absent projection row' ],
            [ 'mode' => 'mismatch', 'label' => 'mismatching projection row' ],
            [ 'mode' => 'silent_zero_drop', 'label' => 'silently dropped zero update' ],
        ] as $case
    ) {
        $config = 'silent_zero_drop' === $case['mode']
            ? [ 'silent_zero_drop' => true ]
            : [ 'readback' => $case['mode'] ];
        $run = iarf_instructor_run(
            $config,
            [ [ 'library_author_id' => 11, 'role' => 'instructor', 'sort_order' => 0 ] ]
        );
        iarf_instructor_expect_failure( $run, 'Could not verify the course instructor.', $case['label'] );
        iarf_instructor_check( 1 === $run['db']->projection_update_calls, $case['label'] . ' attempts the projection write' );
        iarf_instructor_check( 1 === $run['db']->projection_readback_calls, $case['label'] . ' performs readback' );
    }

    $owned_rollback = iarf_instructor_run(
        [ 'readback' => 'error' ],
        [ [ 'library_author_id' => 12, 'role' => 'instructor', 'sort_order' => 0 ] ]
    );
    iarf_instructor_expect_failure( $owned_rollback, 'Could not verify the course instructor.', 'owned projection rollback' );

    $borrowed = iarf_instructor_run(
        [ 'readback' => 'error' ],
        [ [ 'library_author_id' => 12, 'role' => 'instructor', 'sort_order' => 0 ] ],
        null,
        false,
        true
    );
    $borrowed_db = $borrowed['db'];
    iarf_instructor_check( is_wp_error( $borrowed['result'] ), 'borrowed projection failure returns WP_Error' );
    if ( is_wp_error( $borrowed['result'] ) ) {
        iarf_instructor_check( 'Could not verify the course instructor.' === $borrowed['result']->get_error_message(), 'borrowed projection failure keeps the finite error label' );
    }
    iarf_instructor_check( $borrowed_db->transaction_open, 'borrowed failure leaves the caller transaction pending' );
    iarf_instructor_check(
        [ [ 'command' => 'transaction_start', 'actor' => 'caller' ] ] === $borrowed_db->transaction_records,
        'borrowed save issues no transaction control'
    );
    iarf_instructor_check( 0 === $borrowed['metrics']['cache_clean_calls'] && 0 === $borrowed_db->enrollment_reads, 'borrowed failure skips post-save work' );
    iarf_instructor_check( $borrowed['before'] !== $borrowed_db->persisted_state(), 'borrowed transaction retains its tentative database changes' );
    $borrowed_db->query( 'ROLLBACK', 'caller' );
    iarf_instructor_check( ! $borrowed_db->transaction_open, 'caller rollback closes the borrowed transaction' );
    iarf_instructor_check( $borrowed['before'] === $borrowed_db->persisted_state(), 'caller rollback restores course and roster state' );
    iarf_instructor_check(
        [ 'caller', 'caller' ] === array_column( $borrowed_db->transaction_records, 'actor' ),
        'transaction completion remains caller-owned'
    );
}

$run_legacy = ! $repair_only;
$run_repair = ! $legacy_only;
if ( $run_legacy ) {
    iarf_instructor_run_legacy_cases();
}
if ( $run_repair ) {
    iarf_instructor_run_repair_cases();
}

if ( $GLOBALS['iarf_instructor_failures'] ) {
    fwrite(
        STDERR,
        'LMS instructor projection fixture failed (' . count( $GLOBALS['iarf_instructor_failures'] ) . ' of '
        . $GLOBALS['iarf_instructor_assertions'] . " assertions):\n- "
        . implode( "\n- ", $GLOBALS['iarf_instructor_failures'] )
        . "\n"
    );
    exit( 1 );
}

echo 'LMS instructor projection fixture passed: ' . $GLOBALS['iarf_instructor_assertions'] . " assertions.\n";
