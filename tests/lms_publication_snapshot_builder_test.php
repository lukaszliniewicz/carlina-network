<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

class Publication_Builder_Test_WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code, $message = '', $data = [] ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
    public function add_data( $data, $code = '' ) { $this->data = $data; }
}

if ( ! class_exists( 'WP_Error' ) ) class_alias( 'Publication_Builder_Test_WP_Error', 'WP_Error' );

function is_wp_error( $value ) { return $value instanceof WP_Error; }
// Course structure (texts) is off in this test: the gate reads an option that is absent.
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $default; } }
if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 77; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function rest_url( $path = '' ) { return 'https://network.example/wp-json/' . ltrim( (string) $path, '/' ); }

class Publication_Builder_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $trace = [];
    public $prepare_calls = [];
    public $result_modes = [];
    public $row_modes = [];
    public $writes = 0;

    public function prepare( $query, ...$arguments ) {
        $kind = $this->query_kind( $query );
        $this->trace[] = [ 'prepare', $kind ];
        $this->prepare_calls[] = [ 'query' => $query, 'arguments' => $arguments, 'kind' => $kind ];
		$state                 = $GLOBALS['publication_builder_state'];
		if ( ( $state['structure_fault_kind'] ?? null ) === $kind ) {
			if ( ! empty( $state['structure_prepare_throw'] ) ) {
				throw new RuntimeException( 'Configured structural preparation exception.' );
			}
			if ( array_key_exists( 'structure_prepare_raw', $state ) ) {
				return $state['structure_prepare_raw'];
			}
		}
        $argument_index = 0;
        return preg_replace_callback( '/%d/', static function ( $match ) use ( &$argument_index, $arguments ) {
            if ( ! array_key_exists( $argument_index, $arguments ) ) throw new RuntimeException( 'wpdb prepare received too few arguments.' );
            return (string) (int) $arguments[$argument_index++];
        }, $query );
    }

    public function get_row( $query, $mode = null ) {
        $kind = $this->query_kind( $query );
        $this->trace[] = [ 'get_row', $kind ];
        $this->row_modes[] = $mode;
        if ( 'course' !== $kind ) throw new RuntimeException( 'Unexpected get_row query: ' . $query );
        return $GLOBALS['publication_builder_state']['course_missing']
            ? null
            : $GLOBALS['publication_builder_state']['course'];
    }

    public function get_results( $query, $mode = null ) {
        $kind = $this->query_kind( $query );
        $this->trace[] = [ 'get_results', $kind ];
        $this->result_modes[] = $mode;
		$state                = $GLOBALS['publication_builder_state'];
		if ( ( $state['structure_fault_kind'] ?? null ) === $kind ) {
			if ( ! empty( $state['structure_read_throw'] ) ) {
				throw new RuntimeException( 'Configured structural read exception.' );
			}
			if ( array_key_exists( 'structure_read_diagnostic', $state ) ) {
				$this->last_error = $state['structure_read_diagnostic'];
			}
			if ( array_key_exists( 'structure_read_raw', $state ) ) {
				return $state['structure_read_raw'];
			}
		}
        if ( 'syllabus' === $kind ) return $GLOBALS['publication_builder_state']['syllabus'];
        if ( 'attachments' === $kind ) return $GLOBALS['publication_builder_state']['attachments'];
        throw new RuntimeException( 'Unexpected get_results query: ' . $query );
    }

    public function get_col( $query ) {
        $kind = $this->query_kind( $query );
        $this->trace[] = [ 'get_col', $kind ];
        if ( 'syllabus_ids' !== $kind ) throw new RuntimeException( 'Unexpected get_col query: ' . $query );
        return $GLOBALS['publication_builder_state']['syllabus_ids'];
    }

    public function get_var( $query ) {
        $kind = $this->query_kind( $query );
        $this->trace[] = [ 'get_var', $kind ];
		$this->last_error = '';
        if ( 'last_published_snapshot' !== $kind ) throw new RuntimeException( 'Unexpected get_var query: ' . $query );
        $state = $GLOBALS['publication_builder_state'];
        if ( 'published' !== $state['history_revision_state'] ) return null;
        if ( false !== strpos( $query, "c.status = 'published'" ) && 'published' !== $state['history_course_status'] ) return null;
        return wp_json_encode( $state['history_snapshot'] );
    }

    public function query( $query ) { ++$this->writes; throw new RuntimeException( 'Unexpected database write: ' . $query ); }
    public function insert( ...$arguments ) { ++$this->writes; throw new RuntimeException( 'Unexpected database insert.' ); }
    public function update( ...$arguments ) { ++$this->writes; throw new RuntimeException( 'Unexpected database update.' ); }
    public function delete( ...$arguments ) { ++$this->writes; throw new RuntimeException( 'Unexpected database delete.' ); }

    private function query_kind( $query ) {
        if ( false !== strpos( $query, 'SELECT r.payload FROM' ) ) return 'last_published_snapshot';
        if ( false !== strpos( $query, 'SELECT id FROM wp_iarf_lms_syllabus' ) ) return 'syllabus_ids';
        if ( false !== strpos( $query, 'iarf_lms_attachments' ) ) return 'attachments';
        if ( false !== strpos( $query, 'iarf_lms_syllabus' ) ) return 'syllabus';
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) return 'course';
        return 'unknown';
    }
}

