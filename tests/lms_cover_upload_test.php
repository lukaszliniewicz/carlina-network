<?php
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code; private string $message; private array $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->message = (string) $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id() { return $GLOBALS['actor']; }
function get_temp_dir() { return '/tmp/iarf-lms-cover-mcp-checks/'; }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function apply_filters( $name, $default ) {
    return 'iarf_image_import_max_bytes' === $name ? ( $GLOBALS['cover_import_limit'] ?? $default ) : $default;
}
function wp_schedule_single_event( $at, $hook, $args ) { $GLOBALS['scheduled'][] = [ $at, $hook, $args ]; return true; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $key, $GLOBALS['options'] ) ) return false;
    $GLOBALS['options'][$key] = $value; return true;
}
function update_option( $key, $value, $autoload = null ) {
    if ( ! array_key_exists( $key, $GLOBALS['options'] ) ) return false;
    if ( ! empty( $GLOBALS['fail_receipt'] ) && is_array( $value ) && ( $value['phase'] ?? '' ) === 'completed' ) return false;
    $GLOBALS['options'][$key] = $value; return true;
}
function delete_option( $key ) { unset( $GLOBALS['options'][$key] ); return true; }
class IARF_Image_Import_Service { const DEFAULT_MAX_BYTES = 8388608; }
class IARF_Course_Service {
    public static int $revision = 3;
    public function get_course_record( $id ) { return 5 === (int) $id ? (object) [ 'id' => 5, 'content_revision' => self::$revision ] : null; }
}
class IARF_LMS_Cover_Mutation_Service {
    public function __construct( $course_service ) {}
    public static function migration_pending_error() {
        return '1' === (string) get_option( 'iarf_lms_localization_migration_pending', '1' )
            ? new WP_Error( 'lms_migration_pending', 'LMS migration pending.', [ 'status' => 503 ] ) : null;
    }
    public function preflight( $course, $target, $syllabus, $revision ) {
        $migration_error = self::migration_pending_error();
        if ( is_wp_error( $migration_error ) ) return $migration_error;
        if ( $revision !== IARF_Course_Service::$revision ) return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
        if ( 'session_cover' === $target && $syllabus !== 8 ) return new WP_Error( 'foreign_syllabus_id', '', [ 'status' => 400 ] );
        return true;
    }
}
class CoverUploadImporter {
    public int $calls = 0;
    public array $inputs = [];
    public bool $fail = false;
    public bool $stale_once = false;
    public bool $advance_after_write = false;
    public bool $fail_readback = false;
    public bool $refuse = false;
    public function import( $course, $params, $actor ) {
        $this->calls++;
        $this->inputs[] = $params;
        if ( $this->stale_once ) {
            $this->stale_once = false;
            IARF_Course_Service::$revision++;
            return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
        }
        // Code, status and mime_type as image_import_invalid_type gives them (inc/services/class-image-import-service.php:612).
        if ( $this->refuse ) return new WP_Error( 'image_import_invalid_type', 'Supported image types are JPEG, PNG, GIF, WebP, and AVIF.', [ 'status' => 400, 'mime_type' => 'image/svg+xml' ] );
        if ( $this->fail ) return new WP_Error( 'write_failed', '', [ 'status' => 500 ] );
        if ( 'none' !== $params['assignment_target'] ) IARF_Course_Service::$revision++;
        $committed_revision = IARF_Course_Service::$revision;
        if ( $this->fail_readback ) return new WP_Error( 'course_cover_readback_failed', '', [ 'status' => 503, 'assignment_committed' => true,
            'reconciliation_required' => true, 'content_revision' => $committed_revision, 'attachment_id' => 201,
            'target' => $params['assignment_target'], 'course_id' => (int) $course ] );
        $assignment = 'none' === $params['assignment_target'] ? null : [ 'target' => $params['assignment_target'], 'assignment_committed' => true ];
        if ( is_array( $assignment ) && array_key_exists( 'image_fit', $params ) ) {
            $assignment['image_fit'] = $params['image_fit'];
            $assignment['effective_image_fit'] = $params['image_fit'] ?? 'contain';
            $assignment['requested_assignment'] = [ 'image_fit' => $params['image_fit'] ];
        }
        if ( is_array( $assignment ) && array_key_exists( 'header_layout', $params ) ) {
            $assignment['header_layout'] = $params['header_layout'];
            $assignment['effective_header_layout'] = $params['header_layout'] ?? 'immersive';
            $assignment['requested_assignment'] = array_merge( (array) ( $assignment['requested_assignment'] ?? [] ), [ 'header_layout' => $params['header_layout'] ] );
        }
        if ( $this->advance_after_write ) {
            IARF_Course_Service::$revision += 2;
            $assignment['observed_content_revision'] = IARF_Course_Service::$revision;
            $assignment['requested_assignment'] = [ 'attachment_id' => 201 ];
            $assignment['observed_state'] = [ 'attachment_id' => 202 ];
        }
        return [ 'attachment' => [ 'id' => 201 ], 'course' => [ 'content_revision' => $committed_revision ],
            'assignment' => $assignment,
            'source_checksum_sha256' => $params['checksum_sha256'], 'processed_checksum_sha256' => str_repeat( 'b', 64 ) ];
    }
}
final class CoverUploadLayout_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $ready = true;
    public function prepare( $sql, ...$args ) { return (string) $sql; }
    public function get_var( $sql ) { return $this->ready ? 'header_layout' : null; }
}
final class CoverUploadRequest implements ArrayAccess {
    private array $route; private array $body; private array $query; private string $bytes; private string $mime;
    public function __construct( $body = [], $route = [], $query = [], $bytes = '', $mime = 'image/png' ) {
        $this->body = $body; $this->route = $route + [ 'id' => 5 ]; $this->query = $query; $this->bytes = $bytes; $this->mime = $mime;
    }
    public function get_json_params() { return $this->body; }
    public function get_param( $key ) { return $this->query[$key] ?? null; }
    public function get_query_params() { return $this->query; }
    public function get_body() { return $this->bytes; }
    public function get_header( $name ) { return 'x-iarf-upload-token' === strtolower( $name ) ? ( $this->query['header_token'] ?? null ) : $this->mime; }
    public function offsetExists( $key ): bool { return isset( $this->route[$key] ); }
    public function offsetGet( $key ): mixed { return $this->route[$key] ?? null; }
    public function offsetSet( $key, $value ): void { $this->route[$key] = $value; }
    public function offsetUnset( $key ): void { unset( $this->route[$key] ); }
}
function cover_upload_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
function cover_upload_error( $value, $code ) { cover_upload_assert( is_wp_error( $value ) && $code === $value->get_error_code(), 'Expected ' . $code ); }
function cover_upload_token( $ticket ) { return $ticket['upload_headers']['X-IARF-Upload-Token'] ?? ''; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-upload-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-cover-upload-controller.php';
$GLOBALS['options'] = [ 'iarf_lms_localization_migration_pending' => '0' ]; $GLOBALS['scheduled'] = []; $GLOBALS['actor'] = 7;
$base = '/tmp/iarf-lms-cover-mcp-checks';
if ( ! is_dir( $base ) ) mkdir( $base, 0700, true );
$service_file = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-upload-service.php';
$probe_default_stage_dir = static function ( $wordpress_root, $blog_id, $simulated_uid = null ) use ( $service_file ) {
    $blog_stub = null === $blog_id ? '' : 'function get_current_blog_id() { return ' . (int) $blog_id . '; }';
    $uid_stub = null === $simulated_uid ? '' : 'function posix_geteuid() { return ' . (int) $simulated_uid . '; }';
    $program = 'define( "ABSPATH", ' . var_export( $wordpress_root, true ) . ' );'
        . $blog_stub
        . $uid_stub
        . 'require ' . var_export( $service_file, true ) . ';'
        . '$service = new IARF_LMS_Cover_Upload_Service( new stdClass(), new stdClass() );'
        . '$property = new ReflectionProperty( IARF_LMS_Cover_Upload_Service::class, "stage_dir" );'
        . '$property->setAccessible( true ); echo $property->getValue( $service );';
    $command = [ PHP_BINARY ];
    if ( null !== $simulated_uid && function_exists( 'posix_geteuid' ) ) {
        $command[] = '-d';
        $command[] = 'disable_functions=posix_geteuid';
    }
    $command[] = '-r';
    $command[] = $program;
    $process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
    cover_upload_assert( is_resource( $process ), 'Could not start isolated staging-path probe.' );
    fclose( $pipes[0] );
    $output = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
    $errors = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
    $status = proc_close( $process );
    cover_upload_assert( 0 === $status && '' !== trim( $output ) && '' === trim( $errors ), 'Staging-path probe failed: ' . trim( $errors ) );
    return trim( $output );
};
$identity_root = $base . '/identity-' . bin2hex( random_bytes( 8 ) );
$site_a = $identity_root . '/site-a';
$site_a_alias = $identity_root . '/site-a-alias';
$site_b = $identity_root . '/site-b';
mkdir( $site_a, 0700, true ); mkdir( $site_b, 0700, true );
cover_upload_assert( symlink( $site_a, $site_a_alias ), 'Could not create canonical-root probe alias.' );
$site_a_stage = $probe_default_stage_dir( $site_a . '/', 1 );
$same_site_stage = $probe_default_stage_dir( $site_a . '/', 1 );
$alias_stage = $probe_default_stage_dir( $site_a_alias . '/', 1 );
$other_blog_stage = $probe_default_stage_dir( $site_a . '/', 2 );
$other_site_stage = $probe_default_stage_dir( $site_b . '/', 1 );
$no_blog_stage = $probe_default_stage_dir( $site_a . '/', null );
$zero_blog_stage = $probe_default_stage_dir( $site_a . '/', 0 );
$missing_root = $probe_default_stage_dir( $identity_root . '/missing-root', 1 );
$same_missing_root = $probe_default_stage_dir( $identity_root . '/missing-root', 1 );
$other_uid_stage = $probe_default_stage_dir( $site_a . '/', 1, 12345 );
$another_uid_stage = $probe_default_stage_dir( $site_a . '/', 1, 12346 );
cover_upload_assert( $site_a_stage === $same_site_stage && $site_a_stage === $alias_stage,
    'Default staging path is not stable for the same canonical site identity.' );
cover_upload_assert( $site_a_stage !== $other_blog_stage && $site_a_stage !== $other_site_stage && $other_uid_stage !== $another_uid_stage
    && $no_blog_stage === $zero_blog_stage && $missing_root === $same_missing_root && $missing_root !== $site_a_stage,
    'Default staging path is shared across site, blog, or effective-user identities.' );
cover_upload_assert( dirname( $site_a_stage ) === rtrim( sys_get_temp_dir(), '/\\' )
    && 1 === preg_match( '/\Aiarf-lms-cover-staging-[a-f0-9]{64}\z/D', basename( $site_a_stage ) ),
    'Default staging path is not a separately namespaced top-level temp leaf.' );
unlink( $site_a_alias ); rmdir( $site_a ); rmdir( $site_b ); rmdir( $identity_root );
$stage = $base . '/stage-' . bin2hex( random_bytes( 8 ) );
$importer = new CoverUploadImporter();
$service = new IARF_LMS_Cover_Upload_Service( new IARF_Course_Service(), $importer, static fn( $course, $actor ) => 5 === $course && 7 === $actor, $stage );
$stage_dir_property = new ReflectionProperty( IARF_LMS_Cover_Upload_Service::class, 'stage_dir' );
$stage_dir_property->setAccessible( true );
cover_upload_assert( $stage === $stage_dir_property->getValue( $service ), 'Explicit staging directory behavior changed.' );
$controller = new IARF_LMS_Cover_Upload_Controller( static fn( $course, $actor ) => 5 === $course && 7 === $actor, $service );
$bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lWsAAAAASUVORK5CYII=' );
$params = [ 'assignment_target' => 'course_cover', 'expected_revision' => 3, 'file_name' => 'cover.png',
    'file_type' => 'image/png', 'file_size' => strlen( $bytes ), 'checksum_sha256' => hash( 'sha256', $bytes ), 'idempotency_key' => 'cover-1' ];
$schema = IARF_LMS_Cover_Upload_Controller::start_schema();
cover_upload_assert( 8388608 === $schema['properties']['file_size']['maximum'], 'Schema does not advertise the active import limit' );
$GLOBALS['cover_import_limit'] = 16777216;
cover_upload_assert( 16777216 === IARF_LMS_Cover_Upload_Controller::start_schema()['properties']['file_size']['maximum'], 'Schema ignores the configured import limit' );
$GLOBALS['cover_import_limit'] = 33554432;
cover_upload_assert( IARF_LMS_Cover_Upload_Service::MAX_BYTES === IARF_LMS_Cover_Upload_Controller::start_schema()['properties']['file_size']['maximum'], 'Schema exceeds the staging cap' );
unset( $GLOBALS['cover_import_limit'] );
$name_pattern = '#' . $schema['properties']['file_name']['pattern'] . '#D';
foreach ( [ 'cover.png', 'Quiet opening.png', 'Cover (2).jpg' ] as $name ) {
    cover_upload_assert( 1 === preg_match( $name_pattern, $name ), 'Schema rejects a valid basename' );
}
foreach ( [ ' ', 'path/cover.png', 'path\\cover.png', "cover.png\n" ] as $name ) {
    cover_upload_assert( 0 === preg_match( $name_pattern, $name ), 'Schema permits an invalid basename' );
    cover_upload_error( $service->start( 5, array_replace( $params, [ 'file_name' => $name ] ), 7 ), 'invalid_file_name' );
}
$key_pattern = '#' . $schema['properties']['idempotency_key']['pattern'] . '#D';
cover_upload_assert( 1 === preg_match( $key_pattern, 'cover:course-5.v1' ) && 0 === preg_match( $key_pattern, 'bad key' ), 'Schema key alphabet differs from execution' );
cover_upload_assert( in_array( 'expected_revision', $schema['oneOf'][0]['required'], true ) && in_array( 'syllabus_id', $schema['oneOf'][1]['required'], true ), 'Schema omits conditional assignment guards' );
cover_upload_assert( [ 'contain', 'cover', null ] === $schema['properties']['image_fit']['enum'], 'Staged schema does not expose nullable session fit' );
cover_upload_assert( [ 'immersive', 'split', null ] === $schema['properties']['header_layout']['enum'] && [ 'string', 'null' ] === $schema['properties']['header_layout']['type'], 'Staged schema does not expose nullable session header layout' );
cover_upload_assert( str_contains( $schema['properties']['assignment_target']['description'] ?? '', 'header_layout' ), 'Staged schema does not explain the session-only header layout' );
cover_upload_assert( count( $schema['oneOf'][0]['not']['anyOf'] ) === 3 && count( $schema['oneOf'][2]['not']['anyOf'] ) === 5, 'Staged schema permits image_fit or header_layout on a non-session target' );
cover_upload_error( $service->start( 5, $params, 9 ), 'forbidden' );
cover_upload_error( $service->start( 5, array_replace( $params, [ 'file_size' => 8388609 ] ), 7 ), 'invalid_file_size' );
cover_upload_error( $service->start( 5, array_replace( $params, [ 'file_type' => 'image/svg+xml' ] ), 7 ), 'invalid_file_type' );
cover_upload_error( $service->start( 5, array_replace( $params, [ 'image_fit' => 'cover' ] ), 7 ), 'image_fit_requires_session_cover' );
$wrong_layout = $service->start( 5, array_replace( $params, [ 'header_layout' => 'split' ] ), 7 );
cover_upload_error( $wrong_layout, 'header_layout_requires_session_cover' );
cover_upload_assert( 400 === $wrong_layout->get_error_data()['status'] && '/header_layout' === $wrong_layout->get_error_data()['path'], 'Wrong-target header_layout was not a 400 with its field path' );
$invalid_layout = $service->start( 5, array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8, 'header_layout' => 'fill' ] ), 7 );
cover_upload_error( $invalid_layout, 'invalid_session_header_layout' );
cover_upload_assert( 400 === $invalid_layout->get_error_data()['status'] && '/header_layout' === $invalid_layout->get_error_data()['path'], 'Invalid header_layout was not a 400 with its field path' );
cover_upload_error( $service->start( 5, array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 99 ] ), 7 ), 'foreign_syllabus_id' );
$ticket = $controller->start( new CoverUploadRequest( $params ) );
cover_upload_assert( ! is_wp_error( $ticket ) && strlen( cover_upload_token( $ticket ) ) === 64 && $ticket['expected_revision'] === 3, 'Start ticket missing' );
cover_upload_assert( ! str_contains( $ticket['upload_url'], cover_upload_token( $ticket ) ) && ! str_contains( $ticket['upload_url'], 'upload_token' ), 'Upload URL contains ticket' );
cover_upload_assert( str_contains( $ticket['upload_url'], '/iarf-lms/v1/courses/5/covers/uploads/' ), 'Ticket route namespace is wrong' );
$id = $ticket['upload_id']; $token = cover_upload_token( $ticket );
cover_upload_assert( ! str_contains( json_encode( $GLOBALS['options'] ), $token ), 'Raw token persisted' );
cover_upload_error( $service->start( 5, array_replace( $params, [ 'file_name' => 'other.png' ] ), 7 ), 'idempotency_conflict' );
$replay_ticket = $service->start( 5, $params, 7 );
cover_upload_assert( $replay_ticket['upload_id'] === $id && cover_upload_token( $replay_ticket ) !== $token, 'Start replay did not rotate token' );
cover_upload_error( $service->receive( 5, $id, $token, $bytes, 'image/png' ), 'invalid_upload_token' );
$token = cover_upload_token( $replay_ticket );
cover_upload_error( $service->receive( 5, $id, $token, $bytes, 'image/jpeg' ), 'upload_mime_mismatch' );
cover_upload_error( $service->receive( 5, $id, $token, $bytes . 'x', 'image/png' ), 'invalid_upload_size' );
$lock = 'iarf_lms_cover_upload_lock_' . $id;
$GLOBALS['options'][$lock] = [ 'owner' => 'other', 'created_at' => time() - 3600 ];
cover_upload_error( $service->receive( 5, $id, $token, $bytes, 'image/png' ), 'cover_upload_busy' );
cover_upload_assert( $GLOBALS['options'][$lock]['owner'] === 'other', 'Expired lock was stolen' );
unset( $GLOBALS['options'][$lock] );
cover_upload_error( $controller->receive( new CoverUploadRequest( [], [ 'upload_id' => $id ], [ 'upload_token' => $token ], $bytes ) ), 'invalid_upload_token' );
$received = $controller->receive( new CoverUploadRequest( [], [ 'upload_id' => $id ], [ 'header_token' => $token ], $bytes ) );
cover_upload_assert( $received['source_checksum_sha256'] === hash( 'sha256', $bytes ), 'PUT failed' );
cover_upload_assert( fileperms( $stage ) & 0777 && ( fileperms( $stage ) & 0777 ) === 0700, 'Stage directory permissions wrong' );
cover_upload_assert( ( fileperms( $stage . '/' . $id . '.bin' ) & 0777 ) === 0600, 'Stage file permissions wrong' );
cover_upload_assert( $service->receive( 5, $id, $token, $bytes, 'image/png' )['received'] === true, 'Identical PUT replay failed' );
cover_upload_error( $service->receive( 5, $id, $token, str_repeat( 'x', strlen( $bytes ) ), 'image/png' ), 'upload_bytes_conflict' );
cover_upload_error( $service->complete( 5, $id, 8 ), 'forbidden' );
cover_upload_error( $controller->complete( new CoverUploadRequest( [ 'upload_id' => $id, 'assignment_target' => 'none' ] ) ), 'invalid_upload_completion' );
IARF_Course_Service::$revision = 4;
cover_upload_error( $service->complete( 5, $id, 7 ), 'course_revision_conflict' );
cover_upload_assert( is_file( $stage . '/' . $id . '.bin' ) && $importer->calls === 0, 'Stale upload consumed bytes' );
IARF_Course_Service::$revision = 3;
$receipt = $controller->complete( new CoverUploadRequest( [ 'upload_id' => $id ] ) );
cover_upload_assert( $receipt['attachment_id'] === 201 && $receipt['content_revision'] === 4 && $receipt['source_checksum_sha256'] === hash( 'sha256', $bytes ), 'Completion receipt failed' );
cover_upload_assert( $receipt['processed_checksum_sha256'] === str_repeat( 'b', 64 ) && $importer->calls === 1 && ! is_file( $stage . '/' . $id . '.bin' ), 'Completion hash or cleanup failed' );
cover_upload_assert( true === $receipt['publication_required'] && 'The cover is on the working draft. Publish the course for learners to see it.' === $receipt['next_step'], 'Completion receipt does not say that publication is still required' );
cover_upload_assert( $importer->inputs[0]['idempotency_key'] === $id && $importer->inputs[0]['checksum_sha256'] === hash( 'sha256', $bytes ) && base64_decode( $importer->inputs[0]['content_base64'], true ) === $bytes, 'Importer did not receive exact staged bytes' );
cover_upload_assert( $service->complete( 5, $id, 7 ) === $receipt && $importer->calls === 1, 'Completion replay imported twice' );
cover_upload_assert( $service->cleanup( $id ) === false, 'Fresh receipt deleted' );
$assigned_marker = $base . '/assigned-' . bin2hex( random_bytes( 8 ) );
file_put_contents( $assigned_marker, 'retained' );
$state_key = 'iarf_lms_cover_upload_' . $id;
$GLOBALS['options'][$state_key]['receipt_expires_at'] = time() - 1;
cover_upload_assert( $service->cleanup( $id ) === true && ! isset( $GLOBALS['options'][$state_key] ), 'Expired receipt was not cleaned' );
cover_upload_assert( is_file( $assigned_marker ), 'Cleanup removed an assigned asset' );
unlink( $assigned_marker );
cover_upload_assert( $importer->calls === 1, 'Cleanup imported again' );

