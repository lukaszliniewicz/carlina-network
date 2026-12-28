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
if ( ! function_exists( 'attachment_url_to_postid' ) ) {
    function attachment_url_to_postid( $url ): int { return 0; }
}

$root = dirname( __DIR__ );
$course_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
$draft_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';
$projection_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
$media_path = $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php';
$routes_path = $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php';
$installer_path = $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
$migration_path = $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-migration-command.php';
$seo_path = $root . '/wp-content/plugins/iarf-network/inc/seo-handler.php';
$digest_path = $root . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';
$search_path = $root . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-courses.php';
foreach ( [ $course_path, $draft_path, $projection_path, $media_path, $routes_path, $installer_path, $migration_path, $seo_path, $digest_path, $search_path ] as $source_path ) {
    if ( ! is_readable( $source_path ) ) {
        fwrite( STDERR, "Cannot read {$source_path}.\n" );
        exit( 1 );
    }
}
$course_source = (string) file_get_contents( $course_path );
$draft_source = (string) file_get_contents( $draft_path );
$projection_source = (string) file_get_contents( $projection_path );
$media_source = (string) file_get_contents( $media_path );
$routes_source = (string) file_get_contents( $routes_path );
$installer_source = (string) file_get_contents( $installer_path );
$migration_source = (string) file_get_contents( $migration_path );
$seo_source = (string) file_get_contents( $seo_path );
$digest_source = (string) file_get_contents( $digest_path );
$search_source = (string) file_get_contents( $search_path );

class Catalogue_Image_WPDB_Double {
    public string $prefix = 'wp_';
    public string $last_error = '';

    public function prepare( $query, ...$args ) { return $query; }
    public function get_var( $query = '' ) { return 'recording_plan'; }
}

$GLOBALS['wpdb'] = new Catalogue_Image_WPDB_Double();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php';
require_once $media_path;
require_once $course_path;

function assert_catalogue_image( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS catalogue-image test failed: {$message}\n" );
        exit( 1 );
    }
}

$service = new IARF_Course_Service();
$validate = new ReflectionMethod( IARF_Course_Service::class, 'validate_course_params' );
$validate->setAccessible( true );
$prepare = new ReflectionMethod( IARF_Course_Service::class, 'prepare_course_data' );
$prepare->setAccessible( true );
$catalogue_identity = new ReflectionMethod( IARF_Course_Service::class, 'course_catalogue_image_identity' );
$catalogue_identity->setAccessible( true );

// 1. Strict finite 0..100 validation for the catalogue crop.
assert_catalogue_image( true === $validate->invoke( $service, [ 'title' => 'Card', 'catalogue_image_position' => [ 'x' => 0, 'y' => 100 ] ], true ), 'valid catalogue boundary position was rejected' );
assert_catalogue_image( true === $validate->invoke( $service, [ 'title' => 'Card', 'catalogue_image_position' => [ 'x' => '25', 'y' => '75' ] ], true ), 'numeric-string catalogue position was rejected' );
assert_catalogue_image( is_wp_error( $validate->invoke( $service, [ 'title' => 'Card', 'catalogue_image_position' => [ 'x' => 10 ] ], true ) ), 'catalogue position without y was accepted' );
assert_catalogue_image( is_wp_error( $validate->invoke( $service, [ 'title' => 'Card', 'catalogue_image_position' => [ 'x' => 10, 'y' => 20, 'z' => 30 ] ], true ) ), 'extra catalogue position fields were accepted' );
foreach ( [ true, null, [], INF, NAN, -0.01, 100.01 ] as $invalid ) {
    $result = $validate->invoke( $service, [ 'title' => 'Card', 'catalogue_image_position' => [ 'x' => $invalid, 'y' => 50 ] ], false );
    assert_catalogue_image( is_wp_error( $result ) && 'invalid_catalogue_image_position' === $result->get_error_code() && 400 === $result->get_error_data()['status'], 'invalid catalogue value was not rejected with HTTP 400' );
}
// Cover validation keeps its own error code.
$cover_invalid = $validate->invoke( $service, [ 'title' => 'Card', 'image_position' => [ 'x' => 101, 'y' => 50 ] ], false );
assert_catalogue_image( is_wp_error( $cover_invalid ) && 'invalid_image_position' === $cover_invalid->get_error_code(), 'cover position error code changed' );

