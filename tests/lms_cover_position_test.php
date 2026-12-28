<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function get_current_user_id() { return 1; }
function absint( $value ): int { return abs( (int) $value ); }
// Fixture attachments are ordinary media-library files (not Network-protected), so the course image rule admits them.
function get_post_type( $id ) { return 'attachment'; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function get_post_field( $field, $id ) { return 1; }
function get_post_meta( $id, $key = '', $single = false ) { return ''; }
class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ): int { return abs( (int) $value ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
    function wp_kses_post( $value ): string { return (string) $value; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $value, $protocols = null ): string { return trim( (string) $value ); }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

$root = dirname( __DIR__ );
$course_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
$draft_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';
$projection_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
$routes_path = $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php';
$course = file_get_contents( $course_path );
$draft = file_get_contents( $draft_path );
$projection = file_get_contents( $projection_path );
$routes = file_get_contents( $routes_path );
if ( false === $course || false === $draft || false === $projection || false === $routes ) {
    fwrite( STDERR, "Cannot read LMS cover-position sources.\n" );
    exit( 1 );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php';
require_once $course_path;

function assert_cover_position( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS cover-position test failed: {$message}\n" );
        exit( 1 );
    }
}

// The validate calls below probe the recording-plan column through $wpdb,
// so the fake database and the localisation stand-in must be installed
// before the first validation, not after it.
if ( ! class_exists( 'IARF_LMS_Localization_Service' ) ) {
    class IARF_LMS_Localization_Service {
        public static $revision_error = null;
        public static int $stale_calls = 0;
        public static int $touch_calls = 0;

        public static function normalize_language( $value ): string { return strtolower( trim( (string) $value ) ); }
        public function assert_expected_revision( $course_id, $expected_revision, $lock_for_update = false ) {
            return self::$revision_error ?: true;
        }
        public function mark_stale_translations( $course_id ) { self::$stale_calls++; return true; }
        public function advance_course_revision( $course_id, $sync_state = 'dirty' ) { self::$touch_calls++; return 9; }
    }
}
if ( ! class_exists( 'LMS_Cover_Position_WPDB' ) ) {
    class LMS_Cover_Position_WPDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $autocommit = 1;
        public bool $error_suppression = false;
        public bool $transaction_open = false;
        public array $queries = [];
        public array $last_update = [];
        public object $current_course;
        private $diagnostic_code = null;
        private $pending_prepare = null;
        private $snapshot = null;

        public function __construct() {
            if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
        }

        public function suppress_errors( $suppress = true ): bool {
            $previous = $this->error_suppression;
            $this->error_suppression = (bool) $suppress;
            return $previous;
        }
        public function prepare( $sql, ...$arguments ): string {
            $bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
            $index = 0;
            $prepared = preg_replace_callback( '/%([dsfi])/', static function( array $match ) use ( $bindings, &$index ): string {
                if ( ! array_key_exists( $index, $bindings ) ) throw new RuntimeException( 'Missing fixture binding.' );
                $value = $bindings[$index++];
                if ( 'd' === $match[1] ) return (string) (int) $value;
                if ( 'f' === $match[1] ) return (string) (float) $value;
                if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
                return "'" . str_replace( "'", "''", (string) $value ) . "'";
            }, (string) $sql );
            if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) throw new RuntimeException( 'Malformed fixture preparation.' );
            $this->pending_prepare = $prepared;
            return $prepared;
        }
        private function consume( string $sql ): string {
            if ( ! is_string( $this->pending_prepare ) || $this->pending_prepare !== $sql ) throw new RuntimeException( 'Prepared query changed before execution.' );
            $this->pending_prepare = null;
            return $sql;
        }
        public function query( $sql ) {
            $this->last_error = '';
            $this->diagnostic_code = null;
            $sql = (string) $sql;
            if ( null !== $this->pending_prepare ) $sql = $this->consume( $sql );
            $this->queries[] = $sql;
            if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) return 0;
            if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
                if ( ! $this->transaction_open ) { $this->last_error = 'No transaction is active.'; $this->diagnostic_code = 1305; return false; }
                return 0;
            }
            if ( 'START TRANSACTION' === $sql ) {
                $this->snapshot = clone $this->current_course;
                $this->transaction_open = true;
                return 1;
            }
            if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
                $this->snapshot = null;
                $this->transaction_open = false;
                return 1;
            }
            if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
                if ( $this->snapshot ) $this->current_course = clone $this->snapshot;
                $this->snapshot = null;
                $this->transaction_open = false;
                return 1;
            }
            if ( 1 === preg_match( '/^UPDATE wp_iarf_lms_courses SET updated_at = UTC_TIMESTAMP\(\) WHERE id = \d+$/', $sql ) ) return 1;
            throw new RuntimeException( 'Unexpected fixture query: ' . $sql );
        }
        public function get_row( $sql ) {
            $this->last_error = '';
            $sql = (string) $sql;
            if ( 'SHOW ERRORS LIMIT 1' === $sql ) return null === $this->diagnostic_code ? [] : [ 'Code' => $this->diagnostic_code ];
            if ( null !== $this->pending_prepare ) $sql = $this->consume( $sql );
            return clone $this->current_course;
        }
        public function get_var( $sql ) {
            $sql = (string) $sql;
            if ( 'SELECT @@session.autocommit' === $sql ) return $this->autocommit;
            if ( null !== $this->pending_prepare ) $sql = $this->consume( $sql );
            if ( str_contains( $sql, 'SELECT library_sync_mode' ) ) return 'owned';
            // The fixture schema carries the recording-plan column, which the
            // course validation probes before accepting a new course.
            if ( str_contains( $sql, 'SHOW COLUMNS' ) && str_contains( $sql, "'recording_plan'" ) ) return 'recording_plan';
            return '';
        }
        public function get_results( $sql, $output = null ): array {
            $sql = $this->consume( (string) $sql );
            if ( ! str_contains( $sql, 'FROM information_schema.TABLES' ) ) throw new RuntimeException( 'Unexpected fixture result query.' );
            $names = [];
            if ( preg_match_all( "/'((?:''|[^'])*)'/", $sql, $matches ) ) {
                $names = array_map( static function( $value ): string { return str_replace( "''", "'", $value ); }, $matches[1] );
            }
            return array_map( static function( $name ): object { return (object) [ 'table_name' => $name, 'table_engine' => 'InnoDB' ]; }, $names );
        }
        public function update( $table, $data, $where ) { $this->last_update = $data; return 1; }
    }
}
if ( ! function_exists( 'do_action' ) ) {
    function do_action( $hook, ...$arguments ): void {}
}