IARF_Course_Service::$revision = 4;
$params['expected_revision'] = 4; $params['idempotency_key'] = 'cover-2';
$second = $service->start( 5, $params, 7 );
$second_id = $second['upload_id'];
$GLOBALS['options']['iarf_lms_cover_upload_' . $second_id]['expires_at'] = time() - 1;
cover_upload_error( $service->receive( 5, $second_id, cover_upload_token( $second ), $bytes, 'image/png' ), 'cover_upload_expired' );
cover_upload_assert( $service->cleanup( $second_id ) === true, 'Expired unclaimed state not cleaned' );

$params['idempotency_key'] = 'cover-3';
$third = $service->start( 5, $params, 7 );
$third_id = $third['upload_id'];
$GLOBALS['options']['iarf_lms_cover_upload_' . $third_id]['params']['checksum_sha256'] = str_repeat( '0', 64 );
cover_upload_error( $service->receive( 5, $third_id, cover_upload_token( $third ), $bytes, 'image/png' ), 'upload_checksum_mismatch' );
$GLOBALS['options']['iarf_lms_cover_upload_' . $third_id]['params']['checksum_sha256'] = hash( 'sha256', $bytes );
$service->receive( 5, $third_id, cover_upload_token( $third ), $bytes, 'image/png' );
$importer->fail = true;
$uncertain = $service->complete( 5, $third_id, 7 );
cover_upload_error( $uncertain, 'cover_upload_reconciliation_required' );
cover_upload_assert( is_file( $stage . '/' . $third_id . '.bin' ) && $service->cleanup( $third_id ) === false, 'Uncertain import lost staged bytes' );
cover_upload_error( $service->complete( 5, $third_id, 7 ), 'cover_upload_reconciliation_required' );
$importer->fail = false;

