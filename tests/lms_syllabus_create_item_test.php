<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT_K', 'OBJECT_K' );

function get_current_user_id() { return 1; }
function absint( $value ): int { return abs( (int) $value ); }
// Fixture attachments are ordinary media-library files (not Network-protected), so the course image rule admits them.
function get_post_type( $id ) { return 'attachment'; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function get_post_field( $field, $id ) { return 1; }
function get_post_meta( $id, $key = '', $single = false ) { return ''; }
final class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }

final class IARF_LMS_Contributor_Service {
    public static function public_roles(): array { return [ 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor' ]; }
}

final class IARF_LMS_Localization_Service {
    public function assert_expected_revision( $course_id, $revision, $for_update = false ) {
        return 8 === $revision ? true : new WP_Error( 'content_revision_conflict', 'Stale revision.', [ 'status' => 409 ] );
    }
    public function mark_stale_translations( $course_id ) { return true; }
    public function advance_course_revision( $course_id, $state ) { return 9; }
}
final class IARF_LMS_Permalink_Service {
    public static function unique_syllabus_slug( $course_id, $title ): string { return strtolower( str_replace( ' ', '-', $title ) ); }
}
function wp_kses_post( $value ): string { return (string) $value; }
function esc_url_raw( $value ): string { return (string) $value; }
function do_action( ...$args ): void {}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';

function check_create( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS create item test failed: {$message}\n" );
        exit( 1 );
    }
}

$rows = [
    [
        'id' => 10, 'course_id' => 55, 'parent_id' => 0, 'sort_order' => 0,
        'title' => 'Existing', 'description' => 'Keep this', 'duration_minutes' => 60, 'start_date' => '2026-10-11 10:00:00',
        'library_sync_mode' => 'linked', 'zoom_mode' => 'generated',
        'zoom_meeting_id' => 'provider-123', 'calendar_event_id' => 456,
        'contributors' => [ [ 'library_author_id' => 141, 'role' => 'leader', 'display_name' => 'Existing Leader' ] ],
    ],
];
$attachments = [
    [ 'id' => 300, 'course_id' => 55, 'syllabus_id' => 0, 'sort_order' => 0, 'library_sync_mode' => 'owned', 'library_item_id' => 77, 'custom_title' => 'Course material' ],
    [ 'id' => 301, 'course_id' => 55, 'syllabus_id' => 10, 'sort_order' => 0, 'library_sync_mode' => 'linked', 'library_item_id' => 88, 'custom_title' => 'Session material' ],
];
$body = [
    'expected_revision' => 8,
    'item' => [
        'title' => 'New session',
        'attachments' => [ [ 'url' => 'https://example.org/new', 'title' => 'New material' ] ],
        'occurrences' => [ [ 'title' => 'First meeting', 'attachments' => [ [ 'url' => 'https://example.org/child' ] ] ] ],
    ],
];
$current = IARF_LMS_Syllabus_Contract::writable_snapshot( $rows, $attachments );
$create = IARF_LMS_Syllabus_Contract::build_create_replacement( $body, $rows, $attachments );
check_create( ! is_wp_error( $create ), 'valid create must normalize' . ( is_wp_error( $create ) ? ': ' . $create->get_error_code() . ' ' . json_encode( $create->get_error_data() ) : '' ) );
check_create( count( $create['items'] ) === 2 && $create['items'][0] === IARF_LMS_Syllabus_Contract::validate_replacement( [ 'items' => $current['items'], 'course_materials' => $current['course_materials'] ], $rows, $attachments )['items'][0], 'existing item identity and canonical fields must survive' );
check_create( $create['course_materials'][0]['id'] === 300 && $create['items'][0]['attachments'][0]['id'] === 301 && $create['items'][0]['contributors'][0]['library_author_id'] === 141 && $create['items'][0]['zoom_meeting_id'] === 'provider-123', 'materials, contributor, and provider metadata must survive' );
$preview = IARF_LMS_Syllabus_Contract::build_preview( $create, $rows, [ $attachments[0] ], $attachments );
check_create( ! is_wp_error( $preview ) && $preview['summary']['create'] === 2 && $preview['summary']['delete'] === 0, 'preview must append parent and child without deletion' );

$invalids = [
    [ [ 'id' => 10 ], 'create_id_forbidden', '/item/id' ],
    [ [ 'occurrences' => [ [ 'id' => 20, 'title' => 'Child' ] ] ], 'create_id_forbidden', '/item/occurrences/0/id' ],
    [ [ 'attachments' => [ [ 'id' => 301 ] ] ], 'create_id_forbidden', '/item/attachments/0/id' ],
    [ [ 'occurrences' => [ [ 'title' => 'Child', 'attachments' => [ [ 'id' => 302 ] ] ] ] ], 'create_id_forbidden', '/item/occurrences/0/attachments/0/id' ],
    [ [ 'calendar_event_id' => 456 ], 'read_only_syllabus_field', '/items/1/calendar_event_id' ],
    [ [ 'surprise' => true ], 'unknown_syllabus_field', '/items/1/surprise' ],
    [ [ 'occurrences' => [ [ 'title' => 'Child', 'parent_id' => 10 ] ] ], 'read_only_syllabus_field', '/items/1/occurrences/0/parent_id' ],
    [ [ 'attachments' => [ [ 'url' => 'https://example.org/new', 'context' => 'resource' ] ] ], 'read_only_attachment_field', '/items/1/attachments/0/context' ],
];
foreach ( $invalids as [ $change, $code, $path ] ) {
    $candidate = $body;
    $candidate['item'] = array_replace_recursive( $candidate['item'], $change );
    $result = IARF_LMS_Syllabus_Contract::build_create_replacement( $candidate, $rows, $attachments );
    check_create( is_wp_error( $result ) && $result->get_error_code() === $code && $result->get_error_data()['path'] === $path, "{$code} must reject {$path}" );
}

$missing_revision = IARF_LMS_Syllabus_Contract::build_create_replacement( [ 'item' => [ 'title' => 'New' ] ], $rows, $attachments );
check_create( is_wp_error( $missing_revision ) && $missing_revision->get_error_code() === 'expected_revision_required' && $missing_revision->get_error_data()['status'] === 428, 'revision is required' );
$full_rows = [];
for ( $i = 1; $i <= IARF_LMS_Syllabus_Contract::MAX_ITEMS; $i++ ) $full_rows[] = [ 'id' => $i, 'course_id' => 55, 'parent_id' => 0, 'sort_order' => $i, 'title' => 'Existing ' . $i, 'library_sync_mode' => 'owned' ];
$over_limit = IARF_LMS_Syllabus_Contract::build_create_replacement( [ 'expected_revision' => 8, 'item' => [ 'title' => 'Over limit' ] ], $full_rows, [] );
check_create( is_wp_error( $over_limit ) && $over_limit->get_error_code() === 'syllabus_limit_exceeded', 'creation must respect the total item limit' );

$schema = IARF_LMS_Syllabus_Contract::schema_document()['single_item_create'];
check_create( ! isset( $schema['item']['properties']['id'] ) && ! isset( $schema['item']['properties']['occurrences']['items']['properties']['id'] ), 'create schema must omit adoptable IDs' );

final class Syllabus_Create_Memory_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $rows;
    public bool $open = false;
    public bool $fail_child = false;
    public bool $fail_commit = false;
    private ?array $before = null;
    private int $next_id = 100;
    private int $diagnostic = 1305;
    private bool $suppressed = false;
    public function __construct() {
        $this->rows = [ 10 => [ 'id' => 10, 'course_id' => 55, 'parent_id' => 0, 'title' => 'Existing', 'start_date' => null, 'library_sync_mode' => 'owned', 'sort_order' => 0, 'provider_marker' => 'preserve' ] ];
    }
    public function suppress_errors( $value = true ): bool { $previous = $this->suppressed; $this->suppressed = (bool) $value; return $previous; }
    public function prepare( $sql, ...$args ): string {
        $bindings = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;
        $index = 0;
        return preg_replace_callback( '/%[sdi]/', static function( $match ) use ( $bindings, &$index ) {
            $value = $bindings[$index++];
            return '%d' === $match[0] ? (string) (int) $value : ( '%i' === $match[0] ? '`' . $value . '`' : "'" . $value . "'" );
        }, $sql );
    }
    public function get_var( $sql ) { return 'SELECT @@session.autocommit' === $sql ? 1 : null; }
    public function get_row( $sql, $output = null ) {
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) return [ 'Code' => $this->diagnostic ];
        if ( str_contains( $sql, 'iarf_lms_courses WHERE id = 55' ) ) return (object) [ 'id' => 55, 'type' => 'self-paced' ];
        if ( preg_match( '/iarf_lms_syllabus WHERE id = (\d+) AND course_id = 55/', $sql, $m ) ) return isset( $this->rows[(int) $m[1]] ) ? (object) $this->rows[(int) $m[1]] : null;
        throw new RuntimeException( 'Unexpected get_row SQL: ' . $sql );
    }
    public function get_results( $sql, $output = null ): array {
        if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
            preg_match_all( "/'([^']+)'/", $sql, $matches );
            return array_map( static fn( $name ) => (object) [ 'table_name' => $name, 'table_engine' => 'InnoDB' ], $matches[1] );
        }
        if ( str_contains( $sql, 'SELECT id,image_attachment_id FROM wp_iarf_lms_syllabus' ) ) {
            return array_map( static fn( $row ) => [ 'id' => $row['id'], 'image_attachment_id' => 0 ], array_values( $this->rows ) );
        }
        if ( str_contains( $sql, 'FROM wp_iarf_lms_attachments' ) ) return [];
        throw new RuntimeException( 'Unexpected get_results SQL: ' . $sql );
    }
    public function get_col( $sql ): array {
        if ( str_contains( $sql, 'SELECT id FROM wp_iarf_lms_syllabus WHERE course_id = 55' ) ) return array_keys( $this->rows );
        throw new RuntimeException( 'Unexpected get_col SQL: ' . $sql );
    }
    public function update( $table, $data, $where ) {
        if ( 'wp_iarf_lms_syllabus' !== $table || ! isset( $this->rows[$where['id']] ) ) throw new RuntimeException( 'Unexpected update' );
        $this->rows[$where['id']] = array_merge( $this->rows[$where['id']], $data );
        return 1;
    }
    public function insert( $table, $data ) {
        if ( 'wp_iarf_lms_syllabus' !== $table ) throw new RuntimeException( 'Unexpected insert' );
        if ( $this->fail_child && 'Fail child' === $data['title'] ) return false;
        $this->insert_id = $this->next_id++;
        $this->rows[$this->insert_id] = [ 'id' => $this->insert_id ] + $data;
        return 1;
    }
    public function query( $sql ) {
        if ( str_starts_with( $sql, 'SAVEPOINT ' ) ) return 0;
        if ( str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
            if ( $this->open ) return 0;
            $this->last_error = 'Synthetic absent savepoint.';
            return false;
        }
        if ( 'START TRANSACTION' === $sql ) { $this->before = $this->rows; $this->open = true; return 0; }
        if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
            if ( $this->fail_commit ) { $this->last_error = 'Synthetic commit error.'; return false; }
            $this->before = null; $this->open = false; return 0;
        }
        if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
            $this->rows = $this->before ?? $this->rows; $this->before = null; $this->open = false; return 0;
        }
        throw new RuntimeException( 'Unexpected query SQL: ' . $sql );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';