$wpdb = new LMS_Cover_Position_WPDB();
$wpdb->current_course = (object) [
    'image_attachment_id' => 9,
    'image_thumbnail_path' => '',
    'image_url' => 'https://example.test/course-900x600.jpg',
];

$service = new IARF_Course_Service();
$validate = new ReflectionMethod( IARF_Course_Service::class, 'validate_course_params' );
$validate->setAccessible( true );
$prepare = new ReflectionMethod( IARF_Course_Service::class, 'prepare_course_data' );
$prepare->setAccessible( true );
$identity = new ReflectionMethod( IARF_Course_Service::class, 'course_image_identity' );
$identity->setAccessible( true );

assert_cover_position( true === $validate->invoke( $service, [ 'title' => 'Cover', 'image_position' => [ 'x' => 0, 'y' => 100 ] ], true ), 'valid boundary position was rejected' );
assert_cover_position( is_wp_error( $validate->invoke( $service, [ 'title' => 'Cover', 'image_position' => [ 'x' => 10, 'y' => 20, 'z' => 30 ] ], true ) ), 'extra image_position fields were accepted' );
foreach ( [ true, null, [], INF, -0.01, 100.01 ] as $invalid_x ) {
    $result = $validate->invoke( $service, [ 'title' => 'Cover', 'image_position' => [ 'x' => $invalid_x, 'y' => 50 ] ], false );
    assert_cover_position( is_wp_error( $result ) && 400 === $result->get_error_data()['status'], 'invalid x value was not rejected with HTTP 400' );
}
$prepared = $prepare->invoke( $service, [ 'image_position' => [ 'x' => 12.345, 'y' => 98.765 ] ] );
assert_cover_position( 12.35 === $prepared['image_position_x'] && 98.77 === $prepared['image_position_y'], 'position was not rounded to two decimals for persistence' );

assert_cover_position( [ 'attachment', 9 ] === $identity->invoke( $service, (object) [ 'image_attachment_id' => 9, 'image_url' => 'https://example.test/generated-a.jpg' ] ), 'positive attachment ID was not canonical image identity' );
assert_cover_position( [ 'attachment', 9 ] === $identity->invoke( $service, (object) [ 'image_attachment_id' => 9, 'image_url' => 'https://example.test/generated-b.jpg' ] ), 'generated URL changed the canonical attachment identity' );
assert_cover_position( [ 'thumbnail', 'covers/course-a.jpg' ] === $identity->invoke( $service, (object) [ 'image_thumbnail_path' => 'covers/course-a.jpg', 'image_url' => '' ] ), 'thumbnail path was not used when attachment ID was absent' );
assert_cover_position( [ 'url', 'https://example.test/course.jpg' ] === $identity->invoke( $service, (object) [ 'image_url' => 'https://example.test/course.jpg' ] ), 'URL was not used as the final image identity fallback' );

