<?php
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error {
    private string $message;
    public function __construct( $code, $message = '' ) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return strtolower( (string) $value ); }
function esc_url_raw( $value, $protocols = null ) { return (string) $value; }
function get_post_type( $id ) { return 'attachment'; }
function get_post_meta( $id, $key, $single = false ) { return '_iarf_app_media' === $key ? '1' : ''; }

class IARF_Media_Registry {
    public static array $refs = [];
    public static bool $fail_upsert = false;
    // Unique row ids, as the database gives them: deletes address a row by id.
    private static int $next_id = 0;
    public static function get_object_by_attachment_id( $id ) { return [ 'id' => (int) $id, 'state' => 'ready', 'owner_user_id' => 7 ]; }
    public static function get_references( $object_id ) {
        return array_values( array_filter( self::$refs, static fn( $ref ) => (int) ( $ref['object_id'] ?? 0 ) === (int) $object_id ) );
    }
    public static function upsert_reference( $object_id, $fields ) {
        if ( self::$fail_upsert ) return new WP_Error( 'failed', 'upsert failed' );
        $key = $object_id . ':' . $fields['role'] . ':' . $fields['reference_sub_id'];
        self::$refs[$key] = array_merge( $fields, [ 'id' => ++self::$next_id, 'object_id' => $object_id ] );
        return self::$refs[$key]['id'];
    }
    public static function delete_reference( $id ) {
        foreach ( self::$refs as $key => $ref ) if ( (int) $ref['id'] === (int) $id ) { unset( self::$refs[$key] ); return true; }
        return false;
    }
    public static function normalize_reference_row( $row ) { return $row; }
}
class Cover_Media_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public ?object $course = null;
    public array $sessions = [];
    public ?object $revision = null;
    public function prepare( $sql, ...$args ) { return vsprintf( $sql, $args ); }
    public function get_row( $sql ) {
        if ( str_contains( $sql, 'iarf_lms_course_revisions' ) ) return $this->revision;
        if ( str_contains( $sql, 'iarf_lms_courses' ) ) return $this->course;
        throw new RuntimeException( 'Unexpected row query' );
    }
    public function get_var( $sql ) { return 'wp_iarf_media_references'; }
    public function get_results( $sql, $format = null ) {
        if ( str_contains( $sql, 'iarf_lms_syllabus' ) ) return $this->sessions;
        if ( str_contains( $sql, 'iarf_media_references' ) ) return array_values( IARF_Media_Registry::$refs );
        throw new RuntimeException( 'Unexpected result query' );
    }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php';