$writer = new IARF_LMS_Course_Draft_Write_Service();
$items = [ [ 'id' => 10, 'title' => 'Existing' ], [ 'title' => 'New', 'occurrences' => [ [ 'title' => 'Child' ] ] ] ];
foreach ( [ 'success', 'child_insert', 'commit', 'stale' ] as $case ) {
    $wpdb = new Syllabus_Create_Memory_DB();
    $wpdb->fail_child = 'child_insert' === $case;
    $wpdb->fail_commit = 'commit' === $case;
    $GLOBALS['wpdb'] = $wpdb;
    $ack = [ [ 'id' => 999, 'parent_id' => 0 ] ];
    $applied_content_revision = 999;
    $attempt = $items;
    if ( 'child_insert' === $case ) $attempt[1]['occurrences'][0]['title'] = 'Fail child';
    $result = $writer->update_syllabus( 55, $attempt, [], 'stale' === $case ? 7 : 8, $ack, $applied_content_revision );
    if ( 'success' === $case ) {
        check_create( true === $result && $ack === [ [ 'id' => 100, 'parent_id' => 0 ], [ 'id' => 101, 'parent_id' => 100 ] ] && 9 === $applied_content_revision, 'successful write must acknowledge actual parent and child IDs and committed revision' );
        check_create( count( $wpdb->rows ) === 3 && $wpdb->rows[10]['provider_marker'] === 'preserve' && ! $wpdb->open, 'successful write must append without deleting or clearing existing provider metadata' );
    } else {
        check_create( is_wp_error( $result ) && [] === $ack && null === $applied_content_revision, "{$case} must fail without an ID or revision acknowledgement" );
        check_create( count( $wpdb->rows ) === 1 && $wpdb->rows[10]['provider_marker'] === 'preserve' && ! $wpdb->open, "{$case} must roll back the complete write" );
    }
}
echo "LMS syllabus create item test passed.\n";
