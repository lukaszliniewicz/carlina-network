<?php
declare(strict_types=1);

/**
 * Transaction contract for the actual LMS CourseService and LocalizationService.
 *
 * The wpdb double is deliberately narrow and stateful. It models the fixed
 * local rows exercised here; it is not MySQL, provider, migration, or full
 * syllabus coverage.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );

if ( ! class_exists( 'WP_Error' ) ) {
    final class WP_Error {
        private string $code;
        private string $message;
        private $data;
        public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: ''; } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); } }
if ( ! function_exists( 'sanitize_textarea_field' ) ) { function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); } }
if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); } }
if ( ! function_exists( 'wp_kses_post' ) ) { function wp_kses_post( $value ): string { return (string) $value; } }
if ( ! function_exists( 'rest_url' ) ) {
	/**
	 * Return the finite fixture's REST base.
	 *
	 * @param string $path Fixed route suffix.
	 * @return string
	 */
	function rest_url( $path ): string {
		return 'https://site.example/wp-json/' . $path;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( $value ): string { return trim( (string) $value ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); } }

if ( ! class_exists( 'IARF_LMS_Contributor_Service' ) ) {
    /** The only collaborator stub used by these write paths. */
    final class IARF_LMS_Contributor_Service {
        public const ROLE_ORGANISER = 'organiser';
        public function admit_course_profiles( $contributors = null, $organisers = null ) {
            global $wpdb;
            $profiles = [];
            foreach ( array_merge( (array) $contributors, (array) $organisers ) as $row ) {
                $id = (int) ( $row['library_author_id'] ?? 0 );
                if ( $id > 0 ) $profiles[$id] = [ 'id' => $id, 'author_type' => 'network', 'entity_type' => 'person', 'network_user_id' => 44 ];
            }
            $GLOBALS['iarf_course_writer_admission_calls'][] = $profiles;
            $wpdb->record_admission_event( $profiles );
            return $GLOBALS['iarf_course_writer_admission_error'] ?? $profiles;
        }
        public function save_for_course( $course_id, $contributors, $organisers, $notify = true, $classification_profiles = null ) {
            $GLOBALS['iarf_course_writer_contributor_calls'][] = [ 'kind' => 'course', 'course_id' => (int) $course_id, 'contributors' => $contributors, 'organisers' => $organisers, 'notify' => (bool) $notify, 'classification_profiles' => $classification_profiles ];
            return $GLOBALS['iarf_course_writer_contributor_error'] ?? true;
        }
        public function save_for_syllabus( $course_id, $syllabus_id, $contributors, $notify = true ) {
            $GLOBALS['iarf_course_writer_contributor_calls'][] = [ 'kind' => 'syllabus', 'course_id' => (int) $course_id, 'syllabus_id' => (int) $syllabus_id, 'contributors' => $contributors, 'notify' => (bool) $notify ];
            return $GLOBALS['iarf_course_writer_contributor_error'] ?? true;
        }
    }
}

if ( ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
    final class IARF_LMS_Permalink_Service {
        public static function unique_course_slug( $title ) { return 'fixture-new-course'; }
		/**
		 * Preserve the collaborator signature while returning a fixed fixture slug.
		 *
		 * @param int    $course_id Course identity, unused by the finite stub.
		 * @param string $title Lesson title, unused by the finite stub.
		 * @return string
		 */
		public static function unique_syllabus_slug( $course_id, $title ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Finite stand-in retains the actual collaborator signature and returns a fixed slug.
			return 'fixture-new-lesson';
		}
    }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( ...$arguments ): void {
        global $wpdb;
        $hook = (string) ( $arguments[0] ?? '' );
        $GLOBALS['iarf_course_writer_hooks'][] = [
            'hook' => $hook,
            'args' => array_slice( $arguments, 1 ),
            'transaction_open' => $wpdb instanceof IARF_Course_Writer_DB ? $wpdb->transaction_open : null,
            'revision' => $wpdb instanceof IARF_Course_Writer_DB ? (int) ( $wpdb->courses[9]['content_revision'] ?? 0 ) : null,
            'stored_state' => $wpdb instanceof IARF_Course_Writer_DB ? $wpdb->state() : null,
            'course_state' => $wpdb instanceof IARF_Course_Writer_DB ? [ 'title' => $wpdb->courses[9]['title'] ?? null, 'content_revision' => (int) ( $wpdb->courses[9]['content_revision'] ?? 0 ) ] : null,
        ];
        if ( $wpdb instanceof IARF_Course_Writer_DB ) $wpdb->record_hook_event( $GLOBALS['iarf_course_writer_hooks'][ array_key_last( $GLOBALS['iarf_course_writer_hooks'] ) ] );
        if ( $hook === ( $GLOBALS['iarf_course_writer_throw_hook'] ?? '' ) ) throw new RuntimeException( 'Fixture listener failure after commit.' );
    }
}

if ( ! class_exists( 'Free_Library_Transaction_State' ) ) {
	// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Self-contained CLI fixture carries this finite optional transaction collaborator.
	/** Finite caller-owned transaction evidence; no transaction controls. */
	final class Free_Library_Transaction_State {
		/**
		 * Return the current finite connection's transaction state.
		 *
		 * @param IARF_Course_Writer_DB $database Finite caller connection.
		 * @return bool
		 */
		public static function is_active( $database ) {
			return $database->transaction_open;
		}
	}
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
}

const IARF_CW_COURSES = 'wp_iarf_lms_courses';
const IARF_CW_SYLLABUS = 'wp_iarf_lms_syllabus';
const IARF_CW_ATTACHMENTS = 'wp_iarf_lms_attachments';
const IARF_CW_LOCALIZATIONS = 'wp_iarf_lms_localizations';
const IARF_CW_TRACKS = 'wp_iarf_lms_media_tracks';
const IARF_CW_VERSIONS = 'wp_free_library_item_versions';