$params['idempotency_key'] = 'cover-4';
$fourth = $service->start( 5, $params, 7 );
$fourth_id = $fourth['upload_id'];
$service->receive( 5, $fourth_id, cover_upload_token( $fourth ), $bytes, 'image/png' );
$GLOBALS['fail_receipt'] = true;
cover_upload_error( $service->complete( 5, $fourth_id, 7 ), 'cover_upload_reconciliation_required' );
cover_upload_assert( $service->cleanup( $fourth_id ) === false && is_file( $stage . '/' . $fourth_id . '.bin' ), 'Unsaved receipt lost reconciliation bytes' );
$GLOBALS['fail_receipt'] = false;

IARF_Course_Service::$revision = 5;
$params['expected_revision'] = 5; $params['idempotency_key'] = 'cover-5';
$fifth = $service->start( 5, $params, 7 );
$fifth_id = $fifth['upload_id'];
$service->receive( 5, $fifth_id, cover_upload_token( $fifth ), $bytes, 'image/png' );
$importer->stale_once = true;
cover_upload_error( $service->complete( 5, $fifth_id, 7 ), 'course_revision_conflict' );
cover_upload_assert( is_file( $stage . '/' . $fifth_id . '.bin' ) && $GLOBALS['options']['iarf_lms_cover_upload_' . $fifth_id]['phase'] === 'received', 'Raced stale assignment lost bytes' );
cover_upload_error( $service->complete( 5, $fifth_id, 7 ), 'course_revision_conflict' );
$GLOBALS['options']['iarf_lms_cover_upload_' . $fifth_id]['expires_at'] = time() - 1;
cover_upload_assert( $service->cleanup( $fifth_id ) === true && ! is_file( $stage . '/' . $fifth_id . '.bin' ), 'Expired received upload not cleaned' );