// The action system is the WordPress boundary: do_action() runs what add_action() registered, so the
// service's own hook list decides which lifecycle events reach it.
$GLOBALS['cover_media_hooks'] = [];
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['cover_media_hooks'][ $hook ][] = [ $callback, $accepted_args ]; return true; }
function do_action( $hook, ...$args ) { foreach ( $GLOBALS['cover_media_hooks'][ $hook ] ?? [] as [ $callback, $accepted_args ] ) call_user_func_array( $callback, array_slice( $args, 0, $accepted_args ) ); }
IARF_LMS_Course_Image_Media_Service::register_hooks();
function media_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
$wpdb = new Cover_Media_DB();
$wpdb->course = (object) [ 'id' => 4, 'status' => 'draft', 'image_attachment_id' => 0, 'image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'published_revision_id' => 0 ];
$wpdb->sessions = [ [ 'id' => 10, 'image_attachment_id' => 101 ] ];
// Fixture: user 7 owns every file here and is the editor of course 4. The real media rule decides what a
// signed-out reader may open.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
class IARF_LMS_Access_Policy {
    public static function can_work_with_course_id( $course_id, $user_id = null ) { return 7 === (int) $user_id; }
}
$sync = static fn() => IARF_LMS_Course_Image_Media_Service::sync_course( 4 );
media_assert( ! is_wp_error( $sync() ), 'draft sync failed' );
media_assert( isset( IARF_Media_Registry::$refs['101:image_session_working:10'] ) && 1 === count( IARF_Media_Registry::$refs ), 'draft session must have only a private ref' );
media_assert( 'user_private' === IARF_Media_Registry::$refs['101:image_session_working:10']['visibility'], 'working visibility wrong' );
IARF_Media_Registry::$refs['103:assessment_submission:9'] = [ 'id' => 900, 'object_id' => 103, 'reference_type' => 'lms_course', 'reference_id' => 4, 'reference_sub_id' => 9, 'role' => 'assessment_submission', 'visibility' => 'user_private' ];
$wpdb->sessions[0]['image_attachment_id'] = 102;
media_assert( ! is_wp_error( $sync() ) && isset( IARF_Media_Registry::$refs['102:image_session_working:10'] ) && ! isset( IARF_Media_Registry::$refs['101:image_session_working:10'] ), 'replacement did not reconcile working ref' );
media_assert( isset( IARF_Media_Registry::$refs['103:assessment_submission:9'] ), 'image reconciliation deleted an assessment reference' );
$wpdb->course->status = 'published';
$wpdb->course->published_revision_id = 55;
$wpdb->revision = (object) [ 'id' => 55, 'revision_state' => 'published', 'payload' => json_encode( [ 'course' => [], 'syllabus' => [ [ 'id' => 10, 'image_attachment_id' => 101 ] ] ] ) ];
media_assert( ! is_wp_error( $sync() ) && isset( IARF_Media_Registry::$refs['101:image_session_published:10'] ), 'published snapshot ref missing' );
media_assert( 'public' === IARF_Media_Registry::$refs['101:image_session_published:10']['visibility'], 'published visibility wrong' );
$wpdb->sessions[0]['image_attachment_id'] = 0;
media_assert( ! is_wp_error( $sync() ) && ! isset( IARF_Media_Registry::$refs['102:image_session_working:10'] ) && isset( IARF_Media_Registry::$refs['101:image_session_published:10'] ), 'clearing draft removed published ref' );
$wpdb->sessions = [ [ 'id' => 10, 'image_attachment_id' => 102 ] ];
IARF_Media_Registry::$fail_upsert = true;
media_assert( is_wp_error( $sync() ) && isset( IARF_Media_Registry::$refs['101:image_session_published:10'] ), 'failed upsert deleted old public ref' );
IARF_Media_Registry::$fail_upsert = false;
// Publishing a cover and a catalogue picture as well, then withdrawing: none of the published images may stay public.
$wpdb->revision = (object) [ 'id' => 55, 'revision_state' => 'published', 'payload' => json_encode( [ 'course' => [ 'image_attachment_id' => 201, 'catalogue_image_attachment_id' => 202 ], 'syllabus' => [ [ 'id' => 10, 'image_attachment_id' => 102 ] ] ] ) ];
media_assert( ! is_wp_error( $sync() ) && isset( IARF_Media_Registry::$refs['201:image_published:55'] ) && isset( IARF_Media_Registry::$refs['202:image_catalogue_published:55'] ), 'published cover and catalogue refs missing' );
$signed_out_can_open = static fn( int $attachment_id ) => IARF_Media_Access_Policy::can_view_object(
    IARF_Media_Registry::get_object_by_attachment_id( $attachment_id ),
    IARF_Media_Registry::get_references( $attachment_id ),
    0
);
media_assert( $signed_out_can_open( 201 ) && $signed_out_can_open( 202 ) && $signed_out_can_open( 102 ), 'a signed-out reader cannot open the published images before withdrawal' );
$wpdb->course->status = 'draft';
do_action( 'iarf_lms_course_unpublished', 4, 55, 1 );
media_assert( ! $signed_out_can_open( 201 ) && ! $signed_out_can_open( 202 ) && ! $signed_out_can_open( 102 ), 'a signed-out reader can still open a published image after withdrawal' );
media_assert( ! isset( IARF_Media_Registry::$refs['102:image_session_published:10'] ) && ! isset( IARF_Media_Registry::$refs['201:image_published:55'] ) && ! isset( IARF_Media_Registry::$refs['202:image_catalogue_published:55'] ), 'withdrawal left a published image referenced' );
media_assert( array() === array_filter( IARF_Media_Registry::$refs, static fn( $ref ) => 'public' === ( $ref['visibility'] ?? '' ) ), 'withdrawal left a public image reference' );
$wpdb->course = null;
media_assert( ! is_wp_error( $sync() ) && ! IARF_Media_Registry::$refs, 'course deletion left refs' );
echo "LMS session cover media lifecycle passed.\n";