if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return 0; } }
final class IARF_Course_Writer_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public bool $transaction_open = false;
    public $autocommit = 1;
    public bool $error_suppression = false;
    public array $events = [];
    public array $prepared_calls = [];
    public array $selects = [];
    public array $admission_events = [];
    public array $transaction_state_events = [];
    public array $unknown_operations = [];
    public array $courses = [];
    public array $syllabus = [];
    public array $attachments = [];
    public array $localizations = [];
    public array $versions = [];
	/**
	 * Canonical fixture tracks.
	 *
	 * @var array
	 */
	public array $tracks = array();
	/**
	 * Canonical fixture source rows.
	 *
	 * @var array
	 */
	public array $sources = array();
    private array $config;
    private ?array $snapshot = null;
    private ?array $pending_prepare = null;
    private $last_diagnostic_code = null;

    public function __construct( array $config = [] ) {
        $this->config = $config;
        $this->autocommit = $config['autocommit'] ?? 1;
        $this->transaction_open = ! empty( $config['transaction_open'] );
        $this->courses = [
			9  => array(
				'id'                    => 9,
				'source_language'       => 'en',
				'title'                 => 'Old',
				'description'           => 'Course body',
				'content_revision'      => 8,
				'published_revision_id' => 41,
				'publication_state'     => 'published',
				'sync_state'            => 'clean',
				'status'                => 'published',
				'library_sync_mode'     => 'owned',
				'type'                  => 'self-paced',
				'cover_mode'            => 'fixed',
				'header_layout'         => $config['initial_header_layout'] ?? 'immersive',
				'recording_plan'        => 'unspecified',
				'image_position_x'      => 50.0,
				'image_position_y'      => 50.0,
			),
            10 => [ 'id' => 10, 'source_language' => 'en', 'title' => 'Foreign', 'description' => 'Foreign body', 'content_revision' => 3, 'published_revision_id' => 17, 'publication_state' => 'published', 'sync_state' => 'clean', 'status' => 'published', 'type' => 'self-paced' ],
        ];
        if ( empty( $config['empty_children'] ) ) {
            $this->syllabus[2] = [
                'id' => 2, 'course_id' => 9, 'parent_id' => 0, 'title' => 'Lesson Old', 'description' => 'Lesson body', 'sort_order' => 0,
                'library_sync_mode' => 'owned', 'file_version_id' => 66, 'subtitle_version_id' => 77, 'gdrive_file_id' => 'lesson-drive',
                'is_encrypted' => 1, 'original_filename' => 'lesson.mp4', 'youtube_id' => 'abcdefghijk', 'subtitle_gdrive_id' => 'captions-en',
                'subtitle_language' => 'en', 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'start_date' => null,
                'image_attachment_id' => 0, 'image_position_x' => 50.0, 'image_position_y' => 50.0, 'image_fit' => null,
                'zoom_mode' => ! empty( $config['syllabus_zoom_meeting_id'] ) ? 'generated' : 'none', 'zoom_meeting_id' => (string) ( $config['syllabus_zoom_meeting_id'] ?? '' ), 'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '',
				'recording_plan' => 'planned',
            ];
            $this->attachments[101] = [
                'id' => 101, 'course_id' => 9, 'syllabus_id' => 2, 'sort_order' => 0, 'custom_title' => 'Material Old', 'description' => 'Source material',
                'library_item_id' => 444, 'library_sync_mode' => 'linked', 'file_version_id' => 55, 'gdrive_file_id' => '',
                'url' => 'https://source.example/material.pdf', 'original_filename' => 'source.pdf', 'context' => 'resource',
            ];
            $this->attachments[902] = [ 'id' => 902, 'course_id' => 10, 'syllabus_id' => 0, 'sort_order' => 0, 'custom_title' => 'Foreign material', 'description' => 'Foreign', 'library_item_id' => 9020, 'library_sync_mode' => 'linked', 'file_version_id' => 0, 'gdrive_file_id' => '', 'url' => '', 'original_filename' => 'foreign.pdf' ];
            $this->versions[55] = [ 'id' => 55, 'item_id' => 444, 'source_type' => 'local_file', 'source_value' => 'asset-55', 'source_hash' => str_repeat( 'a', 64 ), 'source_version_id' => 0, 'version_role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready' ];
			$this->tracks[602]      = array(
				'id'               => 602,
				'course_id'        => 9,
				'entity_type'      => 'attachment',
				'entity_id'        => 101,
				'role'             => 'main',
				'readiness_status' => 'ready',
				'is_default'       => 1,
				'sort_order'       => 0,
				'language_code'    => 'en',
				'timeline_group'   => 'original',
			);
			$this->sources[702]     = array(
				'id'                 => 702,
				'track_id'           => 602,
				'library_version_id' => 55,
				'readiness_status'   => 'ready',
				'is_default'         => 1,
			);
		}
		if ( ! empty( $config['metadata_media'] ) ) {
			// Non-normalized preimages make omission distinguishable from copying/coercion.
			$this->syllabus[2]['file_version_id']        = '00066';
			$this->syllabus[2]['subtitle_version_id']    = '00077';
			$this->syllabus[2]['is_encrypted']           = '01';
			$this->syllabus[2]['subtitle_language']      = 'EN';
			$this->attachments[101]['file_version_id']   = '00055';
			$this->attachments[101]['gdrive_file_id']    = ' retained-drive ';
			$this->attachments[101]['is_encrypted']      = '01';
			$this->attachments[101]['original_filename'] = ' <retained>.pdf ';
			$this->attachments[101]['document_options']  = '[{"library_item_id":445,"version_ids":[56],"preferred_languages":[],"label":"","suitability":"unknown","scope_note":""}]';
			$this->versions[56]                          = array(
				'id'      => 56,
				'item_id' => 445,
			);
			$this->tracks[601]                           = array(
				'id'                 => 601,
				'course_id'          => 9,
				'entity_type'        => 'syllabus',
				'entity_id'          => 2,
				'role'               => 'video',
				'library_version_id' => 66,
			);
			$this->sources[701]                          = array(
				'id'       => 701,
				'track_id' => 601,
				'provider' => 'library',
			);
        }
        if ( ! empty( $config['staleness_row'] ) ) {
            $this->localizations[301] = [ 'id' => 301, 'course_id' => 9, 'entity_type' => 'course', 'entity_id' => 9, 'language_code' => 'pl', 'workflow_status' => 'approved', 'title' => 'Kurs', 'description' => 'Opis', 'revision' => 1, 'translator_user_id' => 0, 'reviewer_user_id' => 0, 'source_hash' => $config['staleness_hash'] ?? 'fixture-source-hash', 'is_stale' => 0 ];
        }
    }

    private function norm( string $sql ): string { return trim( preg_replace( '/\s+/', ' ', str_replace( [ "\n", "\r", "\t" ], ' ', $sql ) ) ); }
    private function reject( string $message ): never { $this->unknown_operations[] = $message; throw new RuntimeException( $message ); }
    private function add_event( string $kind, array $detail = [] ): void { $this->events[] = [ 'kind' => $kind ] + $detail; }
    public function record_hook_event( array $detail ): void { $this->add_event( 'hook', $detail ); }
    public function record_admission_event( array $profiles ): void { $this->add_event( 'classification', [ 'profiles' => $profiles, 'active' => $this->transaction_open ] ); }

    public function suppress_errors( $suppress = true ): bool {
        $previous = $this->error_suppression;
        $this->error_suppression = (bool) $suppress;
        return $previous;
    }

    public function prepare( string $query, ...$arguments ): string {
        if ( null !== $this->pending_prepare ) $this->reject( 'prepare called before its prior query was consumed' );
        $bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
        $index = 0;
        $prepared = preg_replace_callback( '/%([dsfi])/', static function( array $m ) use ( $bindings, &$index ): string {
            if ( ! array_key_exists( $index, $bindings ) ) throw new RuntimeException( 'Too few prepared bindings.' );
            $value = $bindings[$index++];
            if ( 'd' === $m[1] ) return (string) (int) $value;
            if ( 'f' === $m[1] ) return (string) (float) $value;
            if ( 'i' === $m[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
        if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) throw new RuntimeException( 'Unsupported placeholder or prepared binding count.' );
        $call = [ 'sql' => $this->norm( $query ), 'bindings' => $bindings ];
        $this->prepared_calls[] = $call;
        $this->pending_prepare = $call + [ 'prepared' => $this->norm( $prepared ) ];
        return $prepared;
    }

    private function consume( string $query ): array {
        if ( null === $this->pending_prepare ) $this->reject( 'query method received SQL that was not prepared' );
        $p = $this->pending_prepare;
        $this->pending_prepare = null;
        if ( $p['prepared'] !== $this->norm( $query ) ) $this->reject( 'prepared SQL was changed before execution' );
        return $p;
    }

    private function course_revision_row( int $id ): ?object {
        if ( ! isset( $this->courses[$id] ) ) return null;
        $c = $this->courses[$id];
        return (object) array_intersect_key( $c, array_flip( [ 'id', 'source_language', 'content_revision', 'published_revision_id', 'publication_state', 'sync_state', 'status', 'title', 'description' ] ) );
    }

    private function course_for_output( array $row, $output ) { return ARRAY_A === $output ? $row : (object) $row; }

    public function get_row( string $query, $output = null ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
            $this->transaction_state_events[] = [ 'shape' => 'show_errors', 'output' => $output ];
            return null === $this->last_diagnostic_code ? [] : [ 'Code' => $this->last_diagnostic_code ];
        }
        $p = $this->consume( $query ); $sql = $p['prepared'];
        $this->selects[] = [ 'method' => 'get_row', 'sql' => $sql, 'bindings' => $p['bindings'], 'output' => $output ];
		if ( 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE' === $p['sql'] && 'wp_free_library_items' === $p['bindings'][0] && in_array( $p['bindings'][1], array( 444, 445 ), true ) && ARRAY_A === $output ) {
			return array( 'id' => $p['bindings'][1] );
		}
		if ( 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE' === $p['sql'] && 'wp_free_library_item_versions' === $p['bindings'][0] && 56 === $p['bindings'][1] && ARRAY_A === $output ) {
			return $this->versions[56];
		}
        if ( preg_match( '/^SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM wp_iarf_lms_courses WHERE id = (\d+) FOR UPDATE$/', $sql, $m ) ) {
            $id = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'revision_lock', 'id' => $id ] );
            if ( 'course_revision_locked_read_error' === ( $this->config['fail'] ?? '' ) ) { $this->last_error = 'Fixture locked course revision read failed.'; return null; }
            return $this->course_revision_row( $id );
        }
		if ( 'SELECT id, source_language, title, description, content_revision FROM wp_iarf_lms_courses WHERE id = %d' === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			if ( ! empty( $this->config['source_hash_missing'] ) ) {
				return null;
			}
			return array_intersect_key( $this->courses[9], array_flip( array( 'id', 'source_language', 'title', 'description', 'content_revision' ) ) );
		}
        if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_courses WHERE id = (\d+)$/', $sql, $m ) ) {
            $id = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'course_row', 'id' => $id ] );
            return isset( $this->courses[$id] ) ? (object) $this->courses[$id] : null;
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_syllabus WHERE id = (\d+) AND course_id = (\d+)$/', $sql, $m ) ) {
            $id = (int) $m[1]; $course_id = (int) $m[2]; $this->add_event( 'select', [ 'shape' => 'syllabus_item', 'id' => $id, 'course_id' => $course_id ] );
            return isset( $this->syllabus[$id] ) && (int) $this->syllabus[$id]['course_id'] === $course_id ? (object) $this->syllabus[$id] : null;
        }
        if ( preg_match( '/^SELECT (title|custom_title) AS title, description FROM (wp_iarf_lms_courses|wp_iarf_lms_syllabus|wp_iarf_lms_attachments) WHERE id = (\d+) AND (id|course_id) = (\d+) FOR UPDATE$/', $sql, $m ) ) {
            [ , $title_col, $table, $id, $owner_col, $course_id ] = $m; $id = (int) $id; $course_id = (int) $course_id;
            $this->add_event( 'select', [ 'shape' => 'source_locked', 'table' => $table, 'id' => $id, 'course_id' => $course_id ] );
            $row = $this->table_row_for_source( $table, $id, $course_id, $owner_col );
            if ( ! $row ) return null;
            return [ 'title' => $row['title'] ?? $row['custom_title'] ?? '', 'description' => $row['description'] ?? '' ];
        }
        $this->reject( 'Unknown get_row SQL: ' . $sql );
    }

    private function table_row_for_source( string $table, int $id, int $course_id, string $owner_col ): ?array {
        $rows = IARF_CW_COURSES === $table ? $this->courses : ( IARF_CW_SYLLABUS === $table ? $this->syllabus : $this->attachments );
        if ( ! isset( $rows[$id] ) ) return null;
        $row = $rows[$id];
        return (int) ( $row[$owner_col] ?? 0 ) === $course_id ? $row : null;
    }

    public function get_var( string $query ) {
        $this->last_error = '';
        $sql = $this->norm( $query );
        if ( 'SELECT @@session.autocommit' === $sql ) {
            $value = $this->autocommit;
            if ( ! empty( $this->config['autocommit_diagnostic'] ) ) {
                $this->last_error = 'Fixture autocommit read failed.';
                $this->last_diagnostic_code = 1105;
            }
            $this->transaction_state_events[] = [ 'shape' => 'autocommit', 'value' => $value, 'diagnostic_present' => '' !== $this->last_error ];
            return $value;
        }
        $p = $this->consume( $query ); $sql = $p['prepared'];
        $this->selects[] = [ 'method' => 'get_var', 'sql' => $sql, 'bindings' => $p['bindings'] ];
		if ( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s' === $p['sql'] && in_array( $p['bindings'][0], array( 'wp_free_library_items', 'wp_free_library_item_versions' ), true ) ) {
			return 'InnoDB';
		}
        if ( "SELECT COUNT(*) FROM wp_iarf_content_languages WHERE language_code = 'en' AND enabled = 1" === $sql ) { $this->add_event( 'select', [ 'shape' => 'enabled_language' ] ); return 1; }
        if ( preg_match( '/^SELECT content_revision FROM wp_iarf_lms_courses WHERE id = (\d+)$/', $sql, $m ) ) {
            $id = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'content_revision', 'id' => $id ] );
            if ( 'course_revision_scalar_read_error' === ( $this->config['fail'] ?? '' ) ) { $this->last_error = 'Fixture scalar course revision read failed.'; return null; }
            return $this->courses[$id]['content_revision'] ?? null;
        }
		if (
			'SELECT library_sync_mode FROM %i WHERE id = %d FOR UPDATE' === $p['sql']
			&& array( 'wp_iarf_lms_courses', 9 ) === $p['bindings']
		) {
			$id = (int) $p['bindings'][1];
			$this->add_event(
				'select',
				array(
					'shape' => 'library_sync_mode',
					'id'    => $id,
				)
			);
			return $this->courses[ $id ]['library_sync_mode'] ?? null;
		}
        if ( preg_match( '/^SHOW COLUMNS FROM `?(wp_iarf_lms_courses|wp_iarf_lms_syllabus)`? LIKE \'recording_plan\'$/', $sql, $m ) ) {
			$table = $m[1];
			$this->add_event( 'select', [ 'shape' => 'recording_plan_column', 'table' => $table ] );
			if ( in_array( $table, $this->config['recording_plan_metadata_errors'] ?? array(), true ) ) {
				$this->last_error = 'Injected recording-plan metadata failure';
				return 'recording_plan';
			}
			$missing = $this->config['missing_recording_plan_columns'] ?? [];
			return in_array( $table, (array) $missing, true ) ? null : 'recording_plan';
		}
        if ( preg_match( '/^SHOW COLUMNS FROM `?(wp_iarf_lms_syllabus)`? LIKE \'header_layout\'$/', $sql, $m ) ) {
			// The session layout column is absent in these fixtures: writers
			// must skip it in SQL (null writes stay no-ops).
			$this->add_event( 'select', [ 'shape' => 'session_header_layout_column', 'table' => $m[1] ] );
			return null;
		}
        if ( preg_match( '/^SELECT source_language FROM wp_iarf_lms_courses WHERE id = (\d+)$/', $sql, $m ) ) {
            $id = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'course_source_language', 'id' => $id ] );
            return $this->courses[$id]['source_language'] ?? null;
        }
        $this->reject( 'Unknown get_var SQL: ' . $sql );
    }

    public function get_results( string $query, $output = null ): array {
        $this->last_error = '';
        $p = $this->consume( $query ); $sql = $p['prepared'];
        if ( str_contains( $sql, 'FROM information_schema.TABLES' ) ) {
            $names = $p['bindings'];
            $omitted = $this->config['omit_tables'] ?? $this->config['omit'] ?? [];
            if ( ! is_array( $omitted ) ) $omitted = [ $omitted ];
            $rows = [];
            foreach ( $names as $name ) {
                $suffix = preg_replace( '/^' . preg_quote( $this->prefix, '/' ) . '/', '', (string) $name );
                if ( in_array( $name, $omitted, true ) || in_array( $suffix, $omitted, true ) ) continue;
                $engine = $this->config['engine_overrides'][ $name ] ?? $this->config['engine_overrides'][ $suffix ] ?? 'InnoDB';
                $rows[] = (object) [ 'table_name' => $name, 'table_engine' => $engine ];
            }
            $this->admission_events[] = [ 'kind' => 'engine_batch', 'sql' => $sql, 'names' => $names, 'rows' => count( $rows ) ];
            return $rows;
        }
        $this->selects[] = [ 'method' => 'get_results', 'sql' => $sql, 'bindings' => $p['bindings'], 'output' => $output ];
		if ( 'SELECT id,image_attachment_id FROM wp_iarf_lms_syllabus WHERE course_id = %d' === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			$this->add_event( 'select', [ 'shape' => 'session_image_admission', 'course_id' => 9, 'transaction_open' => $this->transaction_open ] );
			return array_values( array_map( static fn( $row ) => array_intersect_key( $row, array_flip( [ 'id', 'image_attachment_id' ] ) ), array_filter( $this->syllabus, static fn( $row ) => (int) $row['course_id'] === 9 ) ) );
		}
		if ( 'SELECT id, course_id, entity_type, entity_id, language_code, source_hash FROM wp_iarf_lms_localizations WHERE course_id = %d' === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			$cid = 9;
			$this->add_event(
				'select',
				array(
					'shape'     => 'localizations',
					'course_id' => $cid,
				)
			);
            $rows = array_filter( $this->localizations, static fn( $row ) => (int) $row['course_id'] === $cid );
			return ARRAY_A === $output ? array_values( array_map( static fn( $row ) => array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'entity_type', 'entity_id', 'language_code', 'source_hash' ) ) ), $rows ) ) : array();
		}
		if ( 'SELECT * FROM wp_iarf_lms_localizations WHERE course_id = %d AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC' === $p['sql'] && [ 9, 'pl' ] === $p['bindings'] && ARRAY_A === $output ) {
			$rows = array_filter( $this->localizations, static fn( $row ) => 9 === (int) $row['course_id'] && 'pl' === (string) $row['language_code'] );
			return array_values( $rows );
		}
		if ( 'SELECT id, course_id, parent_id, sort_order, title, description FROM wp_iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC, sort_order ASC, id ASC' === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			$rows = array_filter( $this->syllabus, static fn( $row ) => 9 === (int) $row['course_id'] );
			return array_values( array_map( static fn( $row ) => array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'parent_id', 'sort_order', 'title', 'description' ) ) ), $rows ) );
		}
		if ( 'SELECT id, course_id, syllabus_id, sort_order, custom_title, description, library_item_id, library_sync_mode FROM wp_iarf_lms_attachments WHERE course_id = %d ORDER BY syllabus_id ASC, sort_order ASC, id ASC' === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			$rows = array_filter( $this->attachments, static fn( $row ) => 9 === (int) $row['course_id'] );
			return array_values( array_map( static fn( $row ) => array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'syllabus_id', 'sort_order', 'custom_title', 'description', 'library_item_id', 'library_sync_mode' ) ) ), $rows ) );
		}
		if ( "SELECT id, course_id, entity_type, entity_id, source_hash FROM wp_iarf_lms_media_tracks WHERE course_id = %d AND entity_type = 'attachment' AND role = 'translated_document'" === $p['sql'] && array( 9 ) === $p['bindings'] && ARRAY_A === $output ) {
			$this->add_event(
				'select',
				array(
					'shape'     => 'translated_document_tracks',
					'course_id' => 9,
				)
			);
			return array();
		}
		if ( 'SELECT id, course_id, parent_id, sort_order, title, description FROM wp_iarf_lms_syllabus WHERE course_id = %d AND id IN (%d) ORDER BY parent_id ASC, sort_order ASC, id ASC' === $p['sql'] && array( 9, 2 ) === $p['bindings'] && ARRAY_A === $output ) {
			return isset( $this->syllabus[2] ) ? array( array_intersect_key( $this->syllabus[2], array_flip( array( 'id', 'course_id', 'parent_id', 'sort_order', 'title', 'description' ) ) ) ) : array();
        }
		if ( 'SELECT id, course_id, syllabus_id, sort_order, custom_title, description, library_item_id, library_sync_mode FROM wp_iarf_lms_attachments WHERE course_id = %d AND id IN (%d) ORDER BY syllabus_id ASC, sort_order ASC, id ASC' === $p['sql'] && array( 9, 101 ) === $p['bindings'] && ARRAY_A === $output ) {
			return isset( $this->attachments[101] ) ? array( array_intersect_key( $this->attachments[101], array_flip( array( 'id', 'course_id', 'syllabus_id', 'sort_order', 'custom_title', 'description', 'library_item_id', 'library_sync_mode' ) ) ) ) : array();
		}
		if ( "SELECT id, course_id, entity_type, entity_id, role, readiness_status, is_default, sort_order FROM wp_iarf_lms_media_tracks WHERE course_id = %d AND entity_type = 'attachment' AND role = 'main' AND readiness_status = 'ready' AND entity_id IN (%d) ORDER BY entity_id ASC, is_default DESC, sort_order ASC, id ASC" === $p['sql'] && array( 9, 101 ) === $p['bindings'] && ARRAY_A === $output ) {
			return isset( $this->tracks[602] ) ? array( array_intersect_key( $this->tracks[602], array_flip( array( 'id', 'course_id', 'entity_type', 'entity_id', 'role', 'readiness_status', 'is_default', 'sort_order' ) ) ) ) : array();
		}
		if ( "SELECT id, track_id, library_version_id, readiness_status, is_default FROM wp_iarf_lms_media_sources WHERE track_id IN (%d) AND readiness_status = 'ready' ORDER BY is_default DESC, id ASC" === $p['sql'] && array( 602 ) === $p['bindings'] && ARRAY_A === $output ) {
			return isset( $this->sources[702] ) ? array( array_intersect_key( $this->sources[702], array_flip( array( 'id', 'track_id', 'library_version_id', 'readiness_status', 'is_default' ) ) ) ) : array();
		}
		if ( 'SELECT id,item_id,source_type,source_value,source_hash,source_version_id,version_role,language_code,timeline_group,readiness_status FROM wp_free_library_item_versions WHERE id IN (%d)' === $p['sql'] && array( 55 ) === $p['bindings'] && ARRAY_A === $output ) {
			return isset( $this->versions[55] ) ? array( array_intersect_key( $this->versions[55], array_flip( array( 'id', 'item_id', 'source_type', 'source_value', 'source_hash', 'source_version_id', 'version_role', 'language_code', 'timeline_group', 'readiness_status' ) ) ) ) : array();
        }
        if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_attachments WHERE course_id = (\d+) AND syllabus_id = (\d+) ORDER BY sort_order ASC, id ASC$/', $sql, $m ) ) {
            [ , $cid, $sid ] = $m; $this->add_event( 'select', [ 'shape' => 'scope_attachments', 'course_id' => (int) $cid, 'syllabus_id' => (int) $sid ] );
            $rows = []; foreach ( $this->attachments as $id => $row ) if ( (int) $row['course_id'] === (int) $cid && (int) $row['syllabus_id'] === (int) $sid ) $rows[$id] = ARRAY_A === $output ? $row : (object) $row;
            return $rows;
        }
        $this->reject( 'Unknown get_results SQL: ' . $sql );
    }

    public function get_col( string $query ): array {
        $this->last_error = '';
		if ( 'SHOW COLUMNS FROM `wp_iarf_lms_attachments`' === $query ) {
			return array( 'document_options' );
		}
        $p = $this->consume( $query ); $sql = $p['prepared'];
        $this->selects[] = [ 'method' => 'get_col', 'sql' => $sql, 'bindings' => $p['bindings'] ];
        if ( preg_match( '/^SELECT id FROM wp_iarf_lms_syllabus WHERE course_id = (\d+)$/', $sql, $m ) ) {
            $cid = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'syllabus_ids', 'course_id' => $cid ] );
            return array_values( array_map( 'intval', array_keys( array_filter( $this->syllabus, static fn( $row ) => (int) $row['course_id'] === $cid ) ) ) );
        }
        if ( preg_match( '/^SELECT zoom_meeting_id FROM wp_iarf_lms_syllabus WHERE course_id = (\d+) AND zoom_meeting_id <> \'\'$/', $sql, $m ) ) {
            $cid = (int) $m[1]; $this->add_event( 'select', [ 'shape' => 'syllabus_zoom_numbers', 'course_id' => $cid ] );
            return array_values( array_filter( array_map( static fn( $row ) => (string) $row['zoom_meeting_id'], array_filter( $this->syllabus, static fn( $row ) => (int) $row['course_id'] === $cid ) ), static fn( $number ) => '' !== $number ) );
        }
        $this->reject( 'Unknown get_col SQL: ' . $sql );
    }

    public function query( string $query ) {
        $this->last_error = '';
        $this->last_diagnostic_code = null;
        if ( null !== $this->pending_prepare ) {
            $p = $this->consume( $query ); $sql = $p['prepared'];
            if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
                $result = $this->config['savepoint_result'] ?? 0;
                if ( ! empty( $this->config['savepoint_diagnostic'] ) ) { $this->last_error = 'Fixture savepoint diagnostic.'; $this->last_diagnostic_code = 1105; }
                $this->transaction_state_events[] = [ 'shape' => 'savepoint', 'transaction_open' => $this->transaction_open, 'result' => $result ];
                return $result;
            }
            if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
                if ( ! $this->transaction_open && ! array_key_exists( 'release_result', $this->config ) ) {
                    $this->last_error = 'No transaction is active.';
                    $this->last_diagnostic_code = 1305;
                    $this->transaction_state_events[] = [ 'shape' => 'release_savepoint', 'transaction_open' => false, 'result' => false ];
                    return false;
                }
                $result = $this->config['release_result'] ?? 0;
                if ( ! empty( $this->config['release_diagnostic'] ) ) { $this->last_error = 'Fixture release diagnostic.'; $this->last_diagnostic_code = 1105; }
                $this->transaction_state_events[] = [ 'shape' => 'release_savepoint', 'transaction_open' => $this->transaction_open, 'result' => $result ];
                return $result;
            }
            if ( preg_match( "/^UPDATE wp_iarf_lms_courses SET content_revision = content_revision \\+ 1, updated_at = UTC_TIMESTAMP\\(\\), sync_state = '([^']+)', publication_state = CASE WHEN status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft' END WHERE id = (\\d+)$/", $sql, $m ) ) {
                $id = (int) $m[2];
                if ( 'revision_update' === ( $this->config['fail'] ?? '' ) ) { $this->add_event( 'write', [ 'shape' => 'advance_revision', 'course_id' => $id, 'sql' => $sql, 'bindings' => $p['bindings'], 'result' => false ] ); return false; }
                if ( isset( $this->courses[$id] ) ) { ++$this->courses[$id]['content_revision']; $this->courses[$id]['sync_state'] = $m[1]; $this->courses[$id]['publication_state'] = 'published' === $this->courses[$id]['status'] && (int) $this->courses[$id]['published_revision_id'] > 0 ? 'published' : 'draft'; }
                $this->add_event( 'write', [ 'shape' => 'advance_revision', 'course_id' => $id, 'sql' => $sql, 'bindings' => $p['bindings'], 'result' => 1 ] );
                return 1;
            }
            if ( 1 === preg_match( '/^UPDATE wp_iarf_lms_courses SET updated_at = UTC_TIMESTAMP\\(\\) WHERE id = (\\d+)$/', $sql, $m ) && isset( $this->courses[ (int) $m[1] ] ) ) {
                $this->courses[ (int) $m[1] ]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
                return 1;
            }
            if ( 1 === preg_match( '/^UPDATE wp_iarf_lms_localizations SET updated_at = CASE WHEN is_stale = ([01]) THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, is_stale = ([01]) WHERE id = (\\d+)$/', $sql, $m ) && isset( $this->localizations[ (int) $m[3] ] ) && 9 === (int) $this->localizations[ (int) $m[3] ]['course_id'] ) {
                $id   = (int) $m[3];
                $data = [ 'is_stale' => (int) $m[2] ];
                if ( ( $this->config['fail'] ?? '' ) === 'staleness_update' ) { $this->add_event( 'write', [ 'shape' => 'staleness_update', 'table' => 'wp_iarf_lms_localizations', 'id' => $id, 'data' => $data, 'where' => [ 'id' => $id ], 'result' => false ] ); return false; }
                $changed = (int) $this->localizations[ $id ]['is_stale'] !== (int) $m[2];
                $this->localizations[ $id ]['is_stale'] = (int) $m[2];
                if ( $changed ) $this->localizations[ $id ]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
                $result = $changed ? 1 : 0;
                $this->add_event( 'write', [ 'shape' => 'staleness_update', 'table' => 'wp_iarf_lms_localizations', 'id' => $id, 'data' => $data, 'where' => [ 'id' => $id ], 'result' => $result ] );
                return $result;
            }
            if ( 1 === preg_match( "/^UPDATE wp_iarf_lms_course_languages SET updated_at = CASE WHEN completion_percent = (\\d+) AND workflow_status = '([^']*)' THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, completion_percent = (\\d+), workflow_status = '([^']*)' WHERE course_id = (\\d+) AND language_code = '([^']*)'$/", $sql, $m ) && 9 === (int) $m[5] && 'pl' === $m[6] ) {
                $this->add_event( 'write', [ 'shape' => 'localization_completion_update', 'table' => 'wp_iarf_lms_course_languages', 'id' => 9, 'data' => [ 'completion_percent' => (int) $m[3], 'workflow_status' => $m[4] ], 'where' => [ 'course_id' => 9, 'language_code' => 'pl' ], 'result' => 0 ] );
                return 0;
            }
            $this->reject( 'Unknown prepared query SQL: ' . $sql );
        }
        $sql = $this->norm( $query );
        if ( 'START TRANSACTION' === $sql ) {
            $result = 'start' === ( $this->config['fail'] ?? '' ) ? false : ( $this->config['start_result'] ?? 1 );
            if ( ! empty( $this->config['start_diagnostic'] ) ) $this->last_error = 'Fixture START diagnostic.';
            $this->add_event( 'transaction', [ 'op' => 'start', 'result' => $result ] );
            if ( ! empty( $this->config['start_opens'] ) || ( is_int( $result ) && $result >= 0 && '' === $this->last_error ) ) {
                $this->snapshot = $this->snapshot_state();
                $this->transaction_open = true;
            } elseif ( false === $result ) {
                $this->snapshot = null;
                $this->transaction_open = false;
            }
            return $result;
        }
        if ( 'COMMIT' === $sql || 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
            $result = 'commit' === ( $this->config['fail'] ?? '' ) ? false : ( $this->config['commit_result'] ?? 1 );
            if ( ! empty( $this->config['commit_diagnostic'] ) ) $this->last_error = 'Fixture COMMIT diagnostic.';
            $this->add_event( 'transaction', [ 'op' => 'commit', 'sql' => $sql, 'result' => $result, 'completion_type' => $this->config['completion_type'] ?? 'NO_CHAIN' ] );
            if ( false !== $result || ! empty( $this->config['commit_persisted'] ) ) {
                if ( 'COMMIT' === $sql && 'CHAIN' === ( $this->config['completion_type'] ?? '' ) ) {
                    $this->snapshot = $this->snapshot_state();
                    $this->transaction_open = true;
                } else {
                    $this->snapshot = null;
                    $this->transaction_open = false;
                }
            }
            return $result;
        }
        if ( 'ROLLBACK' === $sql || 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
            $result = ( 'rollback' === ( $this->config['fail'] ?? '' ) || ! empty( $this->config['rollback_diagnostic'] ) ) ? false : ( $this->config['rollback_result'] ?? 1 );
            $this->add_event( 'transaction', [ 'op' => 'rollback', 'sql' => $sql, 'result' => $result ] );
            if ( false === $result ) { $this->last_error = 'Fixture rollback failed.'; $this->last_diagnostic_code = 1105; return false; }
            if ( null !== $this->snapshot ) $this->restore_state( $this->snapshot );
            $this->snapshot = null; $this->transaction_open = false; return $result;
        }
        $this->reject( 'Unknown unprepared query: ' . $sql );
    }

    public function update( string $table, array $data, array $where ) {
        $this->last_error = '';
        $table = $this->norm( $table );
        $kind = null; $id = 0;
        if ( 'wp_iarf_lms_course_languages' === $table && [ 'course_id', 'language_code' ] === array_keys( $where ) && 9 === (int) $where['course_id'] && 'pl' === (string) $where['language_code'] && [ 'completion_percent', 'workflow_status' ] === array_keys( $data ) ) {
			$this->add_event( 'write', [ 'shape' => 'localization_completion_update', 'table' => $table, 'id' => 9, 'data' => $data, 'where' => $where, 'result' => 0 ] );
			return 0;
		}
        if ( IARF_CW_COURSES === $table && [ 'id' ] === array_keys( $where ) && 9 === (int) $where['id'] ) { $kind = [ 'title', 'description' ] === array_keys( $data ) ? 'source_update' : 'course_update'; $id = 9; }
        elseif ( IARF_CW_SYLLABUS === $table && [ 'id', 'course_id' ] === array_keys( $where ) && 9 === (int) $where['course_id'] && isset( $this->syllabus[(int) $where['id']] ) && 9 === (int) $this->syllabus[(int) $where['id']]['course_id'] ) { $kind = 'syllabus_update'; $id = (int) $where['id']; }
        elseif ( IARF_CW_ATTACHMENTS === $table && in_array( array_keys( $where ), [ [ 'id', 'course_id', 'syllabus_id' ], [ 'id', 'course_id' ] ], true ) && 9 === (int) $where['course_id'] && isset( $this->attachments[(int) $where['id']] ) && 9 === (int) $this->attachments[(int) $where['id']]['course_id'] && ( ! isset( $where['syllabus_id'] ) || (int) $where['syllabus_id'] === (int) $this->attachments[(int) $where['id']]['syllabus_id'] ) ) { $kind = isset( $where['syllabus_id'] ) ? 'attachment_update' : 'source_update'; $id = (int) $where['id']; }
        elseif ( IARF_CW_LOCALIZATIONS === $table && [ 'id' ] === array_keys( $where ) && isset( $this->localizations[(int) $where['id']] ) && 9 === (int) $this->localizations[(int) $where['id']]['course_id'] && [ 'is_stale' ] === array_keys( $data ) ) { $kind = 'staleness_update'; $id = (int) $where['id']; }
        else $this->reject( 'Unknown update shape for ' . $table . ' with where ' . json_encode( $where ) );

        if ( ( $this->config['throw_write'] ?? '' ) === $kind ) {
            $this->add_event( 'write', [ 'shape' => $kind, 'table' => $table, 'id' => $id, 'data' => $data, 'where' => $where, 'result' => 'throw' ] );
            throw new RuntimeException( 'Fixture business-write exception.' );
        }
        if ( ( $this->config['fail'] ?? '' ) === $kind ) { $this->add_event( 'write', [ 'shape' => $kind, 'table' => $table, 'id' => $id, 'data' => $data, 'where' => $where, 'result' => false ] ); return false; }
        $rows =& $this->row_collection( $table );
        $old = $rows[$id];
        $changed = false; foreach ( $data as $field => $value ) if ( ! array_key_exists( $field, $old ) || $old[$field] !== $value ) $changed = true;
        $rows[$id] = array_merge( $old, $data );
        $result = $changed ? 1 : 0;
        $this->add_event( 'write', [ 'shape' => $kind, 'table' => $table, 'id' => $id, 'data' => $data, 'where' => $where, 'result' => $result ] );
        return $result;
    }

    private function &row_collection( string $table ): array {
        if ( IARF_CW_COURSES === $table ) return $this->courses;
        if ( IARF_CW_SYLLABUS === $table ) return $this->syllabus;
        if ( IARF_CW_ATTACHMENTS === $table ) return $this->attachments;
        if ( IARF_CW_LOCALIZATIONS === $table ) return $this->localizations;
        $this->reject( 'Unknown write table ' . $table );
    }

    public function insert( string $table, array $data ) {
        $this->last_error = '';
		if ( in_array( $table, array( IARF_CW_SYLLABUS, IARF_CW_ATTACHMENTS ), true ) && $this->transaction_open ) {
			$this->insert_id = IARF_CW_SYLLABUS === $table ? 3 : 102 + count( array_filter( $this->events, static fn( $event ) => 'attachment_insert' === ( $event['shape'] ?? '' ) ) );
			// Actual installer defaults, applied by the double after recording prepared data.
			$defaults                 = IARF_CW_SYLLABUS === $table
				? array(
					'image_attachment_id' => 0,
					'image_position_x'    => 50.0,
					'image_position_y'    => 50.0,
					'file_version_id'     => 0,
					'subtitle_version_id' => 0,
					'gdrive_file_id'      => null,
					'is_encrypted'        => 0,
					'original_filename'   => null,
					'youtube_id'          => null,
					'subtitle_gdrive_id'  => '',
					'subtitle_language'   => 'en',
				)
				: array(
					'file_version_id'   => 0,
					'gdrive_file_id'    => '',
					'is_encrypted'      => 0,
					'original_filename' => null,
				);
			$rows                     =& $this->row_collection( $table );
			$rows[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data + $defaults;
			$this->add_event(
				'write',
				array(
					'shape' => IARF_CW_SYLLABUS === $table ? 'syllabus_insert' : 'attachment_insert',
					'table' => $table,
					'data'  => $data,
				)
			);
			return 1;
		}
        if ( IARF_CW_COURSES !== $table || ! $this->transaction_open || ! isset( $data['title'], $data['slug'], $data['source_language'] ) ) $this->reject( 'Unexpected insert into ' . $table );
        $this->insert_id = 12;
        $this->courses[12] = [ 'id' => 12 ] + $data;
        $this->add_event( 'write', [ 'shape' => 'course_insert', 'data' => $data ] );
        return 1;
    }
    public function delete( string $table, array $where ) { $this->last_error = ''; $this->reject( 'Unexpected delete from ' . $table ); }

	/**
	 * Capture every transactional fixture row collection.
	 *
	 * @return array
	 */
	private function snapshot_state(): array {
		return array(
			'courses'       => $this->courses,
			'syllabus'      => $this->syllabus,
			'attachments'   => $this->attachments,
			'localizations' => $this->localizations,
			'tracks'        => $this->tracks,
			'sources'       => $this->sources,
		);
	}
	/**
	 * Restore every row collection after finite transaction rollback.
	 *
	 * @param array $state Captured fixture collections.
	 * @return void
	 */
	private function restore_state( array $state ): void {
		$this->courses       = $state['courses'];
		$this->syllabus      = $state['syllabus'];
		$this->attachments   = $state['attachments'];
		$this->localizations = $state['localizations'];
		$this->tracks        = $state['tracks'];
		$this->sources       = $state['sources'];
	}
    public function prepared_queries_consumed(): bool { return null === $this->pending_prepare; }
    public function state(): array {
        $courses = $this->courses; $syllabus = $this->syllabus; $attachments = $this->attachments; $localizations = $this->localizations;
        ksort( $courses ); ksort( $syllabus ); ksort( $attachments ); ksort( $localizations );
		return array(
			'courses'       => $courses,
			'syllabus'      => $syllabus,
			'attachments'   => $attachments,
			'localizations' => $localizations,
			'tracks'        => $this->tracks,
			'sources'       => $this->sources,
		);
    }
}