IARF_Course_Service::$revision = 10;
$params['expected_revision'] = 10; $params['idempotency_key'] = 'cover-advanced';
$advanced = $service->start( 5, $params, 7 );
$service->receive( 5, $advanced['upload_id'], cover_upload_token( $advanced ), $bytes, 'image/png' );
$importer->advance_after_write = true;
$advanced_receipt = $service->complete( 5, $advanced['upload_id'], 7 );
cover_upload_assert( 11 === $advanced_receipt['content_revision'] && 13 === $advanced_receipt['observed_content_revision']
    && true === $advanced_receipt['assignment_committed'] && 201 === $advanced_receipt['requested_assignment']['attachment_id']
    && 202 === $advanced_receipt['observed_state']['attachment_id'], 'Staged receipt lost committed or observed assignment evidence' );
$calls = $importer->calls;
cover_upload_assert( $service->complete( 5, $advanced['upload_id'], 7 ) === $advanced_receipt && $calls === $importer->calls,
    'Advanced staged receipt replay reimported or lost evidence' );
$importer->advance_after_write = false;
$params['expected_revision'] = 13; $params['idempotency_key'] = 'cover-committed-readback';
$committed_ticket = $service->start( 5, $params, 7 );
$service->receive( 5, $committed_ticket['upload_id'], cover_upload_token( $committed_ticket ), $bytes, 'image/png' );
$importer->fail_readback = true;
$committed_error = $service->complete( 5, $committed_ticket['upload_id'], 7 );
cover_upload_error( $committed_error, 'cover_upload_reconciliation_required' );
$data = $committed_error->get_error_data();
cover_upload_assert( true === $data['assignment_committed'] && 14 === $data['content_revision']
    && 201 === $data['attachment_id'] && false === $data['retryable'], 'Staged error lost confirmed assignment evidence' );