IARF_LMS_Localization_Service::$revision_error = new WP_Error( 'course_revision_conflict', 'changed', [ 'status' => 409 ] );
$conflict = $service->update_course( 42, [ 'expected_revision' => 1, 'image_position' => [ 'x' => 25, 'y' => 75 ] ] );
assert_cover_position( is_wp_error( $conflict ) && 409 === $conflict->get_error_data()['status'], 'expected-revision conflict was not returned' );
assert_cover_position( ! $wpdb->last_update, 'expected-revision conflict wrote course data' );
IARF_LMS_Localization_Service::$revision_error = null;

$wpdb->last_update = [];
$wpdb->current_course->image_attachment_id = 9;
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$reset = $service->update_course( 42, [ 'expected_revision' => 1, 'image_attachment_id' => 10 ] );
assert_cover_position( true === $reset && 50.0 === (float) $wpdb->last_update['image_position_x'] && 50.0 === (float) $wpdb->last_update['image_position_y'], 'image replacement did not reset the crop' );
assert_cover_position( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'image-only replacement marked text translations stale' );

$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$wpdb->last_update = [];
$explicit = $service->update_course( 42, [ 'expected_revision' => 2, 'image_attachment_id' => 11, 'image_position' => [ 'x' => 12.345, 'y' => 87.654 ] ] );
assert_cover_position( true === $explicit && 12.35 === (float) $wpdb->last_update['image_position_x'] && 87.65 === (float) $wpdb->last_update['image_position_y'], 'explicit crop was not honored during image replacement' );
assert_cover_position( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'image replacement with explicit position marked text translations stale' );

$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$wpdb->last_update = [];
$position_only = $service->update_course( 42, [ 'expected_revision' => 3, 'image_position' => [ 'x' => 33.333, 'y' => 66.666 ] ] );
assert_cover_position( true === $position_only && 33.33 === (float) $wpdb->last_update['image_position_x'], 'position-only update did not persist the normalized crop' );
assert_cover_position( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'position-only update marked text translations stale' );
assert_cover_position( IARF_LMS_Localization_Service::$touch_calls >= 3, 'position writes did not advance the course revision' );

$wpdb->last_update = [];
$same_attachment_url = $service->update_course( 42, [ 'expected_revision' => 4, 'image_url' => 'https://example.test/course-regenerated.jpg' ] );
assert_cover_position( true === $same_attachment_url && ! array_key_exists( 'image_position_x', $wpdb->last_update ), 'generated URL change with the same attachment did not preserve the crop' );

$hydrate = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'hydrate_course_image' );
$hydrate->setAccessible( true );
$projected = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [
    'image_url' => '',
    'image_position_x' => '-4',
    'image_position_y' => '125',
] );
assert_cover_position( [ 'x' => 0.0, 'y' => 100.0 ] === $projected->image_position, 'projection did not clamp stored position to 0..100' );
$legacy = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [ 'image_url' => '' ] );
assert_cover_position( [ 'x' => 50.0, 'y' => 50.0 ] === $legacy->image_position, 'legacy rows did not default to centered position' );

assert_cover_position( str_contains( $routes, "'image_position' => [" ) && str_contains( $routes, "'required' => [ 'x', 'y' ]" ) && str_contains( $routes, "'additionalProperties' => false" ) && str_contains( $routes, "'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ]" ), 'REST image_position schema is incomplete' );
assert_cover_position( str_contains( $draft, "assert_expected_revision( \$id, \$params['expected_revision'] ?? null, true )" ), 'course update does not fence writes with expected_revision' );
assert_cover_position( str_contains( $draft, 'cover_identity_changed && ! array_key_exists( \'image_position\', $params )' ) && str_contains( $draft, "'image_position_x'] = 50.00" ), 'image replacement reset is not guarded by explicit position' );
assert_cover_position( str_contains( $draft, 'catalogue_identity_changed && ! array_key_exists( \'catalogue_image_position\', $params )' ) && str_contains( $draft, "'catalogue_image_position_x'] = 50.00" ), 'catalogue image replacement reset is not guarded by explicit catalogue position' );
assert_cover_position( str_contains( $draft, 'if ( ! $media_only ) {' ) && str_contains( $draft, '$localization->mark_stale_translations( $id );' ), 'image/position-only updates do not skip translation staleness' );
assert_cover_position( str_contains( $projection, "foreach ( [ 'image_position_x', 'image_position_y' ] as \$field )" ) && str_contains( $projection, ': 50;' ), 'catalogue snapshots can retain the working crop when published snapshots omit position columns' );
assert_cover_position( substr_count( $projection, "'image_position'," ) >= 2, 'image_position was not retained in both translator/public allowlists' );

echo "LMS cover-position test passed.\n";