/** Stands in for the published-snapshot reads of the publication service, which this harness does not load. */
final class IARF_LMS_Publication_Service {
    public static array $snapshot = [];
    public function get_last_published_snapshot( $course_id ): array { return self::$snapshot; }
    public function get_published_snapshot( $course_id ): array { return self::$snapshot; }
}

function iarf_course_writer_services( string $service_dir ): void {
    $service_dir = rtrim( $service_dir, '/' );
    foreach ( [ 'class-localization-service.php', 'class-course-image-import-service.php', 'class-course-service.php' ] as $file ) {
        $path = $service_dir . '/' . $file;
        if ( ! is_file( $path ) ) throw new RuntimeException( 'Missing service file: ' . $path );
        require_once $path;
    }
}

function iarf_course_writer_expected_attachment_hash(): string {
    return hash( 'sha256', wp_json_encode( [
        'source_language' => 'en', 'title' => 'Material New', 'description' => 'Source material',
        'material_identity' => [
					'kind'              => 'library_version',
					'library_item_id'   => 444,
					'library_sync_mode' => 'linked',
					'file_version_id'   => 55,
            'version' => [ 'id' => 55, 'item_id' => 444, 'source_type' => 'local_file', 'source_value' => 'asset-55', 'source_hash' => str_repeat( 'a', 64 ), 'source_version_id' => 0, 'version_role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready' ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}

function iarf_course_writer_course_source_hash(): string {
	return hash( 'sha256', wp_json_encode( [
		'source_language' => 'en',
		'title' => 'Old',
		'description' => 'Course body',
		'material_identity' => null,
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}

function iarf_course_writer_case_map(): array {
    return [
        'course_healthy_title' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ] ],
        'course_recording_plan_only' => [ 'group' => 'course', 'config' => [ 'staleness_row' => true, 'staleness_hash' => iarf_course_writer_course_source_hash() ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'recording_plan' => 'planned', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ] ],
        'course_recording_plan_schema_unavailable' => [ 'group' => 'course', 'config' => [ 'missing_recording_plan_columns' => [ 'wp_iarf_lms_courses' ] ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'recording_plan' => 'planned', 'expected_revision' => 8 ] ), 'error' => 'recording_plan_schema_unavailable', 'status' => 503, 'unchanged' => true, 'hooks' => [] ],
		'course_recording_plan_metadata_error'            => array(
			'group'     => 'course',
			'config'    => array( 'recording_plan_metadata_errors' => array( 'wp_iarf_lms_courses' ) ),
			'call'      => static fn( $s ) => $s->update_course(
				9,
				array(
					'recording_plan'    => 'planned',
					'expected_revision' => 8,
				)
			),
			'error'     => 'recording_plan_schema_unavailable',
			'status'    => 503,
			'unchanged' => true,
			'hooks'     => array(),
		),
        'course_crop_only' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'image_position' => [ 'x' => 25, 'y' => 75 ], 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'no_staleness' => true ],
        'course_header_split' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'header_layout' => 'split', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'no_staleness' => true ],
        'course_header_reset' => [ 'group' => 'course', 'config' => [ 'initial_header_layout' => 'split' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'header_layout' => 'immersive', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'no_staleness' => true ],
        'course_cover_schedule' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'cover_mode' => 'schedule', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'no_staleness' => true ],
        'course_header_revision_conflict' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'header_layout' => 'split', 'expected_revision' => 7 ] ), 'error' => 'course_revision_conflict', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_header_write_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'course_update' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'header_layout' => 'split', 'expected_revision' => 8 ] ), 'error' => 'course_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_header_commit_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'commit' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'header_layout' => 'split', 'expected_revision' => 8 ] ), 'error' => 'course_commit_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_no_data_noop' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => false, 'hooks' => [ 'iarf_lms_course_updated' ] ],
        'course_relationship_update' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'contributors' => [], 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'relationship' => true ],
        'course_start_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'start' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_transaction_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [] ],
        'course_commit_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'commit' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_commit_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_write_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'course_update' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_revision_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'revision_update' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_revision_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_staleness_false' => [ 'group' => 'course', 'config' => [ 'fail' => 'staleness_update', 'staleness_row' => true ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'localization_staleness_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_relationship_error' => [ 'group' => 'course', 'config' => [ 'relationship_error' => true ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'contributors' => [], 'expected_revision' => 8 ] ), 'error' => 'fixture_relationship_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'relationship' => true, 'rollback' => true ],
        'course_zero_writes' => [ 'group' => 'course', 'config' => [ 'start_result' => 0, 'commit_result' => 0 ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'Old', 'expected_revision' => 8 ] ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'zero_course_write' => true ],
        'course_revision_conflict' => [ 'group' => 'course', 'config' => [], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 7 ] ), 'error' => 'course_revision_conflict', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_revision_locked_read_error' => [ 'group' => 'course', 'config' => [ 'fail' => 'course_revision_locked_read_error' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_revision_read_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_revision_scalar_read_error' => [ 'group' => 'course', 'config' => [ 'fail' => 'course_revision_scalar_read_error' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_revision_read_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'course_listener_exception' => [ 'group' => 'course', 'config' => [ 'throw_hook' => 'iarf_lms_course_revision_advanced' ], 'call' => static fn( $s ) => $s->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'exception' => true, 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced' ], 'committed_exception' => true ],

        'source_course_healthy' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'expect' => 'source_course', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ] ],
        'source_syllabus_healthy' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'syllabus', 2, [ 'title' => 'Lesson New', 'expected_revision' => 8 ] ), 'expect' => 'source_syllabus', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ] ],
        'source_attachment_healthy' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'attachment', 101, [ 'title' => 'Material New', 'expected_revision' => 8 ] ), 'expect' => 'source_attachment', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ] ],
        'source_unchanged_noop' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'Old', 'expected_revision' => 8 ] ), 'expect' => 'source_unchanged', 'changed' => false, 'hooks' => [] ],
        'source_start_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'start' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'translation_source_transaction_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [] ],
        'source_changed_commit_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'commit' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'translation_source_commit_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_unchanged_commit_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'commit' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'Old', 'expected_revision' => 8 ] ), 'error' => 'translation_source_commit_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_write_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'source_update' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'translation_source_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_revision_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'revision_update' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'course_revision_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_foreign_attachment' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'attachment', 902, [ 'title' => 'Hijack', 'expected_revision' => 8 ] ), 'error' => 'translation_source_not_found', 'status' => 404, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_revision_conflict' => [ 'group' => 'source', 'config' => [], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 7 ] ), 'error' => 'course_revision_conflict', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_staleness_false' => [ 'group' => 'source', 'config' => [ 'fail' => 'staleness_update', 'staleness_row' => true ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'localization_staleness_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'source_zero_transaction_and_update' => [ 'group' => 'source', 'config' => [ 'start_result' => 0, 'commit_result' => 0 ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'Old', 'expected_revision' => 8 ] ), 'expect' => 'source_unchanged', 'changed' => false, 'hooks' => [] ],
        'source_listener_exception' => [ 'group' => 'source', 'config' => [ 'throw_hook' => 'iarf_lms_course_revision_advanced' ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'exception' => true, 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced' ], 'committed_exception' => true ],
        'source_hash_missing_after_commit' => [ 'group' => 'source', 'config' => [ 'source_hash_missing' => true ], 'call' => static fn( $s ) => $s->update_translation_source( 9, 'course', 9, [ 'title' => 'New', 'expected_revision' => 8 ] ), 'error' => 'localization_entity_not_found', 'status' => 404, 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'persisted_readback_error' => true ],

        'syllabus_zoom_copied_occurrence_owned' => [ 'group' => 'syllabus', 'config' => [ 'syllabus_zoom_meeting_id' => 'owned-94001' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson Old', 'zoom_meeting_id' => 'owned-94001', 'occurrences' => [ [ 'title' => 'Copy', 'recording_plan' => 'not_planned', 'generate_zoom' => true, 'zoom_meeting_id' => 'owned-94001' ] ] ] ], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ] ],
        'syllabus_zoom_round_trip_owned' => [ 'group' => 'syllabus', 'config' => [ 'syllabus_zoom_meeting_id' => 'owned-94001' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'zoom_meeting_id' => 'owned-94001' ] ], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ], 'preserve_media' => true ],
        'syllabus_zoom_published_number_kept' => [ 'group' => 'syllabus', 'config' => [], 'call' => static function ( $s ) { IARF_LMS_Publication_Service::$snapshot = [ 'syllabus' => [ [ 'id' => 2, 'zoom_meeting_id' => 'published-94002' ] ] ]; $result = $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'zoom_meeting_id' => 'published-94002' ] ], [], 8 ); IARF_LMS_Publication_Service::$snapshot = []; return $result; }, 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ], 'preserve_media' => true ],
        'syllabus_zoom_foreign_number_refused' => [ 'group' => 'syllabus', 'config' => [ 'syllabus_zoom_meeting_id' => 'owned-94001' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'zoom_meeting_id' => 'foreign-7' ] ], [], 8 ), 'error' => 'zoom_meeting_not_owned', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_zoom_foreign_occurrence_refused' => [ 'group' => 'syllabus', 'config' => [ 'syllabus_zoom_meeting_id' => 'owned-94001' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'occurrences' => [ [ 'title' => 'Slot', 'zoom_meeting_id' => 'foreign-7' ] ] ] ], [], 8 ), 'error' => 'zoom_meeting_not_owned', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_existing_item' => [ 'group' => 'syllabus', 'config' => [], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ], 'preserve_media' => true ],
        'syllabus_recording_plan_nested' => [ 'group' => 'syllabus', 'config' => [], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson Old', 'recording_plan' => 'planned', 'occurrences' => [ [ 'title' => 'Occurrence', 'recording_plan' => 'not_planned' ] ] ] ], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ] ],
        'syllabus_recording_plan_schema_unavailable' => [ 'group' => 'syllabus', 'config' => [ 'missing_recording_plan_columns' => [ 'wp_iarf_lms_syllabus' ] ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson Old', 'recording_plan' => 'planned' ] ], [], 8 ), 'error' => 'recording_plan_schema_unavailable', 'status' => 503, 'unchanged' => true, 'hooks' => [] ],
		'syllabus_recording_plan_metadata_error'          => array(
			'group'     => 'syllabus',
			'config'    => array( 'recording_plan_metadata_errors' => array( 'wp_iarf_lms_syllabus' ) ),
			'call'      => static fn( $s ) => $s->update_syllabus(
				9,
				array(
					array(
						'id'             => 2,
						'title'          => 'Lesson Old',
						'recording_plan' => 'planned',
					),
				),
				array(),
				8
			),
			'error'     => 'recording_plan_schema_unavailable',
			'status'    => 503,
			'unchanged' => true,
			'hooks'     => array(),
		),
        'syllabus_item_ownership_conversion_rejected' => [ 'group' => 'syllabus', 'config' => [], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'library_sync_mode' => 'linked' ] ], [], 8 ), 'error' => 'library_sync_mode_immutable', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_material_ownership_conversion_rejected' => [ 'group' => 'syllabus', 'config' => [], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New', 'attachments' => [ [ 'id' => 101, 'library_sync_mode' => 'owned' ] ] ] ], [], 8 ), 'error' => 'library_sync_mode_immutable', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_empty_success' => [ 'group' => 'syllabus', 'config' => [ 'empty_children' => true ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ] ],
        'syllabus_start_false' => [ 'group' => 'syllabus', 'config' => [ 'fail' => 'start' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'error' => 'syllabus_transaction_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [] ],
        'syllabus_commit_false' => [ 'group' => 'syllabus', 'config' => [ 'fail' => 'commit' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'error' => 'syllabus_commit_failed', 'status' => 503, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_write_false' => [ 'group' => 'syllabus', 'config' => [ 'fail' => 'syllabus_update' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'error' => 'syllabus_update_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_revision_false' => [ 'group' => 'syllabus', 'config' => [ 'fail' => 'revision_update' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'error' => 'course_revision_failed', 'status' => 500, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_revision_conflict' => [ 'group' => 'syllabus', 'config' => [], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 7 ), 'error' => 'course_revision_conflict', 'status' => 409, 'unchanged' => true, 'hooks' => [], 'rollback' => true ],
        'syllabus_zero_transaction_and_write' => [ 'group' => 'syllabus', 'config' => [ 'start_result' => 0, 'commit_result' => 0 ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson Old' ] ], [], 8 ), 'expect' => 'true', 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_syllabus_updated' ] ],
        'syllabus_listener_exception' => [ 'group' => 'syllabus', 'config' => [ 'throw_hook' => 'iarf_lms_course_revision_advanced' ], 'call' => static fn( $s ) => $s->update_syllabus( 9, [ [ 'id' => 2, 'title' => 'Lesson New' ] ], [], 8 ), 'exception' => true, 'changed' => true, 'hooks' => [ 'iarf_lms_course_revision_advanced' ], 'committed_exception' => true, 'preserve_media' => true ],
    ];
}

function iarf_course_writer_error_code( $value ): ?string { return is_wp_error( $value ) ? $value->get_error_code() : null; }

function iarf_course_writer_expected_operation( string $name, array $case ): string {
    if ( 'course' === $case['group'] ) return ! empty( $case['relationship'] ) ? 'update_course_relationships' : 'update_course';
    if ( 'syllabus' === $case['group'] ) return 'update_syllabus';
    if ( str_contains( $name, 'syllabus' ) ) return 'update_source_syllabus';
    if ( str_contains( $name, 'attachment' ) ) return 'update_source_attachment';
    return 'update_source_course';
}

function iarf_course_writer_expected_engine_names( string $operation ): array {
    $footprints = [
        'update_course' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ],
        'update_course_relationships' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_course_contributors', 'iarf_lms_enrollment' ],
        'update_source_course' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ],
        'update_source_syllabus' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus' ],
        'update_source_attachment' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_attachments' ],
        'update_syllabus' => [ 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_syllabus_contributors', 'iarf_lms_media_sources' ],
    ];
    return array_map( static function( $suffix ): string { return 'wp_' . $suffix; }, $footprints[$operation] );
}