class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) { return strtolower( trim( (string) $value ) ); }

    public function get_course_languages( $course_id, $working = false, ?array $prefetched_media_tracks = null ) {
        $this->record( 'get_course_languages', [ $course_id, $working ] );
        return $this->maybe_error( 'course_languages', $GLOBALS['publication_builder_state']['languages'] );
    }

    public function get_source_entities( $course_id ) {
        $this->record( 'get_source_entities', [ $course_id ] );
        return $this->maybe_error( 'source_entities', $GLOBALS['publication_builder_state']['source_entities'] );
    }

    public function get_localizations( $course_id, $filters = [], $working = false ) {
        $this->record( 'get_localizations', [ $course_id, $filters, $working ] );
        return $this->maybe_error( 'localizations', $GLOBALS['publication_builder_state']['localizations'] );
    }

    public function get_media_tracks( $course_id, $working = false ) {
        $this->record( 'get_media_tracks', [ $course_id, $working ] );
        if ( $GLOBALS['publication_builder_state']['media_read_error'] ) {
            // The production list reader preserves wpdb's failure marker;
            // a failed source read can still return tracks with empty sources.
            $GLOBALS['wpdb']->last_error = 'Synthetic media read failure';
        }
        return $this->maybe_error( 'media_tracks', $GLOBALS['publication_builder_state']['tracks'] );
    }

    public function add_learning_content_coverage( $course_id, $languages, $working, $localizations = null, $syllabus = null, $tracks = null ) {
        $this->record( 'add_learning_content_coverage', [ $course_id, $languages, $working, $localizations, $syllabus, $tracks ] );
        return $languages;
    }

    private function record( $method, $arguments ) { $GLOBALS['publication_builder_state']['localization_calls'][] = [ $method, $arguments ]; }
    private function maybe_error( $stage, $fallback ) {
        $state = $GLOBALS['publication_builder_state'];
        return $stage === $state['localization_error_stage'] ? $state['localization_error'] : $fallback;
    }
}

class IARF_LMS_Contributor_Service {
    public function get_for_course( $course_id ) {
        $GLOBALS['publication_builder_state']['contributor_calls'][] = [ 'course', $course_id ];
        return $GLOBALS['publication_builder_state']['course_relationships'];
    }

    public function get_for_syllabus_ids( $course_id, $ids ) {
        $GLOBALS['publication_builder_state']['contributor_calls'][] = [ 'syllabus', $course_id, $ids ];
        return $GLOBALS['publication_builder_state']['syllabus_relationships'];
    }
}

class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( $feature, $course_id ) {
        $GLOBALS['publication_builder_state']['feature_calls'][] = [ $feature, $course_id ];
        return ! empty( $GLOBALS['publication_builder_state']['features'][$feature] );
    }
}

class IARF_LMS_Learning_Profile_Service {
    public function snapshot( $course_id, $read_only, &$would_create_learning_profile ) {
        $state = &$GLOBALS['publication_builder_state'];
        $state['profile_calls'][] = [ 'snapshot', $course_id, $read_only ];
        $would_create_learning_profile = $state['would_create_learning_profile'];
        return $state['profile_error'] ?: $state['profile'];
    }

    public function validate_for_publication( $course_id, $profile ) {
        $state = &$GLOBALS['publication_builder_state'];
        $state['profile_calls'][] = [ 'validate', $course_id, $profile ];
        return $state['profile_issues'];
    }
}

class IARF_LMS_Assessment_Service {
    public function publication_snapshot( $course_id, $user_id, $read_only, &$pending_revisions ) {
        $state = &$GLOBALS['publication_builder_state'];
        $state['assessment_calls'][] = [ $course_id, $user_id, $read_only ];
        $pending_revisions = $state['pending_assessment_revisions'];
        return $state['assessment_error'] ?: $state['assessment_snapshot'];
    }
}