$calls = $importer->calls;
$replayed_error = $service->complete( 5, $committed_ticket['upload_id'], 7 );
cover_upload_assert( $replayed_error->get_error_data()['attachment_id'] === 201 && $replayed_error->get_error_data()['content_revision'] === 14
    && $calls === $importer->calls && false === $service->cleanup( $committed_ticket['upload_id'] ), 'Committed reconciliation replay lost evidence or reimported' );

// A frozen parent-session fit survives staging, import, receipt, and replay.
$importer->fail_readback = false;
$fit_params = array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'image_fit' => 'cover', 'idempotency_key' => 'cover-fit' ] );
$fit_ticket = $service->start( 5, $fit_params, 7 );
cover_upload_assert( ! is_wp_error( $fit_ticket ), 'Parent-session fit upload did not start' );
$service->receive( 5, $fit_ticket['upload_id'], cover_upload_token( $fit_ticket ), $bytes, 'image/png' );
$fit_receipt = $service->complete( 5, $fit_ticket['upload_id'], 7 );
$fit_import = $importer->inputs[array_key_last( $importer->inputs )];
cover_upload_assert( ! is_wp_error( $fit_receipt ) && 'cover' === $fit_import['image_fit']
    && 'cover' === $fit_receipt['image_fit'] && 'cover' === $fit_receipt['effective_image_fit'],
    'Staged import or compact receipt dropped the parent-session fit' );
