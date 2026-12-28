<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 0; }

class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) { return strtolower( trim( (string) $value ) ); }
}

class IARF_LMS_Access_Policy {
    public static $manager = false;
    public static function can_manage_course_id( $course_id, $user_id ) { unset( $course_id, $user_id ); return self::$manager; }
}

class IARF_LMS_Source_Subtitle_Revision_Service {
    public function settle_interrupted_replacements( $course_id ) {
        unset( $course_id );
        return true;
    }
    public function authorization_for_actor( $course_id, $target_language, $actor_user_id ) {
        unset( $course_id );
        // User 78 also holds a source-subtitle invitation for de: that
        // grants source-mode drafts for de, not target drafts in de.
        if ( 78 === (int) $actor_user_id && 'de' === $target_language ) {
            return [ 'manager' => false, 'grant_id' => 7, 'invite_id' => 8 ];
        }
        return new WP_Error( 'source_subtitle_grant_required', 'grant required', [ 'status' => 403 ] );
    }
}

/**
 * TR-23 access service stand-in: user 77 holds a shared session grant with
 * save on syllabus 5 in de, user 78 holds a read-only shared grant there.
 */
class IARF_LMS_Translation_Access {
    public static function can_read_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
        unset( $course );
        return self::covers( $user_id, $course_id, $language, $entity_type, $entity_id );
    }
    public static function can_save_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course = null ) {
        unset( $course );
        return 77 === (int) $user_id && self::covers( $user_id, $course_id, $language, $entity_type, $entity_id );
    }
    private static function covers( $user_id, $course_id, $language, $entity_type, $entity_id ) {
        return in_array( (int) $user_id, [ 77, 78 ], true )
            && 1 === (int) $course_id && 'de' === $language
            && 'syllabus' === $entity_type && 5 === (int) $entity_id;
    }
}

final class Free_Library_Local_Storage {
    public static $path = '';
    public function get_path( $reference ) { unset( $reference ); return self::$path; }
}

final class LMS_Subtitle_Access_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $source_hash = '';

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function query( $query ) { return 1; }
    public function get_row( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( $query, 'iarf_lms_media_tracks' ) ) {
            return [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $this->source_hash, 'source_value' => 'protected://source.vtt', 'source_type' => 'local_file', 'language_code' => 'en', 'version_timeline_group' => 'original' ];
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
            return 'id=1' !== substr( $query, strpos( $query, 'id=' ), 4 ) && false === strpos( $query, 'id=1' ) ? null : [ 'id' => 1, 'source_language' => 'en', 'content_revision' => 3 ];
        }
        return null;
    }
    public function get_var( $query ) {
        if ( false !== strpos( $query, 'SELECT source_language' ) ) return 'en';
        if ( false !== strpos( $query, 'iarf_lms_syllabus' ) ) return false !== strpos( $query, 'id=5' ) ? 1 : 0;
        if ( false !== strpos( $query, 'translator_user_id=' ) ) return 0;
        if ( false !== strpos( $query, 'iarf_lms_course_languages' ) ) return false !== strpos( $query, "'de'" ) ? 1 : 0;
        return 0;
    }
    public function insert( $table, $data ) { return false; }
}

function lms_subtitle_access_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Subtitle workspace access test failed: {$message}\n" ); exit( 1 ); }
}

$fixture = tempnam( sys_get_temp_dir(), 'iarf-subtitle-access-' );
file_put_contents( $fixture, "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nHello\n\n00:00:03.000 --> 00:00:04.000\nSecond\n" );
Free_Library_Local_Storage::$path = $fixture;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php';
$service = new IARF_LMS_Subtitle_Workspace_Service();
$db = new LMS_Subtitle_Access_Test_DB();
$db->source_hash = hash( 'sha256', file_get_contents( $fixture ) );
$GLOBALS['wpdb'] = $db;

// A shared session grant that lets its holder save this session's de
// subtitles passes the write route (the access service); the workspace
// service must agree instead of refusing them.
$workspace = $service->get_workspace( 1, 'syllabus', 5, 'de', 'original', '', 77 );
lms_subtitle_access_assert( is_array( $workspace ), 'shared session grant holder must open the subtitle workspace: ' . ( is_wp_error( $workspace ) ? $workspace->get_error_code() : '' ) );
lms_subtitle_access_assert( true === ( $workspace['can_save'] ?? false ), 'a grant holder who may save must be offered can_save' );

// A read-only shared grant opens the workspace but may not save a draft.
$readonly = $service->get_workspace( 1, 'syllabus', 5, 'de', 'original', '', 78 );
lms_subtitle_access_assert( is_array( $readonly ), 'read-only shared grant holder must open the subtitle workspace' );
lms_subtitle_access_assert( false === ( $readonly['can_save'] ?? true ), 'a read-only grant holder with only a source-subtitle invitation for de must not be offered can_save in the de target workspace' );
$saved_readonly = $service->save_workspace( 1, 'syllabus', 5, 'de', 'original', '', 0, $db->source_hash, [ [ 'start' => 1, 'end' => 2.5, 'text' => 'Hallo' ], [ 'start' => 3, 'end' => 4, 'text' => 'Zweite' ] ], 78 );
lms_subtitle_access_assert( is_wp_error( $saved_readonly ), 'a read-only grant holder must not save a subtitle draft through the service' );

// No grant at all stays refused, and a language the course does not offer
// stays refused before any grant is consulted.
$denied = $service->get_workspace( 1, 'syllabus', 5, 'de', 'original', '', 79 );
lms_subtitle_access_assert( is_wp_error( $denied ) && 'forbidden' === $denied->get_error_code(), 'an ungranted user must be refused' );
$wrong_language = $service->get_workspace( 1, 'syllabus', 5, 'fr', 'original', '', 77 );
lms_subtitle_access_assert( is_wp_error( $wrong_language ) && 'translation_language_not_enabled' === $wrong_language->get_error_code(), 'a language the course does not offer must be refused' );

// Course managers keep their existing route through the service.
IARF_LMS_Access_Policy::$manager = true;
$manager = $service->get_workspace( 1, 'syllabus', 5, 'de', 'original', '', 9 );
lms_subtitle_access_assert( is_array( $manager ) && true === ( $manager['can_save'] ?? false ), 'course managers must still open and save the workspace' );

unlink( $fixture );
echo "Subtitle workspace shared-grant access test passed.\n";