// Public reference proof is independent of the older optional descriptor API.
// Deliberately omit describe_many to retain the legacy-option tests.
class Free_Library_Document_Resource_Service {
    public static $public_resources = [ 200 => [ 7, 9 ] ];
    public static $member_resources = [ 201 => [ 202, 203 ] ];
    public static $projections = [];
    public static $calls = [];
    public static $linkable_calls = [];
    public static function describe( $item_id, $user_id, $pins = [], $context = 'view' ) {
        if ( isset( self::$public_resources[$item_id] ) ) {
            $result = self::describe_public_resource( $item_id, $pins );
            $versions = self::$public_resources[$item_id];
        } elseif ( isset( self::$member_resources[$item_id] ) && ! array_diff( $pins, self::$member_resources[$item_id] ) ) {
            $result = [ 'item_id' => $item_id, 'versions' => [] ];
            $versions = self::$member_resources[$item_id];
        } else {
            return self::describe_public_resource( $item_id, $pins );
        }
        if ( is_wp_error( $result ) ) return $result;
        $result['versions'] = array_map( static fn( $id ) => [ 'id' => $id, 'file_type' => 202 === $id ? 'epub' : 'pdf' ], $versions );
        return $result;
    }
    public static function describe_public_resource( $item_id, $pins = [] ) {
        self::$calls[] = [ 'public', $item_id, $pins ];
        if ( ! isset( self::$public_resources[$item_id] ) || array_diff( $pins, self::$public_resources[$item_id] ) ) {
            return new WP_Error( 'public_resource_unavailable', 'The public resource is unavailable.', [ 'status' => 409 ] );
        }
        return [ 'item_id' => $item_id, 'versions' => array_map( static fn( $id ) => [ 'id' => $id ], self::$public_resources[$item_id] ) ];
    }
    public static function describe_linkable_resource( $item_id, array $version_ids = [] ) {
        self::$linkable_calls[] = [ $item_id, $version_ids ];
        if ( isset( self::$public_resources[$item_id] ) ) {
            $versions = self::$public_resources[$item_id];
            $content_access = 'public';
        } elseif ( isset( self::$member_resources[$item_id] ) ) {
            $versions = self::$member_resources[$item_id];
            $content_access = 'members_only';
        } else {
            return new WP_Error( 'public_resource_unavailable', 'The Library resource is unavailable.', [ 'status' => 403 ] );
        }
        if ( array_diff( $version_ids, $versions ) ) {
            return new WP_Error( 'public_resource_unavailable', 'The Library version selection is unavailable.', [ 'status' => 409 ] );
        }
        return [
            'item_id' => $item_id,
            'content_access' => $content_access,
            'versions' => array_map( static fn( $id ) => [ 'id' => $id, 'file_type' => 202 === $id ? 'epub' : 'pdf' ], $versions ),
        ];
    }
    public static function resolve_projected_version( $item_id, $source_id, $course_id ) {
        self::$calls[] = [ 'projection', $item_id, $source_id, $course_id ];
        return self::$projections[$course_id . ':' . $item_id . ':' . $source_id] ?? new WP_Error( 'projection_missing', 'The exact projection is unavailable.', [ 'status' => 409 ] );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

function publication_builder_default_state() {
    $option = [
        'library_item_id' => 200,
        'version_ids' => [ 9, 7, 9 ],
        'preferred_languages' => [ 'PL' ],
        'label' => 'PL edition',
        'suitability' => 'complete',
        'scope_note' => 'Translated volume',
    ];
    $stored_option = wp_json_encode( [ $option ] );
    return [
        'course_missing' => false,
        'course' => [
            'id' => 41,
            'title' => 'Source course',
            'description' => 'Course description',
            'source_language' => 'en',
            'status' => 'draft',
            'publication_state' => 'working',
            'sync_state' => 'failed',
            'content_revision' => 17,
            'custom_marker' => 'preserve-me',
        ],
        'syllabus' => [
            [ 'id' => 10, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Session one', 'content' => 'First session', 'header_layout' => 'split' ],
            [ 'id' => 11, 'course_id' => 41, 'parent_id' => 10, 'sort_order' => 2, 'title' => 'Session two', 'content' => 'Second session', 'header_layout' => null ],
        ],
        'syllabus_ids' => [ 10, 11 ],
        'attachments' => [
            [
                'id' => 21,
                'course_id' => 41,
                'syllabus_id' => 10,
                'sort_order' => 1,
                'title' => 'Primary reading',
                'url' => 'https://network.example/wp-json/iarf-lms/v1/courses/41/attachments/21/download?token=private',
                'library_item_id' => 0,
                'library_sync_mode' => 'owned',
                'file_version_id' => 0,
                'document_options' => $stored_option,
            ],
        ],
        'languages' => [
            [ 'language' => 'en', 'source' => true, 'status' => 'draft', 'completion_percent' => 100, 'delivery_level' => 'full' ],
            [ 'language' => 'PL', 'status' => 'approved', 'workflow_status' => 'approved', 'completion_percent' => 60, 'delivery_level' => 'full', 'has_translated_session' => true ],
            [ 'language' => 'DE', 'status' => 'approved', 'workflow_status' => 'approved', 'completion_percent' => 100, 'delivery_level' => 'text', 'has_translated_session' => false ],
        ],
        'source_entities' => [
            [ 'entity_type' => 'course', 'entity_id' => 41, 'source_hash' => 'course-hash' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 10, 'source_hash' => 'syllabus-10-hash' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 11, 'source_hash' => 'syllabus-11-hash' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 21, 'source_hash' => 'attachment-21-hash' ],
        ],
        'localizations' => [
			array(
				'id'              => 101,
				'entity_type'     => 'course',
				'entity_id'       => 41,
				'language_code'   => 'pl',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'Kurs',
				'source_hash'     => 'course-hash',
			),
			array(
				'id'              => 102,
				'entity_type'     => 'syllabus',
				'entity_id'       => 10,
				'language_code'   => 'pl',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'Sesja',
				'source_hash'     => 'syllabus-10-hash',
			),
			array(
				'id'              => 103,
				'entity_type'     => 'attachment',
				'entity_id'       => 21,
				'language_code'   => 'pl',
				'workflow_status' => 'published',
				'is_stale'        => 0,
				'title'           => 'Lektura',
				'source_hash'     => 'attachment-21-hash',
			),
			array(
				'id'              => 104,
				'entity_type'     => 'syllabus',
				'entity_id'       => 10,
				'language_code'   => 'pl',
				'workflow_status' => 'approved',
				'is_stale'        => 1,
				'title'           => 'Stale',
				'source_hash'     => 'syllabus-10-hash',
			),
			array(
				'id'              => 105,
				'entity_type'     => 'syllabus',
				'entity_id'       => 999,
				'language_code'   => 'pl',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'Deleted entity',
				'source_hash'     => 'deleted-hash',
			),
			array(
				'id'              => 106,
				'entity_type'     => 'course',
				'entity_id'       => 41,
				'language_code'   => 'de',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'German course',
				'source_hash'     => 'course-hash',
			),
			array(
				'id'              => 107,
				'entity_type'     => 'course',
				'entity_id'       => 41,
				'language_code'   => 'pl',
				'workflow_status' => 'draft',
				'is_stale'        => 0,
				'title'           => 'Draft course',
				'source_hash'     => 'course-hash',
			),
			array(
				'id'              => 108,
				'entity_type'     => 'course',
				'entity_id'       => 42,
				'language_code'   => 'pl',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'Other course',
				'source_hash'     => 'foreign-hash',
			),
			array(
				'id'              => 109,
				'entity_type'     => 'course',
				'entity_id'       => 41,
				'language_code'   => 'en',
				'workflow_status' => 'approved',
				'is_stale'        => 0,
				'title'           => 'Source language localization',
				'source_hash'     => 'course-hash',
			),
        ],
        'tracks' => [
            [ 'id' => 501, 'entity_type' => 'syllabus', 'entity_id' => 10, 'language_code' => 'en', 'role' => 'main', 'readiness_status' => 'ready' ],
            [ 'id' => 502, 'entity_type' => 'syllabus', 'entity_id' => 10, 'language_code' => 'und', 'role' => 'subtitle', 'readiness_status' => 'ready' ],
            [ 'id' => 503, 'entity_type' => 'syllabus', 'entity_id' => 10, 'language_code' => 'PL', 'role' => 'main', 'readiness_status' => 'ready' ],
            [ 'id' => 504, 'entity_type' => 'syllabus', 'entity_id' => 11, 'language_code' => 'DE', 'role' => 'main', 'readiness_status' => 'ready' ],
        ],
        'history_course_status' => 'withdrawn',
        'history_revision_state' => 'published',
        'history_snapshot' => [
            'course' => [ 'id' => 41, 'status' => 'published' ],
            'languages' => [ [ 'language' => 'de', 'status' => 'published', 'source' => false ] ],
            'localizations' => [ [ 'id' => 901, 'entity_type' => 'syllabus', 'entity_id' => 999, 'language_code' => 'de', 'workflow_status' => 'published', 'is_stale' => false, 'title' => 'Legacy German text' ] ],
            'media_tracks' => [ [ 'id' => 902, 'entity_type' => 'syllabus', 'entity_id' => 999, 'language_code' => 'de', 'role' => 'main', 'readiness_status' => 'ready' ] ],
            'attachments' => [
                [ 'id' => 21, 'document_options' => $stored_option ],
            ],
        ],
        'course_relationships' => [ [ 'user_id' => 7, 'role' => 'lead', 'sort_order' => 1 ] ],
        'syllabus_relationships' => [ [ 'syllabus_id' => 10, 'user_id' => 8, 'role' => 'author' ] ],
        'features' => [ 'learning_profiles' => true ],
        'profile' => [ 'course_id' => 41, 'progress_mode' => 'sequential', 'quizzes_enabled' => 1 ],
        'profile_error' => null,
        'profile_issues' => [],
        'would_create_learning_profile' => true,
        'assessment_snapshot' => [
            'assessments' => [ [ 'id' => 71, 'status' => 'published' ] ],
            'placements' => [ [ 'id' => 72, 'assessment_id' => 71, 'status' => 'published' ] ],
        ],
        'assessment_error' => null,
        'pending_assessment_revisions' => [ [ 'assessment_id' => 71, 'assessment_revision_id' => null, 'would_create' => true ] ],
        'localization_error_stage' => null,
        'localization_error' => null,
        'media_read_error' => false,
        'localization_calls' => [],
        'contributor_calls' => [],
        'feature_calls' => [],
        'profile_calls' => [],
        'assessment_calls' => [],
    ];
}

function publication_builder_setup( array $overrides = [] ) {
    $state = publication_builder_default_state();
    foreach ( $overrides as $key => $value ) $state[$key] = $value;
    $GLOBALS['publication_builder_state'] = $state;
    $GLOBALS['wpdb'] = new Publication_Builder_Test_DB();
    return [ $GLOBALS['wpdb'], new IARF_LMS_Publication_Service() ];
}

function publication_builder_invoke( $service, $course_id = 41, $read_only = true ) {
    $method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'build_snapshot' );
    $method->setAccessible( true );
    return $method->invoke( $service, $course_id, $read_only );
}

function publication_builder_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication snapshot builder test failed: {$message}\n" );
        exit( 1 );
    }
}