$calls = $importer->calls;
cover_upload_assert( $service->complete( 5, $fit_ticket['upload_id'], 7 ) === $fit_receipt && $calls === $importer->calls,
    'Staged fit receipt replay reimported or lost its frozen fit' );
cover_upload_assert( ! array_key_exists( 'header_layout', $importer->inputs[0] ), 'Staged import invented a header_layout when it was omitted' );

// A frozen parent-session layout survives staging, import, receipt, and replay.
$layout_db = new CoverUploadLayout_DB();
$GLOBALS['wpdb'] = $layout_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$layout_params = array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'header_layout' => 'split', 'idempotency_key' => 'cover-layout' ] );
$layout_ticket = $service->start( 5, $layout_params, 7 );
cover_upload_assert( ! is_wp_error( $layout_ticket ), 'Parent-session layout upload did not start' );
$service->receive( 5, $layout_ticket['upload_id'], cover_upload_token( $layout_ticket ), $bytes, 'image/png' );
$layout_receipt = $service->complete( 5, $layout_ticket['upload_id'], 7 );
$layout_import = $importer->inputs[array_key_last( $importer->inputs )];
cover_upload_assert( ! is_wp_error( $layout_receipt ) && 'split' === $layout_import['header_layout']
    && 'split' === $layout_receipt['header_layout'] && 'split' === $layout_receipt['effective_header_layout'],
    'Staged import or compact receipt dropped the parent-session layout' );
$calls = $importer->calls;
cover_upload_assert( $service->complete( 5, $layout_ticket['upload_id'], 7 ) === $layout_receipt && $calls === $importer->calls,
    'Staged layout receipt replay reimported or lost its frozen layout' );

// An explicit null is carried through staging so completion clears the stored override.
$layout_null_params = array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'header_layout' => null, 'idempotency_key' => 'cover-layout-null' ] );
$layout_null_ticket = $service->start( 5, $layout_null_params, 7 );
cover_upload_assert( ! is_wp_error( $layout_null_ticket ), 'Null parent-session layout upload did not start' );
$service->receive( 5, $layout_null_ticket['upload_id'], cover_upload_token( $layout_null_ticket ), $bytes, 'image/png' );
$layout_null_receipt = $service->complete( 5, $layout_null_ticket['upload_id'], 7 );
$layout_null_import = $importer->inputs[array_key_last( $importer->inputs )];
cover_upload_assert( ! is_wp_error( $layout_null_receipt ) && array_key_exists( 'header_layout', $layout_null_import ) && null === $layout_null_import['header_layout']
    && null === $layout_null_receipt['header_layout'] && 'immersive' === $layout_null_receipt['effective_header_layout'],
    'Staged null layout was omitted instead of clearing the stored override' );

// Losing the column between start and completion refuses the assignment,
// keeps the staged bytes received, and never reaches the importer.
$layout_flip_params = array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'header_layout' => 'immersive', 'idempotency_key' => 'cover-layout-flip' ] );
$layout_flip_ticket = $service->start( 5, $layout_flip_params, 7 );
cover_upload_assert( ! is_wp_error( $layout_flip_ticket ), 'Layout gate-flip upload did not start with the column present' );
$service->receive( 5, $layout_flip_ticket['upload_id'], cover_upload_token( $layout_flip_ticket ), $bytes, 'image/png' );
$layout_db->ready = false;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$calls_before_layout_flip = $importer->calls;
$layout_flip_error = $service->complete( 5, $layout_flip_ticket['upload_id'], 7 );
cover_upload_error( $layout_flip_error, 'session_header_layout_schema_unavailable' );
cover_upload_assert( 503 === $layout_flip_error->get_error_data()['status'] && 'header_layout' === $layout_flip_error->get_error_data()['field']
    && $calls_before_layout_flip === $importer->calls
    && 'received' === $GLOBALS['options']['iarf_lms_cover_upload_' . $layout_flip_ticket['upload_id']]['phase'],
    'Missing layout column did not refuse staged completion before import' );