function iarf_course_writer_business_bindings_are_fixed( array $prepared_calls ): bool {
    $business = [
        'SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM wp_iarf_lms_courses WHERE id = %d FOR UPDATE' => [ [ 9 ] ],
		'SHOW COLUMNS FROM %i LIKE %s' => [ [ 'wp_iarf_lms_courses', 'recording_plan' ], [ 'wp_iarf_lms_syllabus', 'recording_plan' ], [ 'wp_iarf_lms_syllabus', 'header_layout' ] ],
		'SELECT library_sync_mode FROM %i WHERE id = %d FOR UPDATE' => array(
			array( 'wp_iarf_lms_courses', 9 ),
		),
		'SELECT id, course_id, entity_type, entity_id, language_code, source_hash FROM wp_iarf_lms_localizations WHERE course_id = %d' => array( array( 9 ) ),
		'SELECT * FROM wp_iarf_lms_localizations WHERE course_id = %d AND language_code = %s ORDER BY language_code ASC, entity_type ASC, entity_id ASC' => array( array( 9, 'pl' ) ),
		"SELECT id, course_id, entity_type, entity_id, source_hash FROM wp_iarf_lms_media_tracks WHERE course_id = %d AND entity_type = 'attachment' AND role = 'translated_document'" => array( array( 9 ) ),
        'UPDATE wp_iarf_lms_courses SET content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP(), sync_state = %s, publication_state = CASE WHEN status = \'published\' AND published_revision_id > 0 THEN \'published\' ELSE \'draft\' END WHERE id = %d' => [ [ 'dirty', 9 ] ],
		'SELECT id, source_language, title, description, content_revision FROM wp_iarf_lms_courses WHERE id = %d' => array( array( 9 ) ),
		'SELECT id, course_id, parent_id, sort_order, title, description FROM wp_iarf_lms_syllabus WHERE course_id = %d AND id IN (%d) ORDER BY parent_id ASC, sort_order ASC, id ASC' => array( array( 9, 2 ) ),
		'SELECT id, course_id, parent_id, sort_order, title, description FROM wp_iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC, sort_order ASC, id ASC' => array( array( 9 ) ),
		'SELECT id, course_id, syllabus_id, sort_order, custom_title, description, library_item_id, library_sync_mode FROM wp_iarf_lms_attachments WHERE course_id = %d AND id IN (%d) ORDER BY syllabus_id ASC, sort_order ASC, id ASC' => array( array( 9, 101 ) ),
		'SELECT id, course_id, syllabus_id, sort_order, custom_title, description, library_item_id, library_sync_mode FROM wp_iarf_lms_attachments WHERE course_id = %d ORDER BY syllabus_id ASC, sort_order ASC, id ASC' => array( array( 9 ) ),
		"SELECT id, course_id, entity_type, entity_id, role, readiness_status, is_default, sort_order FROM wp_iarf_lms_media_tracks WHERE course_id = %d AND entity_type = 'attachment' AND role = 'main' AND readiness_status = 'ready' AND entity_id IN (%d) ORDER BY entity_id ASC, is_default DESC, sort_order ASC, id ASC" => array( array( 9, 101 ) ),
		"SELECT id, track_id, library_version_id, readiness_status, is_default FROM wp_iarf_lms_media_sources WHERE track_id IN (%d) AND readiness_status = 'ready' ORDER BY is_default DESC, id ASC" => array( array( 602 ) ),
		'SELECT id,item_id,source_type,source_value,source_hash,source_version_id,version_role,language_code,timeline_group,readiness_status FROM wp_free_library_item_versions WHERE id IN (%d)' => array( array( 55 ) ),
        'SELECT content_revision FROM wp_iarf_lms_courses WHERE id = %d' => [ [ 9 ] ],
        'SELECT * FROM wp_iarf_lms_courses WHERE id = %d' => [ [ 9 ] ],
        'SELECT * FROM wp_iarf_lms_syllabus WHERE id = %d AND course_id = %d' => [ [ 2, 9 ] ],
        'SELECT custom_title AS title, description FROM wp_iarf_lms_attachments WHERE id = %d AND course_id = %d FOR UPDATE' => [ [ 101, 9 ], [ 902, 9 ] ],
        'SELECT title AS title, description FROM wp_iarf_lms_courses WHERE id = %d AND id = %d FOR UPDATE' => [ [ 9, 9 ] ],
        'SELECT title AS title, description FROM wp_iarf_lms_syllabus WHERE id = %d AND course_id = %d FOR UPDATE' => [ [ 2, 9 ] ],
        'SELECT id FROM wp_iarf_lms_syllabus WHERE course_id = %d' => [ [ 9 ] ],
        'SELECT id,image_attachment_id FROM wp_iarf_lms_syllabus WHERE course_id = %d' => [ [ 9 ] ],
        "SELECT zoom_meeting_id FROM wp_iarf_lms_syllabus WHERE course_id = %d AND zoom_meeting_id <> ''" => [ [ 9 ] ],
        'SELECT source_language FROM wp_iarf_lms_courses WHERE id = %d' => [ [ 9 ] ],
        'SELECT * FROM wp_iarf_lms_attachments WHERE course_id = %d AND syllabus_id = %d ORDER BY sort_order ASC, id ASC' => [ [ 9, 0 ], [ 9, 2 ] ],
        'UPDATE wp_iarf_lms_course_languages SET updated_at = CASE WHEN completion_percent = %d AND workflow_status = %s THEN updated_at ELSE UTC_TIMESTAMP() END, completion_percent = %d, workflow_status = %s WHERE course_id = %d AND language_code = %s' => [ [ 0, 'draft', 0, 'draft', 9, 'pl' ], [ 33, 'approved', 33, 'approved', 9, 'pl' ] ],
        'UPDATE wp_iarf_lms_localizations SET updated_at = CASE WHEN is_stale = %d THEN updated_at ELSE UTC_TIMESTAMP() END, is_stale = %d WHERE id = %d' => [ [ 0, 0, 301 ], [ 1, 1, 301 ] ],
        'UPDATE wp_iarf_lms_courses SET updated_at = UTC_TIMESTAMP() WHERE id = %d' => [ [ 9 ] ],
    ];
    foreach ( $prepared_calls as $call ) {
        $sql = $call['sql'];
        if ( 'SAVEPOINT %i' === $sql || 'RELEASE SAVEPOINT %i' === $sql ) {
            $name = $call['bindings'][0] ?? null;
            if ( 1 !== count( $call['bindings'] ) || ! is_string( $name ) || ! preg_match( '/^iarf_course_lifecycle_probe_[a-f0-9]{32}$/', $name ) ) return false;
            continue;
        }
        if ( str_contains( $sql, 'FROM information_schema.TABLES' ) ) continue;
        if ( ! isset( $business[$sql] ) || ! in_array( $call['bindings'], $business[$sql], true ) ) return false;
    }
    return true;
}