// Literal contract payload from the HEAD 76e7bf3 baseline builder shape.
// All IDs, labels, and service records are synthetic fixture values; the
// expected JSON is intentionally independent of the fixture constructor.
function publication_builder_golden() {
    return json_decode( <<<'JSON'
{
  "schema": 2,
  "course": {
    "id": 41,
    "title": "Source course",
    "description": "Course description",
    "source_language": "en",
    "status": "published",
    "publication_state": "published",
    "sync_state": "idle",
    "content_revision": 17,
    "custom_marker": "preserve-me",
    "units_open": "all",
    "hour_before_reminder": 0
  },
  "syllabus": [
    {"id": 10, "course_id": 41, "parent_id": 0, "sort_order": 1, "title": "Session one", "content": "First session", "header_layout": "split"},
    {"id": 11, "course_id": 41, "parent_id": 10, "sort_order": 2, "title": "Session two", "content": "Second session", "header_layout": null}
  ],
  "attachments": [
    {
      "id": 21,
      "course_id": 41,
      "syllabus_id": 10,
      "sort_order": 1,
      "title": "Primary reading",
      "url": "",
      "library_item_id": 0,
      "library_sync_mode": "owned",
      "document_options": "[{\"library_item_id\":200,\"version_ids\":[7,9],\"preferred_languages\":[\"pl\"],\"label\":\"PL edition\",\"suitability\":\"complete\",\"scope_note\":\"Translated volume\"}]"
    }
  ],
  "course_relationships": [ {"user_id": 7, "role": "lead", "sort_order": 1} ],
  "syllabus_relationships": [ {"syllabus_id": 10, "user_id": 8, "role": "author"} ],
  "languages": [
    {"language": "en", "source": true, "status": "published", "completion_percent": 100, "delivery_level": "full"},
    {"language": "PL", "status": "published", "workflow_status": "published", "completion_percent": 60, "delivery_level": "full", "has_translated_session": true, "carried_forward": false}
  ],
  "localizations": [
    {"id": 101, "entity_type": "course", "entity_id": 41, "language_code": "pl", "workflow_status": "published", "is_stale": false, "title": "Kurs", "source_hash": "course-hash", "status": "published", "carried_forward": false},
    {"id": 102, "entity_type": "syllabus", "entity_id": 10, "language_code": "pl", "workflow_status": "published", "is_stale": false, "title": "Sesja", "source_hash": "syllabus-10-hash", "status": "published", "carried_forward": false},
    {"id": 103, "entity_type": "attachment", "entity_id": 21, "language_code": "pl", "workflow_status": "published", "is_stale": false, "title": "Lektura", "source_hash": "attachment-21-hash", "status": "published", "carried_forward": false}
  ],
  "media_tracks": [
    {"id": 501, "entity_type": "syllabus", "entity_id": 10, "language_code": "en", "role": "main", "readiness_status": "ready", "carried_forward": false},
    {"id": 502, "entity_type": "syllabus", "entity_id": 10, "language_code": "und", "role": "subtitle", "readiness_status": "ready", "carried_forward": false},
    {"id": 503, "entity_type": "syllabus", "entity_id": 10, "language_code": "PL", "role": "main", "readiness_status": "ready", "carried_forward": false}
  ],
  "learning_operations": {
    "schema": 1,
    "profile": {"course_id": 41, "progress_mode": "sequential", "quizzes_enabled": 1},
    "completion_rule_set": null,
    "certificate_template": null,
    "assessments": [ {"id": 71, "status": "published"} ],
    "placements": [ {"id": 72, "assessment_id": 71, "status": "published"} ]
  },
  "calendar_image_intents": [],
  "document_validation": {
    "warnings": [
      {"attachment_id": 21, "code": "document_validation_deferred", "message": "Document alternatives match the last published pins; Library validation was deferred."}
    ]
  },
  "translation_workflow": {
    "working_languages": [
      {"language": "en", "status": "draft", "completion_percent": 100, "delivery_level": "full"},
      {"language": "PL", "status": "approved", "completion_percent": 60, "delivery_level": "full"},
      {"language": "DE", "status": "approved", "completion_percent": 100, "delivery_level": "text"}
    ],
    "carried_forward_languages": []
  }
}
JSON
    , true, 512, JSON_THROW_ON_ERROR );
}