$layout_db->ready = true;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$layout_flip_receipt = $service->complete( 5, $layout_flip_ticket['upload_id'], 7 );
cover_upload_assert( ! is_wp_error( $layout_flip_receipt ) && 'immersive' === $layout_flip_receipt['header_layout'],
    'Staged layout completion did not succeed after the column returned' );

// A non-null layout is refused at start while the column is missing, before
// any ticket is created; a null write stays a no-op and may still start.
$layout_db->ready = false;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$upload_keys_before_layout_503 = count( array_filter( array_keys( $GLOBALS['options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) );
$layout_503 = $service->start( 5, array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'header_layout' => 'split', 'idempotency_key' => 'cover-layout-503' ] ), 7 );
cover_upload_error( $layout_503, 'session_header_layout_schema_unavailable' );
cover_upload_assert( 503 === $layout_503->get_error_data()['status'] && 'header_layout' === $layout_503->get_error_data()['field']
    && $upload_keys_before_layout_503 === count( array_filter( array_keys( $GLOBALS['options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) ),
    'Missing layout column did not refuse a non-null layout at staged start with 503' );
$layout_null_503_ticket = $service->start( 5, array_replace( $params, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$revision, 'header_layout' => null, 'idempotency_key' => 'cover-layout-null-503' ] ), 7 );
cover_upload_assert( ! is_wp_error( $layout_null_503_ticket ), 'A null layout was refused at staged start while the column is missing' );
unset( $GLOBALS['wpdb'] );
IARF_LMS_Session_Header_Layout_Schema::reset_cache();

// A migration gate that closes after start blocks new staged bytes without
// changing the ticket. Retrying after the gate opens works; read-only received
// and completed replays remain available while it is closed.
$flip_params = array_replace( $params, [ 'expected_revision' => IARF_Course_Service::$revision,
    'idempotency_key' => 'cover-gate-flip' ] );
$flip_ticket = $service->start( 5, $flip_params, 7 );
cover_upload_assert( ! is_wp_error( $flip_ticket ), 'Gate-flip upload did not start while migration was ready' );
$flip_id = $flip_ticket['upload_id'];
$flip_state_key = 'iarf_lms_cover_upload_' . $flip_id;
$flip_state_before = $GLOBALS['options'][$flip_state_key];
$flip_path = $stage . '/' . $flip_id . '.bin';
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '1';
$blocked_receive = $service->receive( 5, $flip_id, cover_upload_token( $flip_ticket ), $bytes, 'image/png' );
cover_upload_assert( is_wp_error( $blocked_receive ) && 'lms_migration_pending' === $blocked_receive->get_error_code()
    && 503 === $blocked_receive->get_error_data()['status']
    && $flip_state_before === $GLOBALS['options'][$flip_state_key]
    && ! is_file( $flip_path ) && [] === ( glob( $stage . '/' . $flip_id . '.*' ) ?: [] ),
    'A newly pending gate staged bytes or changed the started ticket' );
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '0';
$retried_receive = $service->receive( 5, $flip_id, cover_upload_token( $flip_ticket ), $bytes, 'image/png' );
cover_upload_assert( ! is_wp_error( $retried_receive ) && true === $retried_receive['received']
    && 'received' === $GLOBALS['options'][$flip_state_key]['phase'] && is_file( $flip_path ),
    'Started upload could not receive bytes after the migration gate reopened' );
$received_state = $GLOBALS['options'][$flip_state_key];
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '1';
$received_replay = $service->receive( 5, $flip_id, cover_upload_token( $flip_ticket ), $bytes, 'image/png' );
cover_upload_assert( ! is_wp_error( $received_replay ) && true === $received_replay['received']
    && $received_state === $GLOBALS['options'][$flip_state_key] && is_file( $flip_path ),
    'Byte-identical received replay was blocked or changed state while migration was pending' );
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '0';
$flip_receipt = $service->complete( 5, $flip_id, 7 );
cover_upload_assert( ! is_wp_error( $flip_receipt ), 'Upload could not complete after the migration gate reopened' );
$calls_before_closed_replay = $importer->calls;
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '1';
$completed_replay = $service->complete( 5, $flip_id, 7 );
cover_upload_assert( $completed_replay === $flip_receipt && $calls_before_closed_replay === $importer->calls,
    'Completed receipt replay changed or re-imported while migration was pending' );

// Pending migration rejects both ticket creation and completion before import.
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '1';
$pending_before = count( array_filter( array_keys( $GLOBALS['options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) );
$pending_start = $service->start( 5, array_replace( $params, [ 'expected_revision' => IARF_Course_Service::$revision, 'idempotency_key' => 'pending-start' ] ), 7 );
cover_upload_assert( is_wp_error( $pending_start ) && 'lms_migration_pending' === $pending_start->get_error_code()
    && 503 === $pending_start->get_error_data()['status'], 'Pending migration did not block staged assignment start with 503' );
$pending_after = count( array_filter( array_keys( $GLOBALS['options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) );
cover_upload_assert( $pending_before === $pending_after, 'Pending migration created an upload ticket before blocking' );
$pending_upload_id = str_repeat( 'c', 64 );
$GLOBALS['options']['iarf_lms_cover_upload_' . $pending_upload_id] = [ 'course_id' => 5, 'actor' => 7, 'phase' => 'received',
    'expires_at' => time() + 3600, 'params' => [ 'assignment_target' => 'course_cover', 'expected_revision' => IARF_Course_Service::$revision,
        'file_size' => strlen( $bytes ), 'file_name' => 'pending.png', 'file_type' => 'image/png', 'idempotency_key' => 'pending-complete' ],
    'source_checksum_sha256' => hash( 'sha256', $bytes ) ];
$GLOBALS['options']['iarf_lms_cover_upload_idem_' . hash( 'sha256', '7:5:pending-complete' )] = [ 'upload_id' => $pending_upload_id ];
$imports_before_pending_complete = $importer->calls;
$pending_complete = $service->complete( 5, $pending_upload_id, 7 );
cover_upload_assert( is_wp_error( $pending_complete ) && 'lms_migration_pending' === $pending_complete->get_error_code()
    && 503 === $pending_complete->get_error_data()['status'] && $imports_before_pending_complete === $importer->calls,
    'Pending migration did not block staged completion before import' );
unset( $GLOBALS['options']['iarf_lms_localization_migration_pending'], $GLOBALS['options']['iarf_lms_cover_upload_' . $pending_upload_id],
    $GLOBALS['options']['iarf_lms_cover_upload_idem_' . hash( 'sha256', '7:5:pending-complete' )] );

// A refusal the importer gives before it writes anything fails the ticket. The ticket replays the same code and
// status without importing again, and it is swept at its expiry, bytes and all.
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '0';
// The none target takes no expected_revision (start() refuses it with unexpected_revision).
$none_params = [ 'assignment_target' => 'none', 'file_name' => 'cover.png', 'file_type' => 'image/png', 'file_size' => strlen( $bytes ),
    'checksum_sha256' => hash( 'sha256', $bytes ) ];
$importer->refuse = true;
$refused = $service->start( 5, array_replace( $none_params, [ 'idempotency_key' => 'refused-1' ] ), 7 );
$refused_id = $refused['upload_id'];
cover_upload_assert( true === $service->receive( 5, $refused_id, cover_upload_token( $refused ), $bytes, 'image/png' )['received'], 'Refused upload could not be staged' );
$calls_before_refusal = $importer->calls;
$refusal = $service->complete( 5, $refused_id, 7 );
cover_upload_error( $refusal, 'image_import_invalid_type' );
$refusal_data = $refusal->get_error_data();
cover_upload_assert( 400 === $refusal_data['status'] && 'image/svg+xml' === $refusal_data['mime_type'] && false === $refusal_data['retryable'] && $refused_id === $refusal_data['upload_id'],
    'A refused image lost its status, type, retryable flag or upload id' );
cover_upload_assert( 'failed' === $GLOBALS['options']['iarf_lms_cover_upload_' . $refused_id]['phase'], 'A refused image did not end in the failed phase' );
$refusal_replay = $service->complete( 5, $refused_id, 7 );
cover_upload_error( $refusal_replay, 'image_import_invalid_type' );
cover_upload_assert( 400 === $refusal_replay->get_error_data()['status'] && $calls_before_refusal + 1 === $importer->calls, 'A refused image was not replayed without importing again' );
cover_upload_assert( false === $service->cleanup( $refused_id ) && is_file( $stage . '/' . $refused_id . '.bin' ), 'A refused upload was swept before its expiry' );
$GLOBALS['options']['iarf_lms_cover_upload_' . $refused_id]['expires_at'] = time() - 1;
cover_upload_assert( true === $service->cleanup( $refused_id ) && ! isset( $GLOBALS['options']['iarf_lms_cover_upload_' . $refused_id] ) && ! is_file( $stage . '/' . $refused_id . '.bin' ),
    'An expired refused upload was not swept with its bytes' );
$importer->refuse = false;

// A write failure is an unknown outcome. Its ticket waits for reconciliation and is swept once it has expired.
$importer->fail = true;
$uncertain = $service->start( 5, array_replace( $none_params, [ 'idempotency_key' => 'uncertain-2' ] ), 7 );
$uncertain_id = $uncertain['upload_id'];
cover_upload_assert( true === $service->receive( 5, $uncertain_id, cover_upload_token( $uncertain ), $bytes, 'image/png' )['received'], 'Uncertain upload could not be staged' );
cover_upload_error( $service->complete( 5, $uncertain_id, 7 ), 'cover_upload_reconciliation_required' );
cover_upload_assert( false === $service->cleanup( $uncertain_id ) && is_file( $stage . '/' . $uncertain_id . '.bin' ), 'An unexpired reconciliation ticket lost its bytes' );
$GLOBALS['options']['iarf_lms_cover_upload_' . $uncertain_id]['expires_at'] = time() - 1;
cover_upload_assert( true === $service->cleanup( $uncertain_id ) && ! isset( $GLOBALS['options']['iarf_lms_cover_upload_' . $uncertain_id] ) &&! is_file( $stage . '/' . $uncertain_id . '.bin' ),
    'An expired reconciliation ticket was not swept with its bytes' );
$importer->fail = false;

// Fixture-owned files only. These unresolved cases stay in product staging in production.
foreach ( glob( $stage . '/*' ) ?: [] as $file ) unlink( $file );
rmdir( $stage );
echo "LMS staged cover upload contract passed.\n";