/** Drops the bookkeeping stamp so the business state of each stored row can be compared exactly. */
function iarf_course_writer_without_stamps( array $state ): array {
    foreach ( $state as $table => $rows ) {
        if ( ! is_array( $rows ) ) continue;
        foreach ( $rows as $key => $row ) {
            if ( is_array( $row ) ) unset( $state[ $table ][ $key ]['updated_at'] );
        }
    }
    return $state;
}

/** Every updated_at that moved during the case must be the UTC time of that write. */
function iarf_course_writer_moved_stamps_are_utc( array $before, array $after ): bool {
    foreach ( $after as $table => $rows ) {
        if ( ! is_array( $rows ) ) continue;
        foreach ( $rows as $key => $row ) {
            if ( ! is_array( $row ) || ! array_key_exists( 'updated_at', $row ) ) continue;
            if ( ( $before[ $table ][ $key ]['updated_at'] ?? null ) === $row['updated_at'] ) continue;
            if ( abs( strtotime( (string) $row['updated_at'] . ' UTC' ) - time() ) >= 120 ) return false;
        }
    }
    return true;
}

function iarf_course_writer_run_case( string $name, array $case ): array {
    $config = $case['config'];
    if ( ! empty( $config['relationship_error'] ) ) $GLOBALS['iarf_course_writer_contributor_error'] = new WP_Error( 'fixture_relationship_failed', 'Fixture relationship failure.', [ 'status' => 500 ] );
    else $GLOBALS['iarf_course_writer_contributor_error'] = true;
    $GLOBALS['iarf_course_writer_hooks'] = [];
    $GLOBALS['iarf_course_writer_contributor_calls'] = [];
    $GLOBALS['iarf_course_writer_admission_calls'] = [];
    $GLOBALS['iarf_course_writer_admission_error'] = null;
    $GLOBALS['iarf_course_writer_throw_hook'] = $config['throw_hook'] ?? '';
    $db_config = $config; unset( $db_config['relationship_error'], $db_config['throw_hook'] );
    $db = new IARF_Course_Writer_DB( $db_config );
    $before = $db->state();
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_Course_Service();
    $thrown = null; $result = null;
    try { $result = $case['call']( $service ); } catch ( Throwable $error ) { $thrown = get_class( $error ) . ': ' . $error->getMessage(); }
    $after = $db->state();
    $hooks = $GLOBALS['iarf_course_writer_hooks'];
    $hook_names = array_column( $hooks, 'hook' );
    $check = [];
    if ( isset( $case['error'] ) ) {
        $check['expected_error'] = iarf_course_writer_error_code( $result ) === $case['error'];
        $check['expected_status'] = is_wp_error( $result ) && (int) ( $result->get_error_data()['status'] ?? 0 ) === $case['status'];
    } elseif ( ! empty( $case['exception'] ) ) {
        $check['listener_exception'] = null !== $thrown && str_contains( $thrown, 'Fixture listener failure after commit.' );
    } elseif ( 'source_course' === ( $case['expect'] ?? '' ) || 'source_syllabus' === ( $case['expect'] ?? '' ) || 'source_attachment' === ( $case['expect'] ?? '' ) || 'source_unchanged' === ( $case['expect'] ?? '' ) ) {
        $entity = 'source_course' === $case['expect'] || 'source_unchanged' === $case['expect'] ? 'course' : ( 'source_syllabus' === $case['expect'] ? 'syllabus' : 'attachment' );
        $entity_id = 'course' === $entity ? 9 : ( 'syllabus' === $entity ? 2 : 101 );
        $expected_title = 'source_unchanged' === $case['expect'] ? 'Old' : ( 'source_course' === $case['expect'] ? 'New' : ( 'source_syllabus' === $case['expect'] ? 'Lesson New' : 'Material New' ) );
        $check['source_result_shape'] = is_array( $result ) && ( $result['entity_type'] ?? null ) === $entity && (int) ( $result['entity_id'] ?? 0 ) === $entity_id;
        $check['source_title'] = is_array( $result ) && ( $result['title'] ?? null ) === $expected_title;
        $check['source_changed'] = is_array( $result ) && (bool) ( $result['changed'] ?? false ) === (bool) $case['changed'];
        $check['source_revision'] = is_array( $result ) && (int) ( $result['content_revision'] ?? 0 ) === ( ! empty( $case['changed'] ) ? 9 : 8 );
        if ( 'source_attachment' === $case['expect'] ) $check['source_hash_identity'] = is_array( $result ) && ( $result['source_hash'] ?? null ) === iarf_course_writer_expected_attachment_hash();
        else {
            $expected_description = 'syllabus' === $entity ? 'Lesson body' : 'Course body';
            $expected_hash = hash( 'sha256', json_encode( [ 'source_language' => 'en', 'title' => $expected_title, 'description' => $expected_description, 'material_identity' => null ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
            $check['source_hash'] = is_array( $result ) && ( $result['source_hash'] ?? null ) === $expected_hash;
        }
        $check['source_description'] = is_array( $result ) && ( $result['description'] ?? null ) === ( 'attachment' === $entity ? 'Source material' : ( 'syllabus' === $entity ? 'Lesson body' : 'Course body' ) );
    } elseif ( 'true' === ( $case['expect'] ?? '' ) ) $check['true_result'] = true === $result;

    $check['hooks'] = $hook_names === $case['hooks'];
    if ( 'course_recording_plan_only' === $name ) {
		$course_write = array_values( array_filter( $db->events, static fn( $event ) => 'write' === $event['kind'] && 'course_update' === ( $event['shape'] ?? '' ) ) )[0] ?? null;
		$check['course_policy_persisted'] = 'planned' === ( $after['courses'][9]['recording_plan'] ?? null )
			&& array( 'recording_plan' => 'planned' ) === ( $course_write['data'] ?? null );
		$check['approved_text_hash_remains_fresh'] = 'approved' === ( $after['localizations'][301]['workflow_status'] ?? null )
			&& iarf_course_writer_course_source_hash() === ( $after['localizations'][301]['source_hash'] ?? null )
			&& 0 === (int) ( $after['localizations'][301]['is_stale'] ?? -1 );
		$check['text_staleness_rechecked_without_plan_hash_change'] = (bool) array_filter( $db->events, static fn( $event ) => 'write' === $event['kind'] && 'staleness_update' === ( $event['shape'] ?? '' ) && 0 === (int) ( $event['data']['is_stale'] ?? -1 ) );
	}
    $all_hooks_after_commit = true; $all_hook_states_visible = true;
    foreach ( $hooks as $hook ) {
        if ( false !== $hook['transaction_open'] ) $all_hooks_after_commit = false;
        if ( (int) ( $hook['course_state']['content_revision'] ?? -1 ) !== (int) ( $after['courses'][9]['content_revision'] ?? -2 ) || ( $hook['course_state']['title'] ?? null ) !== ( $after['courses'][9]['title'] ?? null ) ) $all_hook_states_visible = false;
        if ( 'iarf_lms_course_revision_advanced' === $hook['hook'] && (int) ( $hook['args'][1] ?? 0 ) !== (int) ( $hook['course_state']['content_revision'] ?? -1 ) ) $all_hook_states_visible = false;
        $hook_index = null; foreach ( $db->events as $event_index => $event ) if ( 'hook' === $event['kind'] && ( $event['hook'] ?? '' ) === $hook['hook'] ) { $hook_index = $event_index; break; }
        $commit_before = false;
        if ( null !== $hook_index ) for ( $i = 0; $i < $hook_index; ++$i ) if ( 'transaction' === $db->events[$i]['kind'] && 'commit' === ( $db->events[$i]['op'] ?? '' ) && false !== $db->events[$i]['result'] ) $commit_before = true;
        $all_hooks_after_commit = $all_hooks_after_commit && $commit_before;
    }
    $check['hooks_after_closed_commit'] = $all_hooks_after_commit;
    $check['hook_course_state_visible'] = $all_hook_states_visible;
    $check['hook_stored_state_visible'] = ! array_filter( $hooks, static fn( $hook ) => $hook['stored_state'] !== $after );
    $check['hook_arguments'] = ! array_filter( $hooks, static fn( $hook ) => $hook['args'] !== ( 'iarf_lms_course_revision_advanced' === $hook['hook'] ? [ 9, 9 ] : [ 9 ] ) );
    if ( array_key_exists( 'unchanged', $case ) && $case['unchanged'] ) $check['rollback_state'] = $after === $before;
    if ( ! empty( $case['changed'] ) ) $check['course_revision'] = 9 === (int) $after['courses'][9]['content_revision'];
    if ( ! empty( $case['committed_exception'] ) || ! empty( $case['persisted_readback_error'] ) ) $check['commit_survived'] = $after !== $before && false === $db->transaction_open && ! array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] && 'rollback' === ( $e['op'] ?? '' ) );
    if ( ! empty( $case['committed_exception'] ) || ! empty( $case['persisted_readback_error'] ) ) $check['no_postcommit_rollback'] = ! array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] && 'rollback' === ( $e['op'] ?? '' ) );
    if ( ! empty( $case['committed_exception'] ) ) $check['hook_saw_closed_transaction'] = isset( $hooks[0] ) && false === $hooks[0]['transaction_open'];
    if ( ! empty( $case['relationship'] ) ) $check['relationship_called'] = count( $GLOBALS['iarf_course_writer_contributor_calls'] ) === 1;
    if ( in_array( $name, [ 'syllabus_zoom_round_trip_owned', 'syllabus_zoom_published_number_kept' ], true ) ) {
        $kept = 'syllabus_zoom_round_trip_owned' === $name ? 'owned-94001' : 'published-94002';
        $check['zoom_number_kept'] = ( $after['syllabus'][2]['zoom_meeting_id'] ?? null ) === $kept;
    }
    if ( 'syllabus_existing_item' === $name ) {
        $check['omitted_plan_preserved'] = ( $after['syllabus'][2]['recording_plan'] ?? null ) === ( $before['syllabus'][2]['recording_plan'] ?? null )
			&& ! array_filter( $db->events, static fn( $event ) => 'syllabus_update' === ( $event['shape'] ?? '' ) && array_key_exists( 'recording_plan', $event['data'] ) );
        $scope_reads = array_values( array_filter( $db->prepared_calls, static function( $select ) {
            return 'SELECT * FROM wp_iarf_lms_attachments WHERE course_id = %d AND syllabus_id = %d ORDER BY sort_order ASC, id ASC' === ( $select['sql'] ?? null );
        } ) );
        $check['healthy_syllabus_keeps_existing_attachment_read_set'] = 1 === count( $scope_reads ) && [ 9, 0 ] === ( $scope_reads[0]['bindings'] ?? null );
    }
    if ( 'syllabus_recording_plan_nested' === $name ) {
		$root_write = array_values( array_filter( $db->events, static fn( $event ) => 'write' === $event['kind'] && 'syllabus_update' === ( $event['shape'] ?? '' ) ) )[0] ?? null;
		$occurrence_insert = array_values( array_filter( $db->events, static fn( $event ) => 'write' === $event['kind'] && 'syllabus_insert' === ( $event['shape'] ?? '' ) ) )[0] ?? null;
		$check['root_plan_written'] = 'planned' === ( $after['syllabus'][2]['recording_plan'] ?? null )
			&& 'planned' === ( $root_write['data']['recording_plan'] ?? null );
		$check['occurrence_plan_written'] = 'not_planned' === ( $after['syllabus'][3]['recording_plan'] ?? null )
			&& 'not_planned' === ( $occurrence_insert['data']['recording_plan'] ?? null )
			&& 2 === (int) ( $after['syllabus'][3]['parent_id'] ?? 0 );
	}
    if ( ! empty( $case['no_staleness'] ) ) $check['staleness_not_selected'] = ! array_filter( $db->selects, static fn( $s ) => str_contains( $s['sql'], 'iarf_lms_localizations' ) );
    if ( ! empty( $case['zero_course_write'] ) ) $check['course_payload_unchanged_write'] = (int) $after['courses'][9]['content_revision'] === 9 && 'Old' === $after['courses'][9]['title'];
    if ( 'course_zero_writes' === $name ) {
        $zero_write = array_values( array_filter( $db->events, static fn( $e ) => 'write' === $e['kind'] && 'course_update' === ( $e['shape'] ?? '' ) ) )[0] ?? null;
        $tx = array_values( array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] ) );
        $check['genuine_zero_write_and_transaction_results'] = 0 === ( $zero_write['result'] ?? null ) && 0 === ( $tx[0]['result'] ?? null ) && 0 === ( $tx[1]['result'] ?? null );
    }
    if ( 'source_zero_transaction_and_update' === $name ) {
        $tx = array_values( array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] ) );
        $check['zero_transaction_results'] = 0 === ( $tx[0]['result'] ?? null ) && 0 === ( $tx[1]['result'] ?? null ) && ! array_filter( $db->events, static fn( $e ) => 'write' === $e['kind'] && 'source_update' === ( $e['shape'] ?? '' ) );
    }
    if ( 'syllabus_zero_transaction_and_write' === $name ) {
        $zero_write = array_values( array_filter( $db->events, static fn( $e ) => 'write' === $e['kind'] && 'syllabus_update' === ( $e['shape'] ?? '' ) ) )[0] ?? null;
        $tx = array_values( array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] ) );
        $check['genuine_zero_write_and_transaction_results'] = 0 === ( $zero_write['result'] ?? null ) && 0 === ( $tx[0]['result'] ?? null ) && 0 === ( $tx[1]['result'] ?? null );
    }
    if ( ! empty( $case['preserve_media'] ) ) {
        $row = $after['syllabus'][2] ?? [];
        $check['syllabus_media_mirrors_preserved'] = (int) ( $row['file_version_id'] ?? 0 ) === 66 && (int) ( $row['subtitle_version_id'] ?? 0 ) === 77 && 'lesson-drive' === ( $row['gdrive_file_id'] ?? '' ) && 'lesson.mp4' === ( $row['original_filename'] ?? '' ) && 'abcdefghijk' === ( $row['youtube_id'] ?? '' ) && 'captions-en' === ( $row['subtitle_gdrive_id'] ?? '' );
		$flat                                      = array_flip( array( 'file_version_id', 'subtitle_version_id', 'gdrive_file_id', 'is_encrypted', 'original_filename', 'youtube_id', 'subtitle_gdrive_id', 'subtitle_language' ) );
		$check['complete_syllabus_flat_preimage']  = array_intersect_key( $row, $flat ) === array_intersect_key( $before['syllabus'][2], $flat );
		$check['syllabus_dml_omits_media']         = ! array_filter( $db->events, static fn( $event ) => 'syllabus_update' === ( $event['shape'] ?? '' ) && array_intersect_key( $event['data'], $flat ) );
        $check['attachment_untouched'] = isset( $after['attachments'][101] ) && $after['attachments'][101] === $before['attachments'][101];
    }
    if ( ! empty( $case['rollback'] ) ) $check['rollback_event'] = (bool) array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] && 'rollback' === ( $e['op'] ?? '' ) );
    if ( in_array( $name, [ 'course_revision_locked_read_error', 'course_revision_scalar_read_error' ], true ) ) {
        $transaction_events = array_values( array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] ) );
        $check['rollback_without_commit'] = 1 === count( array_filter( $transaction_events, static fn( $e ) => 'rollback' === ( $e['op'] ?? '' ) ) ) && ! array_filter( $transaction_events, static fn( $e ) => 'commit' === ( $e['op'] ?? '' ) );
    }
    if ( 'course_revision_locked_read_error' === $name ) {
        $check['locked_read_no_state_writes'] = ! array_filter( $db->events, static fn( $e ) => 'write' === $e['kind'] );
        $check['locked_read_stopped_before_other_reads'] = 1 === count( $db->selects ) && 'get_row' === ( $db->selects[0]['method'] ?? null );
    }
    if ( isset( $case['error'] ) && in_array( $case['error'], [ 'course_transaction_failed', 'translation_source_transaction_failed', 'syllabus_transaction_failed' ], true ) ) {
        $transaction_events = array_values( array_filter( $db->events, static fn( $e ) => 'transaction' === $e['kind'] ) );
        $check['failed_start_stopped_following_db_work'] = [] === $db->selects
            && 2 === count( $transaction_events )
            && 'start' === ( $transaction_events[0]['op'] ?? null )
            && 'rollback' === ( $transaction_events[1]['op'] ?? null );
    }
    $expected = $before;
    if ( ! empty( $case['changed'] ) ) {
        $expected['courses'][9]['content_revision'] = 9;
        $expected['courses'][9]['sync_state'] = 'dirty';
    }
    if ( in_array( $name, [ 'course_healthy_title', 'course_listener_exception', 'source_course_healthy', 'source_listener_exception', 'source_hash_missing_after_commit' ], true ) ) $expected['courses'][9]['title'] = 'New';
    if ( 'course_crop_only' === $name ) {
        $expected['courses'][9]['image_position_x'] = 25.0;
        $expected['courses'][9]['image_position_y'] = 75.0;
    }
    if ( 'course_header_split' === $name ) $expected['courses'][9]['header_layout'] = 'split';
    if ( 'course_header_reset' === $name ) $expected['courses'][9]['header_layout'] = 'immersive';
    if ( 'course_cover_schedule' === $name ) $expected['courses'][9]['cover_mode'] = 'schedule';
    if ( 'course_recording_plan_only' === $name ) $expected['courses'][9]['recording_plan'] = 'planned';
    if ( in_array( $name, [ 'source_syllabus_healthy', 'syllabus_existing_item', 'syllabus_listener_exception', 'syllabus_zoom_round_trip_owned', 'syllabus_zoom_published_number_kept' ], true ) ) $expected['syllabus'][2]['title'] = 'Lesson New';
    if ( 'syllabus_zoom_published_number_kept' === $name ) $expected['syllabus'][2]['zoom_meeting_id'] = 'published-94002';
    if ( 'syllabus_zoom_copied_occurrence_owned' === $name ) {
        $expected['syllabus'][2]['zoom_meeting_id'] = 'owned-94001';
        $expected['syllabus'][2]['zoom_mode'] = 'generated';
        $expected['syllabus'][3] = [
            'id' => 3, 'course_id' => 9, 'parent_id' => 2, 'title' => 'Copy', 'description' => '',
            'image_attachment_id' => 0, 'image_fit' => null, 'sort_order' => 0, 'library_sync_mode' => 'owned',
            'duration_minutes' => 60, 'publish_to_calendar' => 0, 'start_date' => null, 'zoom_mode' => 'generated',
            'zoom_meeting_id' => 'owned-94001', 'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '',
            'recording_plan' => 'not_planned', 'image_position_x' => 50.0, 'image_position_y' => 50.0,
            'slug' => 'fixture-new-lesson', 'file_version_id' => 0, 'subtitle_version_id' => 0,
            'gdrive_file_id' => null, 'is_encrypted' => 0, 'original_filename' => null, 'youtube_id' => null,
            'subtitle_gdrive_id' => '', 'subtitle_language' => 'en',
        ];
    }
	if ( 'syllabus_recording_plan_nested' === $name ) {
		$expected['syllabus'][2]['recording_plan'] = 'planned';
		$expected['syllabus'][3] = [
			'id' => 3, 'course_id' => 9, 'parent_id' => 2, 'title' => 'Occurrence', 'description' => '',
			'image_attachment_id' => 0, 'image_fit' => null, 'sort_order' => 0, 'library_sync_mode' => 'owned',
			'duration_minutes' => 60, 'publish_to_calendar' => 0, 'start_date' => null, 'zoom_mode' => 'none',
			'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '',
			'recording_plan' => 'not_planned', 'image_position_x' => 50.0, 'image_position_y' => 50.0,
			'slug' => 'fixture-new-lesson', 'file_version_id' => 0, 'subtitle_version_id' => 0,
			'gdrive_file_id' => null, 'is_encrypted' => 0, 'original_filename' => null, 'youtube_id' => null,
			'subtitle_gdrive_id' => '', 'subtitle_language' => 'en',
		];
	}
    if ( 'source_attachment_healthy' === $name ) $expected['attachments'][101]['custom_title'] = 'Material New';
	$check['canonical_rows_unchanged']      = $before['tracks'] === $after['tracks'] && $before['sources'] === $after['sources'];
    $check['fixed_expected_stored_rows'] = iarf_course_writer_without_stamps( $after ) === iarf_course_writer_without_stamps( $expected );
    $check['stamps_moved_are_utc'] = iarf_course_writer_moved_stamps_are_utc( $before, $after );
    $check['transaction_closed'] = false === $db->transaction_open;
    $check['prepared_queries_consumed'] = $db->prepared_queries_consumed();

	$check['locked_revision_precedes_library_sync_mode'] = ( static function ( array $events ): bool {
		$revision_locked = false;
		foreach ( $events as $event ) {
			if (
				'select' === ( $event['kind'] ?? '' )
				&& 'library_sync_mode' === ( $event['shape'] ?? '' )
				&& ! $revision_locked
			) {
				return false;
			}
			if (
				'select' === ( $event['kind'] ?? '' )
				&& 'revision_lock' === ( $event['shape'] ?? '' )
			) {
				$revision_locked = true;
			}
		}
		return true;
	} )( $db->events );

    $operation = iarf_course_writer_expected_operation( $name, $case );
    $expected_engine_names = iarf_course_writer_expected_engine_names( $operation );
    $engine_batches = array_values( array_filter( $db->admission_events, static fn( $event ) => 'engine_batch' === ( $event['kind'] ?? '' ) ) );
	$preflight_only                         = in_array( $name, array( 'course_recording_plan_schema_unavailable', 'syllabus_recording_plan_schema_unavailable', 'course_recording_plan_metadata_error', 'syllabus_recording_plan_metadata_error' ), true );
    $check['single_engine_admission'] = $preflight_only ? 0 === count( $engine_batches ) : 1 === count( $engine_batches );
    $check['exact_operation_engine_set'] = $preflight_only || ( 1 === count( $engine_batches ) && $expected_engine_names === $engine_batches[0]['names'] );
    $check['fixed_business_scope_bindings'] = iarf_course_writer_business_bindings_are_fixed( $db->prepared_calls );
    if ( 'syllabus' === $case['group'] ) {
        $revision_lock_at = null; $admission_at = null; $first_write_at = null; $admission_count = 0;
        foreach ( $db->events as $event_index => $event ) {
            if ( 'revision_lock' === ( $event['shape'] ?? '' ) ) $revision_lock_at = $event_index;
            if ( 'session_image_admission' === ( $event['shape'] ?? '' ) ) { $admission_at = $event_index; ++$admission_count; }
            if ( null === $first_write_at && 'write' === ( $event['kind'] ?? '' ) ) $first_write_at = $event_index;
        }
		$should_admit                                 = ! in_array( $name, array( 'syllabus_start_false', 'syllabus_revision_conflict', 'syllabus_recording_plan_schema_unavailable', 'syllabus_recording_plan_metadata_error' ), true );
        $check['session_admission_locked_before_dml'] = $should_admit
            ? 1 === $admission_count && null !== $revision_lock_at && $revision_lock_at < $admission_at
                && ( null === $first_write_at || $admission_at < $first_write_at )
                && true === ( $db->events[$admission_at]['transaction_open'] ?? null )
            : 0 === $admission_count;
    }
    $check['no_unknown_sql'] = [] === $db->unknown_operations;
    if ( null !== $thrown && empty( $case['exception'] ) ) $check['unexpected_exception'] = false;
    $passed = ! in_array( false, $check, true );
    return [
        'name' => $name, 'passed' => $passed, 'checks' => $check,
        'result' => is_wp_error( $result ) ? [ 'type' => 'WP_Error', 'code' => $result->get_error_code(), 'status' => $result->get_error_data()['status'] ?? null ] : ( null !== $thrown ? [ 'type' => 'exception', 'message' => $thrown ] : $result),
        'hooks' => $hooks, 'contributor_calls' => $GLOBALS['iarf_course_writer_contributor_calls'],
        'events' => $db->events, 'prepared' => $db->prepared_calls, 'selects' => $db->selects, 'admission' => $db->admission_events,
        'before' => $before, 'final' => $after, 'unknown_operations' => $db->unknown_operations,
    ];
}