function publication_builder_test_successful_golden() {
    [ $db, $service ] = publication_builder_setup();
    $snapshot = publication_builder_invoke( $service, 41, true );
    publication_builder_assert( ! is_wp_error( $snapshot ), 'representative candidate unexpectedly failed: ' . ( is_wp_error( $snapshot ) ? $snapshot->get_error_code() : '' ) );
    $golden = publication_builder_golden();
    $json_flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $expected_json = wp_json_encode( $golden, $json_flags );
    $actual_json = wp_json_encode( $snapshot, $json_flags );
    publication_builder_assert( is_string( $expected_json ) && is_string( $actual_json ) && $expected_json === $actual_json, 'full snapshot JSON differs from the literal schema-2 golden.' );
    publication_builder_assert( [] === $snapshot['calendar_image_intents'] && ! array_key_exists( 'calendar_image_intents', $snapshot['course'] ) && ! array_key_exists( 'calendar_image_intents', $snapshot['syllabus'][0] ), 'Calendar image identities were not kept in an outer snapshot map.' );

    $expected_trace = [
        [ 'prepare', 'course' ], [ 'get_row', 'course' ],
        [ 'prepare', 'syllabus' ], [ 'get_results', 'syllabus' ],
        [ 'prepare', 'syllabus_ids' ], [ 'get_col', 'syllabus_ids' ],
        [ 'prepare', 'attachments' ], [ 'get_results', 'attachments' ],
        [ 'prepare', 'last_published_snapshot' ], [ 'get_var', 'last_published_snapshot' ],
    ];
    publication_builder_assert( $expected_trace === $db->trace, 'builder and real historical reader did not issue the expected ordered bounded reads.' );
    publication_builder_assert( 5 === count( $db->prepare_calls ) && [ [ 41 ], [ 41 ], [ 41 ], [ 41 ], [ 41 ] ] === array_column( $db->prepare_calls, 'arguments' ), 'prepared query count or course-ID binding changed.' );
    publication_builder_assert( [ ARRAY_A, ARRAY_A ] === $db->result_modes && [ ARRAY_A ] === $db->row_modes, 'course, syllabus, and attachment result modes changed.' );
    publication_builder_assert( 0 === $db->writes, 'read-only builder wrote to the database.' );

    $state = $GLOBALS['publication_builder_state'];
    publication_builder_assert( [ [ 'course', 41 ], [ 'syllabus', 41, [ 10, 11 ] ] ] === $state['contributor_calls'], 'relationship providers received the wrong course or ordered syllabus IDs.' );
    publication_builder_assert( [
        [ 'get_course_languages', [ 41, true ] ],
        [ 'get_source_entities', [ 41 ] ],
        [ 'get_localizations', [ 41, [], true ] ],
        [ 'get_media_tracks', [ 41, false ] ],
    ] === array_slice( $state['localization_calls'], 0, 4 ), 'localization inputs were requested with unexpected scopes or working flags.' );
    $coverage_call = $state['localization_calls'][4] ?? null;
    publication_builder_assert( is_array( $coverage_call ) && 'add_learning_content_coverage' === $coverage_call[0] && 41 === $coverage_call[1][0] && true === $coverage_call[1][2], 'coverage computation did not receive the current course and working mode.' );
	publication_builder_assert(
		$state['languages'] === $coverage_call[1][1]
		&& array_values( array_intersect_key( $state['localizations'], array_flip( array( 0, 1, 2, 5, 8 ) ) ) ) === $coverage_call[1][3]
		&& $state['syllabus'] === $coverage_call[1][4] && $state['tracks'] === $coverage_call[1][5],
		'Coverage did not receive the current graph inputs and reviewed source fences.'
	);

    $metadata = ( new ReflectionProperty( IARF_LMS_Publication_Service::class, 'last_preview_build_metadata' ) );
    $metadata->setAccessible( true );
    publication_builder_assert( [ 'would_create_learning_profile' => true, 'pending_assessment_revisions' => $state['pending_assessment_revisions'] ] === $metadata->getValue( $service ), 'read-only allocation metadata was not forwarded into the builder result state.' );
    publication_builder_assert( [ [ 'snapshot', 41, true ], [ 'validate', 41, $state['profile'] ] ] === $state['profile_calls'], 'profile service did not receive read_only=true and the expected profile.' );
    publication_builder_assert( [ [ 41, 77, true ] ] === $state['assessment_calls'], 'assessment service did not receive the current course, actor, and read_only=true.' );

    $second = publication_builder_invoke( $service, 41, false );
    publication_builder_assert( ! is_wp_error( $second ), 'second builder call unexpectedly failed.' );
    publication_builder_assert( [ [ 'snapshot', 41, true ], [ 'validate', 41, $state['profile'] ], [ 'snapshot', 41, false ], [ 'validate', 41, $state['profile'] ] ] === $GLOBALS['publication_builder_state']['profile_calls'], 'profile read_only flag was not forwarded on both calls.' );
    publication_builder_assert( [ [ 41, 77, true ], [ 41, 77, false ] ] === $GLOBALS['publication_builder_state']['assessment_calls'], 'assessment read_only flag was not forwarded on both calls.' );
    publication_builder_assert( [ 'would_create_learning_profile' => false, 'pending_assessment_revisions' => [] ] === $metadata->getValue( $service ), 'a repeated build did not reset preview allocation metadata before read_only=false.' );

    $GLOBALS['publication_builder_state']['attachments'] = [];
    $empty = publication_builder_invoke( $service, 41, true );
    publication_builder_assert( ! is_wp_error( $empty ) && [] === $empty['attachments'], 'same service instance did not build a successful empty-attachments snapshot.' );
    publication_builder_assert( [ 'warnings' => [] ] === $empty['document_validation'], 'document warnings leaked from a previous successful build.' );
}