// 2. Preparation maps, rounds, preserves omission, and clears explicitly.
$prepared = $prepare->invoke( $service, [ 'catalogue_image_position' => [ 'x' => 12.345, 'y' => 98.765 ] ] );
assert_catalogue_image( 12.35 === $prepared['catalogue_image_position_x'] && 98.77 === $prepared['catalogue_image_position_y'], 'catalogue position was not rounded to two decimals' );
$omitted = $prepare->invoke( $service, [ 'title' => 'Card' ] );
assert_catalogue_image( ! array_key_exists( 'catalogue_image_attachment_id', $omitted ) && ! array_key_exists( 'catalogue_image_url', $omitted ) && ! array_key_exists( 'catalogue_image_thumbnail_path', $omitted ) && ! array_key_exists( 'catalogue_image_position_x', $omitted ), 'omitted catalogue surface was not preserved as absent' );
$cleared = $prepare->invoke( $service, [ 'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => null, 'catalogue_image_thumbnail_path' => '' ] );
assert_catalogue_image( 0 === $cleared['catalogue_image_attachment_id'] && '' === $cleared['catalogue_image_url'] && '' === $cleared['catalogue_image_thumbnail_path'], 'explicit catalogue clear was not mapped to empty identity' );

// 3. Catalogue identity prefers attachment, then thumbnail, then URL; empty means unset fallback.
assert_catalogue_image( [ 'attachment', 7 ] === $catalogue_identity->invoke( $service, (object) [ 'catalogue_image_attachment_id' => 7, 'catalogue_image_url' => 'https://example.test/other.jpg' ] ), 'catalogue attachment ID was not canonical identity' );
assert_catalogue_image( [ 'thumbnail', 'cards/a.jpg' ] === $catalogue_identity->invoke( $service, (object) [ 'catalogue_image_thumbnail_path' => 'cards/a.jpg' ] ), 'catalogue thumbnail path was not used without attachment ID' );
assert_catalogue_image( [ 'url', 'https://example.test/card.jpg' ] === $catalogue_identity->invoke( $service, (object) [ 'catalogue_image_url' => 'https://example.test/card.jpg' ] ), 'catalogue URL was not the final identity fallback' );
assert_catalogue_image( [ 'unset', '' ] === $catalogue_identity->invoke( $service, (object) [ 'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'catalogue_image_thumbnail_path' => '' ] ), 'empty catalogue triple was not reported as unset' );

if ( ! class_exists( 'IARF_LMS_Localization_Service' ) ) {
    class IARF_LMS_Localization_Service {
        public static $revision_error = null;
        public static int $stale_calls = 0;
        public static int $touch_calls = 0;

        public static function normalize_language( $value ): string { return strtolower( trim( (string) $value ) ); }
        public function assert_expected_revision( $course_id, $expected_revision, $lock_for_update = false ) {
			$GLOBALS['catalogue_write_events'][] = 'revision_fence';
            return self::$revision_error ?: true;
        }
        public function mark_stale_translations( $course_id ) { self::$stale_calls++; return true; }
        public function advance_course_revision( $course_id, $sync_state = 'dirty' ) { self::$touch_calls++; return 9; }
    }
}
if ( ! class_exists( 'LMS_Catalogue_Image_WPDB' ) ) {
    class LMS_Catalogue_Image_WPDB {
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
			if ( false !== strpos( (string) $sql, 'library_sync_mode' ) ) {
				if ( 'SELECT library_sync_mode FROM %i WHERE id = %d FOR UPDATE' !== $sql || array( 'wp_iarf_lms_courses', 42 ) !== $bindings ) {
					throw new RuntimeException( 'Unexpected library sync mode lock preparation.' );
				}
			}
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
			if ( null !== $this->pending_prepare ) {
				$sql = $this->consume( $sql );
				if ( false !== strpos( $sql, 'library_sync_mode' ) ) {
					if ( 'SELECT library_sync_mode FROM `wp_iarf_lms_courses` WHERE id = 42 FOR UPDATE' !== $sql ) {
						throw new RuntimeException( 'Unexpected library sync mode lock read.' );
					}
					if ( ! $this->transaction_open ) {
						throw new RuntimeException( 'Library sync mode lock escaped the active transaction.' );
					}
					$GLOBALS['catalogue_write_events'][] = 'library_sync_mode_lock';
					return $this->current_course->library_sync_mode ?? null;
				}
			}
			if ( false !== strpos( $sql, 'library_sync_mode' ) ) {
				throw new RuntimeException( 'Library sync mode lock read was not prepared.' );
			}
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
		/**
		 * Record the fixture course update.
		 *
		 * @param mixed $table Table name.
		 * @param array $data Update data.
		 * @param array $where Matching criteria.
		 * @return int Number of affected rows.
		 */
		public function update( $table, $data, $where ) {
			$this->last_update = $data;
			unset( $table, $where );
			$GLOBALS['catalogue_write_events'][] = 'image_update';
			return 1;
		}
    }
}
if ( ! function_exists( 'do_action' ) ) {
    function do_action( $hook, ...$arguments ): void {}
}

$GLOBALS['catalogue_write_events'] = array();

$wpdb = new LMS_Catalogue_Image_WPDB();
$wpdb->current_course = (object) [
    'image_attachment_id' => 9,
    'image_thumbnail_path' => '',
    'image_url' => 'https://example.test/cover.jpg',
    'catalogue_image_attachment_id' => 5,
    'catalogue_image_thumbnail_path' => '',
    'catalogue_image_url' => '',
];
$wpdb->current_course->id                = 42;
$wpdb->current_course->library_sync_mode = 'owned';

function reset_catalogue_fixture( $wpdb ): void {
    $wpdb->last_update = [];
	array_splice( $GLOBALS['catalogue_write_events'], 0 );
    $wpdb->current_course->image_attachment_id = 9;
    $wpdb->current_course->catalogue_image_attachment_id = 5;
    IARF_LMS_Localization_Service::$revision_error = null;
}

// 4. Revision fencing still guards catalogue writes.
reset_catalogue_fixture( $wpdb );
IARF_LMS_Localization_Service::$revision_error = new WP_Error( 'course_revision_conflict', 'changed', [ 'status' => 409 ] );
$conflict = $service->update_course( 42, [ 'expected_revision' => 1, 'catalogue_image_position' => [ 'x' => 25, 'y' => 75 ] ] );
assert_catalogue_image( is_wp_error( $conflict ) && 409 === $conflict->get_error_data()['status'], 'expected-revision conflict was not returned for catalogue writes' );
assert_catalogue_image( ! $wpdb->last_update, 'expected-revision conflict wrote course data' );

// 5. A cover image change resets only the cover crop.
reset_catalogue_fixture( $wpdb );
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$touch_before = IARF_LMS_Localization_Service::$touch_calls;
$cover_change = $service->update_course( 42, [ 'expected_revision' => 1, 'image_attachment_id' => 10 ] );
assert_catalogue_image( true === $cover_change, 'cover image change failed' );
assert_catalogue_image( 50.0 === (float) $wpdb->last_update['image_position_x'] && 50.0 === (float) $wpdb->last_update['image_position_y'], 'cover image change did not reset the cover crop' );
assert_catalogue_image( ! array_key_exists( 'catalogue_image_position_x', $wpdb->last_update ) && ! array_key_exists( 'catalogue_image_position_y', $wpdb->last_update ), 'cover image change disturbed the catalogue crop' );
assert_catalogue_image( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'cover image-only change marked translations stale' );
assert_catalogue_image( IARF_LMS_Localization_Service::$touch_calls > $touch_before, 'cover image-only change did not advance the revision' );
$revision_fence_index = array_search( 'revision_fence', $GLOBALS['catalogue_write_events'], true );
$mode_lock_index      = array_search( 'library_sync_mode_lock', $GLOBALS['catalogue_write_events'], true );
$image_update_index   = array_search( 'image_update', $GLOBALS['catalogue_write_events'], true );
assert_catalogue_image( is_int( $revision_fence_index ) && is_int( $mode_lock_index ) && is_int( $image_update_index ) && $revision_fence_index < $mode_lock_index && $mode_lock_index < $image_update_index, 'library sync mode lock did not follow the revision fence and precede the image update' );

// 6. A catalogue image change resets only the catalogue crop.
reset_catalogue_fixture( $wpdb );
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$catalogue_change = $service->update_course( 42, [ 'expected_revision' => 2, 'catalogue_image_attachment_id' => 6 ] );
assert_catalogue_image( true === $catalogue_change, 'catalogue image change failed' );
assert_catalogue_image( 50.0 === (float) $wpdb->last_update['catalogue_image_position_x'] && 50.0 === (float) $wpdb->last_update['catalogue_image_position_y'], 'catalogue image change did not reset the catalogue crop' );
assert_catalogue_image( ! array_key_exists( 'image_position_x', $wpdb->last_update ) && ! array_key_exists( 'image_position_y', $wpdb->last_update ), 'catalogue image change disturbed the cover crop' );
assert_catalogue_image( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'catalogue image-only change marked translations stale' );

// 7. Explicit catalogue crop is honored alongside a catalogue image change.
reset_catalogue_fixture( $wpdb );
$explicit = $service->update_course( 42, [ 'expected_revision' => 3, 'catalogue_image_attachment_id' => 6, 'catalogue_image_position' => [ 'x' => 11.111, 'y' => 22.222 ] ] );
assert_catalogue_image( true === $explicit && 11.11 === (float) $wpdb->last_update['catalogue_image_position_x'] && 22.22 === (float) $wpdb->last_update['catalogue_image_position_y'], 'explicit catalogue crop was not honored' );
assert_catalogue_image( ! array_key_exists( 'image_position_x', $wpdb->last_update ), 'explicit catalogue write disturbed the cover crop' );

// 8. Catalogue position-only writes persist without staleness.
reset_catalogue_fixture( $wpdb );
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$position_only = $service->update_course( 42, [ 'expected_revision' => 4, 'catalogue_image_position' => [ 'x' => 33.333, 'y' => 66.666 ] ] );
assert_catalogue_image( true === $position_only && 33.33 === (float) $wpdb->last_update['catalogue_image_position_x'], 'catalogue position-only update did not persist' );
assert_catalogue_image( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'catalogue position-only update marked translations stale' );

// 9. Explicit clear returns to the cover fallback and resets the catalogue crop.
reset_catalogue_fixture( $wpdb );
$clear = $service->update_course( 42, [ 'expected_revision' => 5, 'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'catalogue_image_thumbnail_path' => '' ] );
assert_catalogue_image( true === $clear, 'catalogue clear failed' );
assert_catalogue_image( 0 === $wpdb->last_update['catalogue_image_attachment_id'] && '' === $wpdb->last_update['catalogue_image_url'], 'catalogue clear did not persist the empty identity' );
assert_catalogue_image( 50.0 === (float) $wpdb->last_update['catalogue_image_position_x'], 'catalogue clear did not reset the catalogue crop' );
assert_catalogue_image( ! array_key_exists( 'image_position_x', $wpdb->last_update ), 'catalogue clear disturbed the cover crop' );

// 10. Ordinary content changes still mark translations stale.
reset_catalogue_fixture( $wpdb );
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$content_change = $service->update_course( 42, [ 'expected_revision' => 6, 'title' => 'New title' ] );
assert_catalogue_image( true === $content_change, 'content update failed' );
assert_catalogue_image( IARF_LMS_Localization_Service::$stale_calls > $stale_before, 'content update skipped translation staleness' );

// 11. Projection: unset catalogue reuses the cover image with an independent crop copy.
$hydrate = new ReflectionMethod( IARF_LMS_Course_Projection_Service::class, 'hydrate_course_image' );
$hydrate->setAccessible( true );
$fallback = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [
    'title' => 'Course',
    'image_url' => 'https://example.test/cover.jpg',
    'image_position_x' => 20,
    'image_position_y' => 80,
    'catalogue_image_attachment_id' => 0,
    'catalogue_image_thumbnail_path' => '',
    'catalogue_image_url' => '',
    'catalogue_image_position_x' => 30,
    'catalogue_image_position_y' => 70,
] );
assert_catalogue_image( [ 'x' => 20.0, 'y' => 80.0 ] === $fallback->image_position, 'cover crop was not projected' );
assert_catalogue_image( [ 'x' => 30.0, 'y' => 70.0 ] === $fallback->catalogue_image_position, 'catalogue crop was not projected independently' );
assert_catalogue_image( true === $fallback->catalogue_image_uses_cover, 'unset catalogue image was not flagged as cover fallback' );
assert_catalogue_image( $fallback->catalogue_image_url === $fallback->image_url, 'unset catalogue image did not reuse the cover image' );
assert_catalogue_image( $fallback->catalogue_image_position !== $fallback->image_position || $fallback->catalogue_image_position == [ 'x' => 30.0, 'y' => 70.0 ], 'catalogue crop shared the cover crop values' );

// 12. Projection: a separate catalogue image projects on its own delivery.
$separate = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [
    'title' => 'Course',
    'image_url' => 'https://example.test/cover.jpg',
    'image_position_x' => 20,
    'image_position_y' => 80,
    'catalogue_image_attachment_id' => 0,
    'catalogue_image_thumbnail_path' => '',
    'catalogue_image_url' => 'https://example.test/card.jpg',
    'catalogue_image_position_x' => 30,
    'catalogue_image_position_y' => 70,
] );
assert_catalogue_image( false === $separate->catalogue_image_uses_cover, 'separate catalogue image was flagged as cover fallback' );
assert_catalogue_image( 'https://example.test/card.jpg' === $separate->catalogue_image_url, 'separate catalogue image URL was not projected' );
assert_catalogue_image( 'https://example.test/cover.jpg' === $separate->image_url, 'separate catalogue image disturbed the cover delivery' );
assert_catalogue_image( [ 'x' => 30.0, 'y' => 70.0 ] === $separate->catalogue_image_position, 'separate catalogue crop was not projected' );

// 13. Projection: rows without stored catalogue crops retain the cover appearance.
$legacy_row = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [
    'title' => 'Course',
    'image_url' => 'https://example.test/cover.jpg',
    'image_position_x' => 20,
    'image_position_y' => 80,
] );
assert_catalogue_image( [ 'x' => 20.0, 'y' => 80.0 ] === $legacy_row->catalogue_image_position, 'pre-scope rows did not retain the cover appearance for catalogue cards' );

// 14. Projection: catalogue crops clamp to 0..100.
$clamped = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [
    'title' => 'Course',
    'image_url' => '',
    'catalogue_image_position_x' => '250',
    'catalogue_image_position_y' => '-30',
] );
assert_catalogue_image( [ 'x' => 100.0, 'y' => 0.0 ] === $clamped->catalogue_image_position, 'catalogue crop was not clamped to 0..100' );

// 15. Published snapshot isolation: catalogue fields overlay from the snapshot,
// with legacy snapshots defaulting from their own cover crop, never the draft.
assert_catalogue_image( str_contains( $projection_source, "'catalogue_image_url', 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path'" ), 'published snapshots do not overlay catalogue image identity' );
assert_catalogue_image( str_contains( $projection_source, "\$catalogue_field = 'catalogue_image_position_' . \$axis;" ), 'published snapshots do not overlay catalogue crops' );
assert_catalogue_image( str_contains( $projection_source, "\$snapshot['course']['image_position_' . \$axis]" ), 'legacy snapshots do not default the catalogue crop from their own cover crop' );
assert_catalogue_image( str_contains( $projection_source, 'never from the working draft' ), 'snapshot isolation rationale is undocumented' );

// 16. Catalogue delivery goes through the authorized media service with cover fallback.
assert_catalogue_image( substr_count( $projection_source, 'resolve_course_image_delivery(' ) >= 3, 'catalogue delivery does not reuse the canonical resolver' );
assert_catalogue_image( str_contains( $projection_source, "'' !== \$resolved['url'] ? \$resolved : \$cover" ), 'undeliverable catalogue images do not fall back to the cover' );

// 17. Media registry: catalogue working/published references with matching visibility.
assert_catalogue_image( str_contains( $media_source, "const CATALOGUE_WORKING_ROLE = 'image_catalogue_working'" ), 'catalogue working role is missing' );
assert_catalogue_image( str_contains( $media_source, "const CATALOGUE_PUBLISHED_ROLE = 'image_catalogue_published'" ), 'catalogue published role is missing' );
assert_catalogue_image( preg_match( "/CATALOGUE_WORKING_ROLE,[\\s\\S]{0,180}'visibility'\\s*=>\\s*'user_private'/", $media_source ) === 1, 'catalogue working references are not private' );
assert_catalogue_image( preg_match( "/CATALOGUE_PUBLISHED_ROLE,[\\s\\S]{0,180}'visibility'\\s*=>\\s*'public'/", $media_source ) === 1, 'catalogue published references are not public' );
assert_catalogue_image( str_contains( $media_source, "\$payload['course']['catalogue_image_attachment_id']" ), 'published catalogue identity does not come from the immutable revision payload' );

// 18. REST schema exposes the catalogue contract with revision fencing.
assert_catalogue_image( str_contains( $routes_source, "'catalogue_image_url'" ) && str_contains( $routes_source, "'catalogue_image_attachment_id'" ) && str_contains( $routes_source, "'catalogue_image_thumbnail_path'" ) && str_contains( $routes_source, "'catalogue_image_position' => [" ), 'REST catalogue schema is incomplete' );
assert_catalogue_image( str_contains( $routes_source, "'expected_revision']['required'] = true" ) || str_contains( $routes_source, "['expected_revision']['required'] = true" ), 'course updates lost expected_revision fencing' );

// 19. Controlled migration: additive columns, one-time backfill, no web DDL,
// installer scope still pinned at 1.14.0 for the narrow migration.
assert_catalogue_image( str_contains( $installer_source, "private const DB_VERSION = '1.14.0'" ), 'installer scope moved off the pinned 1.14.0' );
assert_catalogue_image( str_contains( $installer_source, 'catalogue_image_position_x decimal(5,2) DEFAULT 50.00 NOT NULL' ), 'fresh installs lack catalogue crop columns' );
assert_catalogue_image( str_contains( $installer_source, 'catalogue_image_attachment_id bigint(20) DEFAULT 0' ), 'fresh installs lack the catalogue attachment column' );
assert_catalogue_image( str_contains( $installer_source, 'ensure_catalogue_image_schema()' ) && str_contains( $installer_source, 'backfill_catalogue_image_positions()' ), 'controlled upgrade does not verify and backfill catalogue columns' );
assert_catalogue_image( str_contains( $installer_source, 'END, catalogue_image_position_x = image_position_x,' ), 'backfill does not initialize catalogue crops from the legacy cover crop' );
assert_catalogue_image( str_contains( $installer_source, 'iarf_lms_catalogue_image_schema_version' ), 'catalogue scope lacks its own schema marker' );
assert_catalogue_image( str_contains( $migration_source, "'missing_catalogue_columns' => \$missing_catalogue_columns" ) && str_contains( $migration_source, '! $missing_catalogue_columns' ), 'full migration audit does not gate on catalogue columns' );

// 20. Catalogue surfaces render the catalogue delivery with legacy fallback.
assert_catalogue_image( str_contains( $seo_source, '$course->catalogue_image_url ?? $course->image_url' ), 'SSR catalogue does not prefer the catalogue image' );
assert_catalogue_image( str_contains( $seo_source, '$course->catalogue_image_position ?? $course->image_position' ), 'SSR catalogue does not prefer the catalogue crop' );
// Digest new-course cards render the immutable published snapshot (never
// the working draft); legacy snapshots fall back to their own cover fields.
assert_catalogue_image( str_contains( $digest_source, "\$snapshot_course['catalogue_image_url']" ), 'digest new-course cards do not prefer the snapshot catalogue image' );
assert_catalogue_image( str_contains( $digest_source, 'if ( null === $snapshot_course ) continue;' ), 'digest does not suppress courses without a published revision' );
assert_catalogue_image( str_contains( $search_source, '$course->catalogue_image_url' ), 'search results do not prefer the catalogue delivery' );

// 21. Create path initializes the catalogue crop from the cover crop.
assert_catalogue_image( str_contains( $course_source, "\$data['catalogue_image_position_x'] = \$data['image_position_x']" ), 'new courses do not initialize the catalogue crop from the cover crop' );
// No stale flags for media-only writes on either surface.
assert_catalogue_image( str_contains( $draft_source, 'if ( ! $media_only ) {' ), 'media-only writes do not skip translation staleness' );

// 22. Re-saving the identical cover identity preserves the catalogue crop.
reset_catalogue_fixture( $wpdb );
$stale_before = IARF_LMS_Localization_Service::$stale_calls;
$same_image = $service->update_course( 42, [ 'expected_revision' => 7, 'image_attachment_id' => 9, 'image_url' => 'https://example.test/cover.jpg' ] );
assert_catalogue_image( true === $same_image, 'same-image resave failed' );
assert_catalogue_image( ! array_key_exists( 'image_position_x', $wpdb->last_update ) && ! array_key_exists( 'catalogue_image_position_x', $wpdb->last_update ), 'same-image resave reset a crop' );
assert_catalogue_image( IARF_LMS_Localization_Service::$stale_calls === $stale_before, 'same-image resave marked translations stale' );

// 23. Preview grants table: exact additive shape in the controlled installer.
$installer_normalized = (string) preg_replace( '/\s+/', ' ', $installer_source );
assert_catalogue_image( str_contains( $installer_source, '$table_preview_grants' ), 'installer does not create the preview grants table' );
assert_catalogue_image( str_contains( $installer_normalized, 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT' ), 'preview grant id is not unsigned auto-increment' );
foreach ( [ 'course_id bigint(20) unsigned NOT NULL', 'user_id bigint(20) unsigned NOT NULL', 'granted_by bigint(20) unsigned NOT NULL', 'created_at datetime NOT NULL', 'expires_at datetime NOT NULL', 'revoked_at datetime DEFAULT NULL' ] as $column_shape ) {
    assert_catalogue_image( str_contains( $installer_normalized, $column_shape ), 'preview grant column shape missing: ' . $column_shape );
}
foreach ( [ 'UNIQUE KEY course_user (course_id, user_id)', 'KEY user_expiry (user_id, expires_at)', 'KEY course_expiry (course_id, expires_at)' ] as $key_shape ) {
    assert_catalogue_image( str_contains( $installer_normalized, $key_shape ), 'preview grant key missing: ' . $key_shape );
}
assert_catalogue_image( str_contains( $installer_source, "private const PREVIEW_ACCESS_SCHEMA_VERSION = '1.14.0'" ), 'preview scope marker moved off the pinned scope' );
assert_catalogue_image( str_contains( $installer_source, 'iarf_lms_preview_access_schema_version' ), 'preview scope lacks its standalone marker option' );
assert_catalogue_image( str_contains( $installer_source, 'ensure_preview_access_schema()' ), 'controlled upgrade does not verify the preview grants table' );

// 24. Backfill sentinel: the catalogue marker stamps immediately after
// backfill success, so an interrupted later upgrade step can never rerun
// the backfill and clobber explicit crops on retry.
assert_catalogue_image( preg_match( '/backfill_catalogue_image_positions\(\);[\s\S]{0,400}update_option\(\s*self::CATALOGUE_IMAGE_SCHEMA_OPTION/s', $installer_source ) === 1, 'catalogue marker does not stamp immediately after backfill success' );

// 25. Runtime: preview ensure fails closed, backfill issues the exact UPDATE.
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! class_exists( 'IARF_LMS_DB_Installer' ) ) {
    $GLOBALS['catalogue_installer_options'] = [];
    if ( ! function_exists( 'catalogue_test_get_option' ) ) {
        function get_option( $name, $default = false ) { return $GLOBALS['catalogue_installer_options'][$name] ?? $default; }
        function update_option( $name, $value, $autoload = null ) { $GLOBALS['catalogue_installer_options'][$name] = $value; return true; }
        function add_option( $name, $value, $autoload = null ) { if ( ! array_key_exists( $name, $GLOBALS['catalogue_installer_options'] ) ) $GLOBALS['catalogue_installer_options'][$name] = $value; return true; }
    }
    if ( ! class_exists( 'LMS_Catalogue_Installer_WPDB' ) ) {
        class LMS_Catalogue_Installer_WPDB {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public array $queries = [];
            public bool $table_exists = true;
            public array $columns = [ 'id', 'course_id', 'user_id', 'granted_by', 'created_at', 'expires_at', 'revoked_at' ];
            public array $key_names = [ 'PRIMARY', 'course_user', 'user_expiry', 'course_expiry' ];
            public bool $fail_query = false;

            public function prepare( $sql, ...$arguments ): string {
                foreach ( $arguments as $arg ) $sql = preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $sql, 1 );
                return (string) $sql;
            }
            public function get_var( $sql ) {
                if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $sql, $match ) ) return $this->table_exists ? $match[1] : null;
                return null;
            }
            public function get_col( $sql, $column = 0 ) {
                if ( str_contains( (string) $sql, 'SHOW COLUMNS' ) ) return $this->columns;
                return [];
            }
            public function get_results( $sql, $output = null ) {
                if ( str_contains( (string) $sql, 'SHOW INDEX' ) ) {
                    return array_map( static function ( $key ) { return [ 'Key_name' => $key ]; }, $this->key_names );
                }
                return [];
            }
            public function query( $sql ) {
                $this->queries[] = (string) $sql;
                if ( $this->fail_query ) { $this->last_error = 'Database unavailable.'; return false; }
                return 3;
            }
        }
    }
    require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
}
$installer_db = new LMS_Catalogue_Installer_WPDB();
$wpdb = $installer_db;
assert_catalogue_image( true === IARF_LMS_DB_Installer::ensure_preview_access_schema(), 'complete preview schema did not verify' );
$installer_db->table_exists = false;
$missing_table = IARF_LMS_DB_Installer::ensure_preview_access_schema();
assert_catalogue_image( is_wp_error( $missing_table ) && 'preview_access_schema_incomplete' === $missing_table->get_error_code(), 'missing preview table did not fail closed' );
$installer_db->table_exists = true;
$installer_db->columns = [ 'id', 'course_id', 'user_id' ];
$missing_column = IARF_LMS_DB_Installer::ensure_preview_access_schema();
assert_catalogue_image( is_wp_error( $missing_column ) && 'preview_access_schema_incomplete' === $missing_column->get_error_code(), 'missing preview column did not fail closed' );
$installer_db->columns = [ 'id', 'course_id', 'user_id', 'granted_by', 'created_at', 'expires_at', 'revoked_at' ];
$installer_db->key_names = [ 'PRIMARY', 'user_expiry' ];
$missing_key = IARF_LMS_DB_Installer::ensure_preview_access_schema();
assert_catalogue_image( is_wp_error( $missing_key ) && 'preview_access_schema_incomplete' === $missing_key->get_error_code(), 'missing preview uniqueness key did not fail closed' );
$installer_db->key_names = [ 'PRIMARY', 'course_user', 'user_expiry', 'course_expiry' ];
$backfill = IARF_LMS_DB_Installer::backfill_catalogue_image_positions();
assert_catalogue_image( true === $backfill, 'catalogue backfill failed on a healthy database' );
assert_catalogue_image( 1 === count( $installer_db->queries ) && str_contains( $installer_db->queries[0], 'END, catalogue_image_position_x = image_position_x,' ) && str_contains( $installer_db->queries[0], 'catalogue_image_position_y = image_position_y' ), 'backfill did not issue the exact crop initialization UPDATE' );
$installer_db->fail_query = true;
$backfill_failed = IARF_LMS_DB_Installer::backfill_catalogue_image_positions();
assert_catalogue_image( is_wp_error( $backfill_failed ) && 'catalogue_image_backfill_failed' === $backfill_failed->get_error_code(), 'failed backfill did not report instead of stamping the marker' );

echo "LMS catalogue-image test passed.\n";