/** Actual create/update collaborator-order and exact map-forwarding acceptance. */
function iarf_course_writer_classification_order_cases(): array {
    $results = [];
    foreach ( [ 'create', 'update', 'create_failure', 'update_failure', 'update_without_relationships' ] as $case_name ) {
        $db = new IARF_Course_Writer_DB( [ 'empty_children' => true ] );
        $GLOBALS['wpdb'] = $db;
        $GLOBALS['iarf_course_writer_contributor_calls'] = [];
        $GLOBALS['iarf_course_writer_admission_calls'] = [];
        $GLOBALS['iarf_course_writer_contributor_error'] = true;
        $GLOBALS['iarf_course_writer_hooks'] = [];
        $GLOBALS['iarf_course_writer_throw_hook'] = '';
        $failure = str_ends_with( $case_name, '_failure' );
        $expected_error = new WP_Error( 'contributors_classification_changed', 'Fixture changed profile.', [ 'status' => 409 ] );
        $GLOBALS['iarf_course_writer_admission_error'] = $failure ? $expected_error : null;
        $before = $db->state();
        $service = new IARF_Course_Service();
        $params = [ 'title' => 'New', 'contributors' => [ [ 'library_author_id' => 11 ] ], 'organisers' => [] ];
        $creating = str_starts_with( $case_name, 'create' );
        if ( ! $creating ) $params['expected_revision'] = 8;
        if ( 'create' === $case_name ) $params['header_layout'] = 'split';
        if ( 'update_without_relationships' === $case_name ) { unset( $params['contributors'], $params['organisers'] ); }
        $result = $creating ? $service->create_course( $params ) : $service->update_course( 9, $params );
        $classification_positions = array_keys( array_filter( $db->events, static fn( $event ) => 'classification' === $event['kind'] ) );
        $course_positions = array_keys( array_filter( $db->events, static fn( $event ) => in_array( $event['shape'] ?? '', [ 'course_insert', 'revision_lock', 'course_update' ], true ) ) );
        $checks = [ 'no_unknown_sql' => [] === $db->unknown_operations, 'closed_transaction' => ! $db->transaction_open ];
        if ( 'update_without_relationships' === $case_name ) {
            $checks['no_admission_or_helper'] = [] === $classification_positions && [] === $GLOBALS['iarf_course_writer_contributor_calls'];
            $checks['success'] = true === $result;
        } elseif ( $failure ) {
            $checks['exact_admission_error'] = $result === $expected_error;
            $checks['whole_state_rollback'] = $before === $db->state();
            $checks['no_course_lock_or_write'] = [] === $course_positions && [] === $GLOBALS['iarf_course_writer_contributor_calls'];
        } else {
            $checks['success'] = $creating ? 12 === $result : true === $result;
            if ( 'create' === $case_name ) $checks['created_header_split'] = 'split' === ( $db->courses[12]['header_layout'] ?? null );
            $checks['admit_before_course'] = 1 === count( $classification_positions ) && $course_positions && $classification_positions[0] < min( $course_positions );
            $checks['active_admission'] = true === $db->events[$classification_positions[0]]['active'];
            $calls = $GLOBALS['iarf_course_writer_contributor_calls'];
            $checks['exact_map_forwarded'] = 1 === count( $calls ) && $calls[0]['classification_profiles'] === $GLOBALS['iarf_course_writer_admission_calls'][0] && false === $calls[0]['notify'];
        }
        $results[] = [ 'name' => 'classification_' . $case_name, 'passed' => ! in_array( false, $checks, true ), 'checks' => $checks, 'events' => $db->events, 'before' => $before, 'final' => $db->state() ];
    }
    return $results;
}