function publication_builder_test_extracted_builder_api() {
    $json_flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $expected_json = wp_json_encode( publication_builder_golden(), $json_flags );

    [ , $service ] = publication_builder_setup();
    $service_snapshot = publication_builder_invoke( $service, 41, true );
    publication_builder_assert( ! is_wp_error( $service_snapshot ) && $expected_json === wp_json_encode( $service_snapshot, $json_flags ), 'service delegate changed the baseline golden payload.' );

    publication_builder_setup();
    $builder = new IARF_LMS_Publication_Snapshot_Builder();
    $metadata = [ 'caller_value' => 'replace-me' ];
    $direct_snapshot = $builder->build( 41, true, $metadata );
    publication_builder_assert( ! is_wp_error( $direct_snapshot ) && $expected_json === wp_json_encode( $direct_snapshot, $json_flags ), 'direct builder output differs from the service golden.' );
    publication_builder_assert( [ 'would_create_learning_profile' => true, 'pending_assessment_revisions' => $GLOBALS['publication_builder_state']['pending_assessment_revisions'] ] === $metadata, 'direct builder did not reset and populate caller-provided metadata.' );

    publication_builder_setup();
    $default_builder = new IARF_LMS_Publication_Snapshot_Builder();
    $default_snapshot = $default_builder->build( 41 );
    publication_builder_assert( ! is_wp_error( $default_snapshot ) && $expected_json === wp_json_encode( $default_snapshot, $json_flags ), 'omitted builder arguments changed the schema-2 payload.' );
    publication_builder_assert( [ [ 'snapshot', 41, false ], [ 'validate', 41, $GLOBALS['publication_builder_state']['profile'] ] ] === $GLOBALS['publication_builder_state']['profile_calls'], 'omitted read_only argument did not default to false for the profile service.' );
    publication_builder_assert( [ [ 41, 77, false ] ] === $GLOBALS['publication_builder_state']['assessment_calls'], 'omitted read_only argument did not default to false for the assessment service.' );
}

function publication_builder_test_missing_course_and_localization_errors() {
    [ $db, $service ] = publication_builder_setup( [ 'course_missing' => true ] );
    $missing = publication_builder_invoke( $service );
    publication_builder_assert( is_wp_error( $missing ) && 'course_not_found' === $missing->get_error_code() && [ 'status' => 404 ] === $missing->get_error_data(), 'missing course did not return the course_not_found error.' );
    publication_builder_assert( [ [ 'prepare', 'course' ], [ 'get_row', 'course' ] ] === $db->trace, 'missing course caused downstream reads.' );

    foreach ( [ 'course_languages', 'source_entities', 'localizations', 'media_tracks' ] as $stage ) {
        [ $db, $service ] = publication_builder_setup();
        $error = new WP_Error( 'fixture_' . $stage, 'Configured localization failure.', [ 'stage' => $stage ] );
        $GLOBALS['publication_builder_state']['localization_error_stage'] = $stage;
        $GLOBALS['publication_builder_state']['localization_error'] = $error;
        $result = publication_builder_invoke( $service );
        publication_builder_assert( $error === $result, "{$stage} localization error was not returned unchanged." );
        publication_builder_assert( 0 === $db->writes, "{$stage} localization failure wrote to the database." );
    }
}

function publication_builder_test_feature_profile_and_assessment_errors() {
    [ , $service ] = publication_builder_setup( [ 'features' => [ 'assessments' => true, 'learning_profiles' => false ] ] );
    $feature_error = publication_builder_invoke( $service );
    publication_builder_assert( is_wp_error( $feature_error ) && 'learning_profile_rollout_required' === $feature_error->get_error_code() && 409 === $feature_error->get_error_data()['status'], 'dependent learning feature without profiles was accepted.' );
    publication_builder_assert( [] === $GLOBALS['publication_builder_state']['profile_calls'], 'profile service ran before the dependent-feature guard.' );

    [ , $service ] = publication_builder_setup();
    $profile_error = new WP_Error( 'fixture_profile_read', 'Profile fixture failed.' );
    $GLOBALS['publication_builder_state']['profile_error'] = $profile_error;
    publication_builder_assert( $profile_error === publication_builder_invoke( $service ), 'profile snapshot error was not returned unchanged.' );

    [ , $service ] = publication_builder_setup();
    $GLOBALS['publication_builder_state']['profile_issues'] = [ [ 'code' => 'incomplete_profile', 'field' => 'progress_mode' ] ];
    $profile_validation = publication_builder_invoke( $service );
    publication_builder_assert( is_wp_error( $profile_validation ) && 'learning_profile_publication_invalid' === $profile_validation->get_error_code() && [ [ 'code' => 'incomplete_profile', 'field' => 'progress_mode' ] ] === $profile_validation->get_error_data()['issues'], 'profile publication issues were not surfaced with their issue details.' );

    [ , $service ] = publication_builder_setup();
    $assessment_error = new WP_Error( 'fixture_assessment_read', 'Assessment fixture failed.' );
    $GLOBALS['publication_builder_state']['assessment_error'] = $assessment_error;
    publication_builder_assert( $assessment_error === publication_builder_invoke( $service ), 'assessment snapshot error was not returned unchanged.' );
}

function publication_builder_test_media_read_failure( $stage ) {
    $tracks = 'tracks' === $stage ? [] : [
        [ 'id' => 501, 'entity_type' => 'syllabus', 'entity_id' => 10, 'language_code' => 'en', 'role' => 'main', 'readiness_status' => 'ready', 'sources' => [] ],
    ];
    foreach ( [ true, false ] as $read_only ) {
        [ $db, $service ] = publication_builder_setup( [ 'media_read_error' => true, 'tracks' => $tracks ] );
        $history = $GLOBALS['publication_builder_state']['history_snapshot'];
        $result = publication_builder_invoke( $service, 41, $read_only );
        publication_builder_assert( is_wp_error( $result ) && 'publication_media_read_failed' === $result->get_error_code() && [ 'status' => 503 ] === $result->get_error_data(), "{$stage} SQL failure was accepted as an empty or incomplete media snapshot." );
        $state = $GLOBALS['publication_builder_state'];
        publication_builder_assert( 4 === count( $state['localization_calls'] ) && 'get_media_tracks' === $state['localization_calls'][3][0], "{$stage} failure reached downstream coverage computation." );
        publication_builder_assert( [] === $state['profile_calls'] && [] === $state['assessment_calls'] && [] === $state['contributor_calls'], "{$stage} failure reached downstream allocation/providers." );
        publication_builder_assert( 0 === $db->writes && $history === $state['history_snapshot'], "{$stage} failure changed the retained publication." );
    }
}

function publication_builder_test_empty_media() {
    [ $db, $service ] = publication_builder_setup( [ 'tracks' => [] ] );
    $result = publication_builder_invoke( $service );
    publication_builder_assert( ! is_wp_error( $result ) && [] === $result['media_tracks'] && 0 === $db->writes, 'a successful empty media read was rejected.' );
}

/** Verify current review hashes before coverage and candidate projection. */
function publication_builder_test_current_source_hashes(): void {
	foreach ( array( 0, 1, 2 ) as $index ) {
		foreach ( array( 'mismatch', 'missing', 'empty', 'null', 'malformed' ) as $fault ) {
			[ $db, $service ] = publication_builder_setup();
			$state            = &$GLOBALS['publication_builder_state'];
			$history          = $state['history_snapshot'];
			$identity         = $state['localizations'][ $index ]['id'];
			if ( 'missing' === $fault ) {
				unset( $state['localizations'][ $index ]['source_hash'] );
			} else {
				$values = array(
					'mismatch'  => 'unmarked-old-hash',
					'empty'     => '',
					'null'      => null,
					'malformed' => array( 'unexpected' ),
				);
				$state['localizations'][ $index ]['source_hash'] = $values[ $fault ];
			}
			$result = publication_builder_invoke( $service );
			publication_builder_assert( ! is_wp_error( $result ), 'Hash refusal unexpectedly blocked the unrelated candidate.' );
			$working  = array_values( array_filter( $result['localizations'], static fn( $row ) => empty( $row['carried_forward'] ) ) );
			$expected = array_values( array_diff( array( 101, 102, 103 ), array( $identity ) ) );
			publication_builder_assert( array_column( $working, 'id' ) === $expected, 'A noncurrent review hash entered the candidate.' );
			$coverage = $state['localization_calls'][4][1][3];
			publication_builder_assert( array_values( array_diff( array( 101, 102, 103, 106, 109 ), array( $identity ) ) ) === array_column( $coverage, 'id' ), 'Coverage did not receive exactly the current reviewed units.' );
			$retained = ( new IARF_LMS_Published_Snapshot_Reader() )->get( 41, false );
			publication_builder_assert( $history === $retained && ! isset( $retained['localizations'][0]['source_hash'] ), 'The retained immutable snapshot was rehashed or altered.' );
			publication_builder_assert( 0 === $db->writes && $history === $state['history_snapshot'], 'Hash validation mutated working or historical state.' );
		}
	}
}

function publication_builder_test_new_document_option_error() {
    $new_option = [
        'library_item_id' => 201,
        'version_ids' => [ 12 ],
        'preferred_languages' => [ 'de' ],
        'label' => 'New German edition',
        'suitability' => 'complete',
        'scope_note' => 'New working alternative',
    ];
    $attachments = publication_builder_default_state()['attachments'];
    $attachments[0]['document_options'] = wp_json_encode( [ $new_option ] );
    [ , $service ] = publication_builder_setup( [ 'attachments' => $attachments ] );
    $result = publication_builder_invoke( $service );
    publication_builder_assert(
        is_wp_error( $result ),
        'builder must propagate the real resolver error for a new unvalidated alternative; current result is ' . ( is_array( $result ) ? 'a snapshot whose attachments field is ' . gettype( $result['attachments'] ?? null ) : gettype( $result ) )
    );
    publication_builder_assert( 'library_unavailable_document_validation' === $result->get_error_code(), 'resolver error code changed at the builder boundary.' );
    publication_builder_assert( [ 'status' => 503, 'attachment_id' => 21, 'library_item_id' => 201 ] === $result->get_error_data(), 'resolver error data changed at the builder boundary.' );
}

/**
 * Prove retired aliases affect neither the new payload nor its copied input rows.
 *
 * @return void
 */