/** Invalid presentation settings fail before either create or update starts DB work. */
function iarf_course_writer_header_validation_cases(): array {
    $results = [];
    foreach ( [ null, 1, false, '', 'Split', 'wide' ] as $invalid ) {
        foreach ( [ 'create', 'update' ] as $operation ) {
            $db = new IARF_Course_Writer_DB( [ 'empty_children' => true ] );
            $GLOBALS['wpdb'] = $db;
            $before = $db->state();
            $service = new IARF_Course_Service();
            $params = [ 'title' => 'New', 'header_layout' => $invalid ];
            $result = 'create' === $operation
                ? $service->create_course( $params )
                : $service->update_course( 9, $params + [ 'expected_revision' => 8 ] );
            $checks = [
                'strict_error' => is_wp_error( $result ) && 'invalid_header_layout' === $result->get_error_code() && 400 === ( $result->get_error_data()['status'] ?? null ),
                'before_database_work' => [] === $db->events && [] === $db->prepared_calls && [] === $db->admission_events,
                'stored_rows_unchanged' => $before === $db->state(),
            ];
            $results[] = [ 'name' => 'header_validation_' . $operation . '_' . get_debug_type( $invalid ) . '_' . (string) $invalid, 'passed' => ! in_array( false, $checks, true ), 'checks' => $checks ];
        }
    }
    return $results;
}