function publication_builder_test_retired_flat_copies(): void {
	$state                              = publication_builder_default_state();
	$state['attachments'][0]['url']     = 'https://assets.example/independent-reading.pdf';
	$state['attachments'][0]['context'] = 'independent-reading-context';
	$state['attachments'][0]['root_library_item_id'] = 200;
	$state['syllabus'][0]['library_item_id']         = 0;
	$state['syllabus'][0]['root_library_item_id']    = 200;
	$state['tracks'][0]['sources']                   = array(
		array(
			'id'                 => 801,
			'library_version_id' => 901,
			'provider'           => 'library',
			'readiness_status'   => 'ready',
		),
	);
	publication_builder_setup( $state );
	$baseline = ( new IARF_LMS_Publication_Snapshot_Builder() )->build( 41, true );
	publication_builder_assert( is_array( $baseline ), 'Canonical baseline unexpectedly failed.' );
	foreach ( array( 9001, 'stale-flat-media', array( 'malformed' ) ) as $flat ) {
		$variant = $state;
		foreach ( array( 'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'file_version_id', 'subtitle_version_id', 'recording_url', 'subtitle_language', 'original_filename', 'is_encrypted' ) as $field ) {
			$variant['syllabus'][0][ $field ] = $flat;
		}
		foreach ( array( 'file_version_id', 'gdrive_file_id', 'original_filename', 'is_encrypted' ) as $field ) {
			$variant['attachments'][0][ $field ] = $flat;
		}
		publication_builder_setup( $variant );
		$input_syllabus    = $variant['syllabus'];
		$input_attachments = $variant['attachments'];
		$history           = $variant['history_snapshot'];
		$input_bytes       = wp_json_encode( array( $input_syllabus, $input_attachments, $history ) );
		$actual            = ( new IARF_LMS_Publication_Snapshot_Builder() )->build( 41, true );
		$current           = $GLOBALS['publication_builder_state'];
		publication_builder_assert( $baseline === $actual, 'Retired flat values altered the new canonical payload or independent metadata.' );
		publication_builder_assert( $input_syllabus === $current['syllabus'] && $input_attachments === $current['attachments'] && $history === $current['history_snapshot'] && wp_json_encode( array( $current['syllabus'], $current['attachments'], $current['history_snapshot'] ) ) === $input_bytes, 'Building the payload altered mutable or historical input bytes.' );
		publication_builder_assert( $actual['syllabus'] === $current['localization_calls'][4][1][4], 'Coverage consumed stale flat syllabus fields.' );
		publication_builder_assert( 'https://assets.example/independent-reading.pdf' === $actual['attachments'][0]['url'] && $baseline['media_tracks'] === $actual['media_tracks'], 'Independent URL or canonical content changed.' );
	}
}

/**
 * Exercise one shared finite failure matrix for both actual structural reads.
 *
 * @return void
 */
function publication_builder_test_structural_reads(): void {
	$faults = array(
		array( 'structure_read_raw' => false ),
		array( 'structure_read_raw' => null ),
		array( 'structure_read_raw' => 'malformed' ),
		array( 'structure_read_diagnostic' => 'Private structural diagnostic must not escape.' ),
		array( 'structure_read_diagnostic' => null ),
		array( 'structure_read_diagnostic' => false ),
		array( 'structure_read_throw' => true ),
		array( 'structure_prepare_raw' => false ),
		array( 'structure_prepare_raw' => '' ),
		array( 'structure_prepare_throw' => true ),
	);
	foreach ( array( 'syllabus', 'attachments' ) as $kind ) {
		foreach ( $faults as $fault ) {
			list( $db, $service ) = publication_builder_setup( array_merge( $fault, array( 'structure_fault_kind' => $kind ) ) );
			$before               = $GLOBALS['publication_builder_state'];
			$result               = publication_builder_invoke( $service );
			$current              = $GLOBALS['publication_builder_state'];
			publication_builder_assert( is_wp_error( $result ) && 'publication_structure_read_failed' === $result->get_error_code() && 'Course publication content could not be read.' === $result->get_error_message() && array( 'status' => 503 ) === $result->get_error_data(), 'Structural read failure escaped its finite error.' );
			$preparation_failed = array_key_exists( 'structure_prepare_raw', $fault ) || isset( $fault['structure_prepare_throw'] );
			publication_builder_assert( array( $preparation_failed ? 'prepare' : 'get_results', $kind ) === $db->trace[ count( $db->trace ) - 1 ] && ( 'syllabus' === $kind ? 4 : 8 ) - ( $preparation_failed ? 1 : 0 ) === count( $db->trace ) && 0 === $db->writes && array() === $current['contributor_calls'], 'Structural refusal issued downstream reads or writes.' );
			publication_builder_assert( $before['syllabus'] === $current['syllabus'] && $before['attachments'] === $current['attachments'] && $before['history_snapshot'] === $current['history_snapshot'], 'Structural refusal altered mutable or retained content.' );
			if ( 'syllabus' === $kind ) {
				publication_builder_assert( 3 === count( $current['localization_calls'] ) && array() === $current['profile_calls'] && array() === $current['assessment_calls'], 'Failed syllabus read reached coverage or allocation.' );
			}
			if ( array_key_exists( 'structure_read_diagnostic', $fault ) ) {
				publication_builder_assert( $fault['structure_read_diagnostic'] === $db->last_error, 'Structural refusal cleared its driver diagnostic.' );
			}
		}
	}
	list( $db, $service )            = publication_builder_setup(
		array(
			'syllabus'     => array(),
			'attachments'  => array(),
			'syllabus_ids' => array(),
		)
	);
	$empty                           = publication_builder_invoke( $service );
	$expected                        = publication_builder_golden();
	$expected['syllabus']            = array();
	$expected['attachments']         = array();
	$expected['document_validation'] = array( 'warnings' => array() );
	publication_builder_assert( $expected === $empty && 0 === $db->writes, 'Valid empty structural inputs changed downstream payload behavior.' );
	publication_builder_assert( array( 'get_var', 'last_published_snapshot' ) === $db->trace[ count( $db->trace ) - 1 ] && array( array( 'course', 41 ), array( 'syllabus', 41, array() ) ) === $GLOBALS['publication_builder_state']['contributor_calls'], 'Empty structural inputs skipped established downstream reads/providers.' );
}

function publication_builder_test_session_header_layout() {
    // A parent row from before the column existed carries no layout key and
    // publishes null (inherit the course); an invalid stored value also
    // publishes null, and an occurrence never publishes its own layout.
    [ , $service ] = publication_builder_setup( [
        'syllabus' => [
            [ 'id' => 10, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Legacy session', 'content' => 'No layout key' ],
            [ 'id' => 11, 'course_id' => 41, 'parent_id' => 10, 'sort_order' => 2, 'title' => 'Occurrence', 'content' => 'Stray layout', 'header_layout' => 'split' ],
            [ 'id' => 12, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 3, 'title' => 'Invalid session', 'content' => 'Bogus layout', 'header_layout' => 'bogus' ],
        ],
        'syllabus_ids' => [ 10, 11, 12 ],
    ] );
    $snapshot = publication_builder_invoke( $service );
    publication_builder_assert( ! is_wp_error( $snapshot ), 'session layout normalization snapshot unexpectedly failed.' );
    publication_builder_assert(
        array_key_exists( 'header_layout', $snapshot['syllabus'][0] ) && null === $snapshot['syllabus'][0]['header_layout']
        && null === $snapshot['syllabus'][1]['header_layout']
        && null === $snapshot['syllabus'][2]['header_layout'],
        'Snapshot did not normalise missing, occurrence, and invalid session layouts to null.'
    );
}

if ( in_array( '--invalid-document', $argv, true ) ) {
    publication_builder_test_new_document_option_error();
    echo "LMS publication snapshot builder invalid-document test passed.\n";
    exit( 0 );
}

foreach ( [ 'tracks', 'sources' ] as $stage ) {
    if ( in_array( '--media-read-failure=' . $stage, $argv, true ) ) {
        publication_builder_test_media_read_failure( $stage );
        echo "LMS publication {$stage} read failure test passed.\n";
        exit( 0 );
    }
}

publication_builder_test_successful_golden();
publication_builder_test_extracted_builder_api();
publication_builder_test_missing_course_and_localization_errors();
publication_builder_test_feature_profile_and_assessment_errors();
publication_builder_test_new_document_option_error();
publication_builder_test_media_read_failure( 'tracks' );
publication_builder_test_media_read_failure( 'sources' );
publication_builder_test_empty_media();
publication_builder_test_current_source_hashes();
publication_builder_test_retired_flat_copies();
publication_builder_test_structural_reads();
publication_builder_test_session_header_layout();
echo "LMS publication snapshot builder characterization passed.\n";