/** Actual-facade transaction ownership, reconciliation, and exception guards. */
function iarf_course_writer_guard_cases(): array {
    $course_call = static fn( $service ) => $service->update_course( 9, [ 'title' => 'New', 'expected_revision' => 8 ] );
    $specs = [
        'writer_active_caller_rejected_before_admission' => [
            'config' => [ 'transaction_open' => true ], 'call' => $course_call,
            'error' => 'course_transaction_active', 'status' => 409, 'data' => [ 'status' => 409, 'retryable' => false ],
            'transaction_ops' => [], 'transaction_open' => true, 'no_business' => true, 'no_admission' => true, 'unchanged' => true,
        ],
        'writer_unknown_connection_rejected_before_admission' => [
            'config' => [ 'autocommit' => 0 ], 'call' => $course_call,
            'error' => 'course_transaction_state_unknown', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => false ],
            'transaction_ops' => [], 'transaction_open' => false, 'no_business' => true, 'no_admission' => true, 'unchanged' => true,
        ],
        'writer_schema_rejected_before_start' => [
            'config' => [ 'omit' => 'wp_iarf_lms_localizations' ], 'call' => $course_call,
            'error' => 'course_transaction_schema_unavailable', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => false ],
            'transaction_ops' => [], 'transaction_open' => false, 'no_business' => true, 'admission' => 'update_course', 'unchanged' => true,
        ],
        'writer_failed_start_opened_transaction_is_cleaned' => [
            'config' => [ 'fail' => 'start', 'start_opens' => true ], 'call' => $course_call,
            'error' => 'course_transaction_failed', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => true ],
            'transaction_ops' => [ 'start', 'rollback' ], 'transaction_open' => false, 'no_business' => true, 'admission' => 'update_course', 'unchanged' => true,
        ],
        'writer_rollback_failure_preserves_domain_error' => [
            'config' => [ 'fail' => 'course_update', 'rollback_result' => false, 'rollback_stays_active' => true ], 'call' => $course_call,
            'error' => 'course_update_failed', 'status' => 500,
            'data' => [ 'status' => 500, 'rollback_failed' => true, 'retryable' => false, 'reconciliation_required' => true ],
            'transaction_ops' => [ 'start', 'rollback' ], 'transaction_open' => true, 'unchanged' => true,
        ],
        'writer_commit_no_chain_closes_under_completion_chain' => [
            'config' => [ 'completion_type' => 'CHAIN' ], 'call' => $course_call,
            'expect_true' => true, 'transaction_ops' => [ 'start', 'commit' ], 'transaction_open' => false, 'hooks' => [ 'iarf_lms_course_revision_advanced', 'iarf_lms_course_updated' ], 'commit_sql' => 'COMMIT AND NO CHAIN NO RELEASE',
        ],
        'writer_malformed_commit_result_suppresses_success_hooks' => [
            'config' => [ 'commit_result' => '0' ], 'call' => $course_call,
            'error' => 'course_commit_failed', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ],
            'transaction_ops' => [ 'start', 'commit', 'rollback' ], 'transaction_open' => false, 'hooks' => [],
        ],
        'writer_diagnostic_commit_suppresses_success_hooks' => [
            'config' => [ 'commit_diagnostic' => true ], 'call' => $course_call,
            'error' => 'course_commit_failed', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ],
            'transaction_ops' => [ 'start', 'commit', 'rollback' ], 'transaction_open' => false, 'hooks' => [],
        ],
        'writer_thrown_precommit_business_write_is_cleaned' => [
            'config' => [ 'throw_write' => 'course_update' ], 'call' => $course_call,
            'error' => 'course_update_failed', 'status' => 503, 'data' => [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ],
            'transaction_ops' => [ 'start', 'rollback' ], 'transaction_open' => false, 'hooks' => [], 'unchanged' => true,
        ],
    ];

    $results = [];
    foreach ( $specs as $name => $spec ) {
        $GLOBALS['iarf_course_writer_hooks'] = [];
        $GLOBALS['iarf_course_writer_contributor_calls'] = [];
        $GLOBALS['iarf_course_writer_admission_calls'] = [];
        $GLOBALS['iarf_course_writer_admission_error'] = null;
        $GLOBALS['iarf_course_writer_contributor_error'] = true;
        $GLOBALS['iarf_course_writer_throw_hook'] = '';
        $db = new IARF_Course_Writer_DB( $spec['config'] );
        $before = $db->state();
        $GLOBALS['wpdb'] = $db;
        $service = new IARF_Course_Service();
        $result = null;
        $thrown = null;
        try { $result = $spec['call']( $service ); } catch ( Throwable $error ) { $thrown = get_class( $error ) . ': ' . $error->getMessage(); }

        $hooks = $GLOBALS['iarf_course_writer_hooks'];
        $transaction_events = array_values( array_filter( $db->events, static fn( $event ) => 'transaction' === ( $event['kind'] ?? '' ) ) );
        $transaction_ops = array_column( $transaction_events, 'op' );
        $check = [
            'no_unexpected_exception' => null === $thrown,
            'transaction_operations' => $transaction_ops === $spec['transaction_ops'],
            'transaction_state' => $db->transaction_open === $spec['transaction_open'],
            'hooks' => array_column( $hooks, 'hook' ) === ( $spec['hooks'] ?? [] ),
            'no_unknown_sql' => [] === $db->unknown_operations,
            'prepared_queries_consumed' => $db->prepared_queries_consumed(),
        ];
        if ( isset( $spec['error'] ) ) {
            $check['error_code'] = is_wp_error( $result ) && $result->get_error_code() === $spec['error'];
            $check['error_status'] = is_wp_error( $result ) && (int) ( $result->get_error_data()['status'] ?? 0 ) === $spec['status'];
            $check['error_data'] = is_wp_error( $result ) && $result->get_error_data() === $spec['data'];
        }
        if ( ! empty( $spec['expect_true'] ) ) $check['true_result'] = true === $result;
        if ( ! empty( $spec['no_business'] ) ) {
            $check['no_business_queries_or_writes'] = [] === $db->selects && ! array_filter( $db->events, static fn( $event ) => in_array( $event['kind'] ?? '', [ 'select', 'write' ], true ) );
        }
        if ( ! empty( $spec['no_admission'] ) ) $check['no_engine_admission'] = [] === $db->admission_events;
        if ( isset( $spec['admission'] ) ) {
            $expected_names = iarf_course_writer_expected_engine_names( $spec['admission'] );
            $check['exact_engine_admission'] = 1 === count( $db->admission_events ) && $expected_names === ( $db->admission_events[0]['names'] ?? null );
        }
        if ( isset( $spec['commit_sql'] ) ) {
            $commit = array_values( array_filter( $transaction_events, static fn( $event ) => 'commit' === ( $event['op'] ?? '' ) ) );
            $check['explicit_no_chain_commit'] = 1 === count( $commit ) && $spec['commit_sql'] === ( $commit[0]['sql'] ?? null );
            $check['chain_setting_recorded'] = 1 === count( $commit ) && 'CHAIN' === ( $commit[0]['completion_type'] ?? null );
            $check['callbacks_observed_closed_connection'] = ! array_filter( $hooks, static fn( $hook ) => false !== ( $hook['transaction_open'] ?? null ) );
        }
        if ( ! empty( $spec['unchanged'] ) ) $check['stored_rows_unchanged'] = $before === $db->state();
        if ( ! empty( $spec['no_business'] ) || ! empty( $spec['no_admission'] ) ) {
            $check['no_collaborator_or_hook_calls'] = [] === $GLOBALS['iarf_course_writer_contributor_calls']
                && [] === $GLOBALS['iarf_course_writer_admission_calls']
                && [] === $hooks;
        }
        if ( isset( $spec['error'] ) && in_array( $spec['error'], [ 'course_transaction_failed', 'translation_source_transaction_failed', 'syllabus_transaction_failed' ], true ) ) {
            $check['failed_start_cleanup_pair'] = [ 'start', 'rollback' ] === $transaction_ops;
        }
        $results[] = [
            'name' => $name,
            'passed' => ! in_array( false, $check, true ),
            'checks' => $check,
            'result' => is_wp_error( $result ) ? [ 'type' => 'WP_Error', 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ] : $result,
            'hooks' => $hooks,
            'events' => $db->events,
            'selects' => $db->selects,
            'admission' => $db->admission_events,
            'before' => $before,
            'final' => $db->state(),
        ];
    }
    return $results;
}

/** Actual draft DML ownership, retained preimages, canonical rows, and context defaults. */
function iarf_course_writer_metadata_cases(): array {
	$flat_syllabus   = array( 'file_version_id', 'subtitle_version_id', 'gdrive_file_id', 'is_encrypted', 'original_filename', 'youtube_id', 'subtitle_gdrive_id', 'subtitle_language' );
	$flat_attachment = array( 'file_version_id', 'gdrive_file_id', 'is_encrypted', 'original_filename' );
	$untrusted       = array_fill_keys( $flat_syllabus, array( 'stale_or_malicious' => true ) );
	$results         = array();
	foreach ( array( 'stored_context', 'explicit_context', 'new_inferred_link', 'new_explicit_context', 'new_root_resource', 'new_no_url_resource', 'new_syllabus_defaults' ) as $name ) {
		$GLOBALS['iarf_course_writer_hooks']             = array();
		$GLOBALS['iarf_course_writer_throw_hook']        = '';
		$GLOBALS['iarf_course_writer_contributor_error'] = null;
		$db = new IARF_Course_Writer_DB( array( 'metadata_media' => true ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind the actual draft owner to this case's finite CLI connection.
		$GLOBALS['wpdb']  = $db;
		$before           = $db->state();
		$attachment       = array(
			'id'    => 101,
			'title' => 'Material New',
		) + $untrusted;
		$expected_context = 'resource';
		if ( 'explicit_context' === $name ) {
			$attachment['library_item_id'] = 0;
			$attachment['context']         = 'reading';
			$expected_context              = 'reading';
		} elseif ( str_starts_with( $name, 'new_' ) && 'new_syllabus_defaults' !== $name ) {
			$attachment = array( 'url' => 'https://source.example/new.pdf' ) + $untrusted;
			if ( 'new_inferred_link' === $name ) {
				$expected_context = 'link';
			}
			if ( 'new_explicit_context' === $name ) {
				$attachment['context'] = 'reading';
				$expected_context      = 'reading'; }
			if ( 'new_root_resource' === $name ) {
				$attachment['library_item_id'] = 444;
				// Production commit 2c304a9c deliberately made owned-mode URL materials links.
				$expected_context = 'link';
			}
			if ( 'new_no_url_resource' === $name ) {
				$attachment['url'] = '';
			}
		}
		$item = array(
			'id'          => 2,
			'title'       => 'Lesson New',
			'attachments' => array( array( 'id' => 101 ) + $untrusted ),
		) + $untrusted;
		if ( in_array( $name, array( 'stored_context', 'explicit_context' ), true ) ) {
			$item['attachments'] = array( $attachment );
		}
		if ( 'new_syllabus_defaults' === $name ) {
			$items = array( $item, array( 'title' => 'New Lesson' ) + $untrusted );
		} else {
			$items = array( $item );
		}
		$materials                                    = str_starts_with( $name, 'new_' ) && 'new_syllabus_defaults' !== $name ? array( $attachment ) : array();
		$service                                      = new IARF_Course_Service();
		$result                                       = $service->update_syllabus( 9, $items, $materials, 8 );
		$after                                        = $db->state();
		$writes                                       = array_values( array_filter( $db->events, static fn( $event ) => in_array( $event['shape'] ?? '', array( 'syllabus_update', 'syllabus_insert', 'attachment_update', 'attachment_insert' ), true ) ) );
		$checks                                       = array(
			'true_result'               => true === $result,
			'revision_advanced_once'    => 9 === $after['courses'][9]['content_revision'],
			'closed_transaction'        => ! $db->transaction_open,
			'prepared_queries_consumed' => $db->prepared_queries_consumed(),
			'no_unknown_sql'            => array() === $db->unknown_operations,
		);
		$checks['actual_dml_omits_all_flat_media']    = 2 <= count( $writes ) && ! array_filter( $writes, static fn( $event ) => array_intersect_key( $event['data'], array_flip( str_starts_with( $event['shape'], 'syllabus_' ) ? $flat_syllabus : $flat_attachment ) ) );
		$checks['complete_syllabus_media_preimage']   = array_intersect_key( $before['syllabus'][2], array_flip( $flat_syllabus ) ) === array_intersect_key( $after['syllabus'][2], array_flip( $flat_syllabus ) );
		$checks['complete_attachment_media_preimage'] = array_intersect_key( $before['attachments'][101], array_flip( $flat_attachment ) ) === array_intersect_key( $after['attachments'][101], array_flip( $flat_attachment ) );
		$checks['canonical_tracks_and_sources_unchanged'] = $before['tracks'] === $after['tracks'] && $before['sources'] === $after['sources'];
		$checks['omitted_options_retained']               = $before['attachments'][101]['document_options'] === $after['attachments'][101]['document_options'];
		if ( 'new_syllabus_defaults' === $name ) {
			$checks['new_syllabus_schema_defaults'] = array(
				'file_version_id'     => 0,
				'subtitle_version_id' => 0,
				'gdrive_file_id'      => null,
				'is_encrypted'        => 0,
				'original_filename'   => null,
				'youtube_id'          => null,
				'subtitle_gdrive_id'  => '',
				'subtitle_language'   => 'en',
			) === array_intersect_key( $after['syllabus'][3] ?? array(), array_flip( $flat_syllabus ) );
		} elseif ( $materials ) {
			$row                                      = $after['attachments'][102] ?? array();
			$checks['new_attachment_schema_defaults'] = array(
				'file_version_id'   => 0,
				'gdrive_file_id'    => '',
				'is_encrypted'      => 0,
				'original_filename' => null,
			) === array_intersect_key( $row, array_flip( $flat_attachment ) );
			$checks['new_attachment_context']         = ( $row['context'] ?? null ) === $expected_context;
		} else {
			$checks['attachment_context_preserved_or_explicit'] = $expected_context === $after['attachments'][101]['context'];
		}
		$results[] = array(
			'name'   => 'metadata_' . $name,
			'passed' => ! in_array( false, $checks, true ),
			'checks' => $checks,
			'result' => is_wp_error( $result ) ? $result->get_error_code() : $result,
			'events' => $db->events,
			'before' => $before,
			'final'  => $after,
		);
	}
	return $results;
}

function iarf_course_writer_main(): int {
    $args = $_SERVER['argv'] ?? [];
    $options = [];
    foreach ( $args as $arg ) if ( preg_match( '/^--([^=]+)=(.*)$/', $arg, $m ) ) $options[$m[1]] = $m[2];
    $cases = iarf_course_writer_case_map();
    if ( in_array( '--list-cases', $args, true ) ) { echo implode( "\n", array_keys( $cases ) ) . "\n"; return 0; }
    $service_dir = $options['service-dir'] ?? dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services';
    try { iarf_course_writer_services( $service_dir ); }
    catch ( Throwable $error ) { fwrite( STDERR, $error->getMessage() . "\n" ); return 2; }
    if ( isset( $options['case'] ) ) {
        $selected = array_filter( array_map( 'trim', explode( ',', $options['case'] ) ) );
        foreach ( $selected as $name ) if ( ! isset( $cases[$name] ) ) { fwrite( STDERR, 'Unknown case: ' . $name . "\n" ); return 2; }
    } else $selected = array_keys( $cases );
    $results = [];
    foreach ( $selected as $name ) $results[] = iarf_course_writer_run_case( $name, $cases[$name] );
	if ( ! isset( $options['case'] ) ) {
		$results = array_merge( $results, iarf_course_writer_classification_order_cases(), iarf_course_writer_header_validation_cases(), iarf_course_writer_guard_cases(), iarf_course_writer_metadata_cases() );
	}
    $passed = count( array_filter( $results, static fn( $row ) => $row['passed'] ) );
    $report = [ 'schema' => 'iarf.course-writer-transaction.v1', 'service_dir' => realpath( $service_dir ) ?: $service_dir, 'case_count' => count( $results ), 'passed' => $passed, 'failed' => count( $results ) - $passed, 'cases' => $results ];
    $json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( isset( $options['report'] ) ) {
        $path = $options['report'];
        if ( ! str_starts_with( $path, '/' ) ) { fwrite( STDERR, '--report must be an absolute path.\n' ); return 2; }
        if ( false === file_put_contents( $path, $json . "\n" ) ) { fwrite( STDERR, 'Could not write report: ' . $path . "\n" ); return 2; }
        echo json_encode( [ 'report' => $path, 'case_count' => count( $results ), 'passed' => $passed, 'failed' => count( $results ) - $passed ], JSON_UNESCAPED_SLASHES ) . "\n";
    } else {
        echo sprintf( "Course writer transactions: %d passed, %d failed.\n", $passed, count( $results ) - $passed );
        foreach ( $results as $row ) if ( ! $row['passed'] ) echo $row['name'] . ': ' . implode( ', ', array_keys( array_filter( $row['checks'], static fn( $ok ) => ! $ok ) ) ) . "\n";
    }
    return $passed === count( $results ) ? 0 : 1;
}

if ( isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) exit( iarf_course_writer_main() );
