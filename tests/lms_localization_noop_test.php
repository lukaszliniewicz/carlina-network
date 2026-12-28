<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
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

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function current_time( $type, $gmt = false ): string { return $gmt ? get_gmt_from_date( '2026-10-03 12:34:56' ) : '2026-10-03 12:34:56'; }
function get_gmt_from_date( $date ): string { $zone = new DateTimeZone( $GLOBALS['test_site_timezone'] ?? 'UTC' ); return ( new DateTimeImmutable( (string) $date, $zone ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ); }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_current_user_id(): int { return (int) ( $GLOBALS['test_current_user'] ?? 77 ); }
function absint( $value ): int { return abs( (int) $value ); }
function user_can( $user_id, $capability ): bool { return 'manage_options' === $capability && ! empty( $GLOBALS['test_staff'][(int) $user_id] ); }
function get_user_meta( $user_id, $key = '', $single = false ) { return $GLOBALS['test_meta'][(int) $user_id][ $key ] ?? ''; }
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_is_serving_rest_request(): bool { return (bool) ( $GLOBALS['test_person'] ?? true ); }
function wp_validate_auth_cookie( $cookie, $scheme = '' ) { return ( $GLOBALS['test_person'] ?? true ) ? get_current_user_id() : 0; }
function wp_verify_nonce( $nonce, $action ): bool { return (bool) ( $GLOBALS['test_person'] ?? true ) && 'wp_rest' === $action; }
function test_set_person( bool $person ): void {
    $GLOBALS['test_person'] = $person;
    $GLOBALS['wp_rest_auth_cookie'] = $person;
    $_SERVER['HTTP_X_WP_NONCE'] = $person ? 'test-nonce' : '';
}
// The pre-existing cases are person requests unless a case says otherwise.
test_set_person( true );
function do_action( ...$args ): void {
    if ( ! isset( $args[0] ) || 'iarf_lms_course_revision_advanced' !== $args[0] ) return;
    $wpdb = $GLOBALS['wpdb'] ?? null;
    if ( ! $wpdb instanceof IARF_LMS_Localization_Noop_Test_DB ) return;
    $wpdb->hooks[] = [
        'args' => $args,
        'transaction_open' => $wpdb->transaction_open,
        'course_revision' => $wpdb->courses[(int) ( $args[1] ?? 0 )]['content_revision'] ?? null,
        'localizations' => $wpdb->localizations,
        'db_state' => localization_noop_db_state( $wpdb ),
    ];
    if ( $wpdb->throw_on_hook ) throw new RuntimeException( 'Test hook failure after commit.' );
}

final class IARF_LMS_Localization_Noop_Test_DB {
    public string $prefix = 'wp_';
	/**
	 * Simulated wpdb read error.
	 *
	 * @var string
	 */
	public string $last_error = '';
    public array $courses = [];
    public array $syllabus = [];
	/**
	 * Attachment rows keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $attachments = array();

	/**
	 * Library item versions keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $versions = array();

	/**
	 * Retained media tracks keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $media_tracks      = array();
	/**
	 * Canonical media source rows keyed by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $media_sources     = array();
    public array $course_languages = [];
    public array $language_registry = [];
    public array $localizations = [];
    public string $users = 'wp_users';
    public array $user_rows = [];
    public int $users_queries = 0;
    /** Course-structure fixtures for the completion count. */
    public array $pages = [];
    public array $page_translations = [];
    public array $sections = [];
    public array $section_translations = [];
    public bool $structure_tables = false;
    public array $events = [];
    public array $hooks = [];
	/**
	 * Injected read failures keyed by source family.
	 *
	 * @var array<string, string>
	 */
	public array $read_faults = array();

	/**
	 * Source-family read trace.
	 *
	 * @var array<int, string>
	 */
	public array $source_reads = array();

	/**
	 * Staleness-candidate read trace.
	 *
	 * @var array<int, string>
	 */
	public array $candidate_reads  = array();
    public int $touch_calls = 0;
    public int $completion_updates = 0;
	/**
	 * Number of retained media-track updates.
	 *
	 * @var int
	 */
	public int $media_track_update_calls  = 0;
    public int $start_calls = 0;
    public int $commit_calls = 0;
    public int $rollback_calls = 0;
    public int $lock_reads = 0;
    public int $localization_update_calls = 0;
    public bool $transaction_open = false;
    public bool $fail_start = false;
    public bool $fail_commit = false;
    public bool $fail_completion = false;
    public bool $fail_revision = false;
    public bool $throw_on_hook = false;
    public int $transaction_result = 1;
    public int $next_localization_id = 1;
    public ?int $fail_localization_id = null;
    private ?array $transaction_snapshot = null;

    public function __construct( int $revision = 5 ) {
        $this->courses[9] = [
            'id' => 9,
            'manager_user_id' => 77,
            'instructor_id' => 0,
            'source_language' => 'en',
            'title' => 'Source course',
            'description' => 'Source description',
            'content_revision' => $revision,
            'status' => 'published',
            'published_revision_id' => 41,
            'publication_state' => 'published',
            'sync_state' => 'idle',
        ];
        $this->syllabus[2] = [
            'id' => 2,
            'course_id' => 9,
            'parent_id' => 0,
            'sort_order' => 1,
            'title' => 'Source lesson',
            'description' => 'Lesson description',
        ];
        $this->course_languages = [
            '9:pl' => [ 'course_id' => 9, 'language_code' => 'pl', 'workflow_status' => 'published', 'completion_percent' => 100 ],
            '9:de' => [ 'course_id' => 9, 'language_code' => 'de', 'workflow_status' => 'published', 'completion_percent' => 100 ],
        ];
        $this->language_registry = [ 'en' => true, 'pl' => true, 'de' => true ];
    }

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[ds]/',
                static function ( array $match ) use ( $arg ): string {
                    if ( '%d' === $match[0] ) return (string) (int) $arg;
                    return "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function query( string $query ) {
        $query = trim( $query );
        $this->events[] = $query;
        if ( 'START TRANSACTION' === $query ) {
            $this->start_calls++;
            if ( $this->fail_start ) return false;
            $this->transaction_snapshot = $this->snapshot();
            $this->transaction_open = true;
            return $this->transaction_result;
        }
        if ( 'COMMIT' === $query ) {
            $this->commit_calls++;
            if ( $this->fail_commit ) return false;
            $this->transaction_snapshot = null;
            $this->transaction_open = false;
            return $this->transaction_result;
        }
        if ( 'ROLLBACK' === $query ) {
            $this->rollback_calls++;
            if ( null !== $this->transaction_snapshot ) $this->restore( $this->transaction_snapshot );
            $this->transaction_snapshot = null;
            $this->transaction_open = false;
            return 1;
        }
        if ( false !== strpos( $query, 'UPDATE wp_iarf_lms_courses SET content_revision' ) ) {
            $this->touch_calls++;
            if ( $this->fail_revision ) return false;
            $course_id = (int) ( preg_match( '/WHERE id = (\d+)/', $query, $matches ) ? $matches[1] : 0 );
            if ( ! isset( $this->courses[$course_id] ) ) return false;
            $course = &$this->courses[$course_id];
            $course['content_revision']++;
            $course['sync_state'] = 'dirty';
            $course['publication_state'] = ( 'published' === $course['status'] && (int) $course['published_revision_id'] > 0 ) ? 'published' : 'draft';
            return 1;
        }
        if ( false !== strpos( $query, "SET workflow_status = 'published', published_at = UTC_TIMESTAMP()" ) ) {
            $id = (int) ( preg_match( '/WHERE id = (\d+)/', $query, $matches ) ? $matches[1] : 0 );
            $course_id = (int) ( preg_match( '/course_id = (\d+)/', $query, $matches ) ? $matches[1] : 0 );
            $language = preg_match( "/language_code = '([^']*)'/", $query, $matches ) ? $matches[1] : '';
            $hash = preg_match( "/source_hash = '([a-f0-9]{64})'/", $query, $matches ) ? $matches[1] : '';
            foreach ( $this->localizations as $lid => $row ) {
                if ( (int) $row['id'] === $id && (int) $row['course_id'] === $course_id && $row['language_code'] === $language
                    && $row['source_hash'] === $hash && empty( $row['is_stale'] )
                    && in_array( $row['workflow_status'], [ 'approved', 'published' ], true ) ) {
                    $this->localizations[ $lid ]['workflow_status'] = 'published';
                    $this->localizations[ $lid ]['published_at'] = '2026-10-03 12:34:56';
                    return 1;
                }
            }
            return 0;
        }
        if ( false !== strpos( $query, "SET workflow_status = 'published'" ) && false !== strpos( $query, 'iarf_lms_course_languages' ) ) {
            $course_id = (int) ( preg_match( '/course_id = (\d+)/', $query, $matches ) ? $matches[1] : 0 );
            $language = preg_match( "/language_code = '([^']*)'/", $query, $matches ) ? $matches[1] : '';
            $key = $course_id . ':' . $language;
            if ( ! isset( $this->course_languages[ $key ] ) ) return 0;
            $this->course_languages[ $key ]['workflow_status'] = 'published';
            return 1;
        }
        // Completion recalculation: the stamp moves only when the stored values change, as in the production CASE.
        if ( 1 === preg_match( "/^UPDATE wp_iarf_lms_course_languages SET updated_at = CASE WHEN completion_percent = (\\d+) AND workflow_status = '([^']*)' THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, completion_percent = (\\d+), workflow_status = '([^']*)' WHERE course_id = (\\d+) AND language_code = '([^']*)'$/", $query, $m ) ) {
            $this->completion_updates++;
            if ( $this->fail_completion ) return false;
            $key = (int) $m[5] . ':' . $m[6];
            if ( ! isset( $this->course_languages[$key] ) ) return 0;
            $row = $this->course_languages[$key];
            $changed = (int) ( $row['completion_percent'] ?? -1 ) !== (int) $m[3] || (string) ( $row['workflow_status'] ?? '' ) !== $m[4];
            $this->course_languages[$key]['completion_percent'] = (int) $m[3];
            $this->course_languages[$key]['workflow_status'] = $m[4];
            if ( $changed ) $this->course_languages[$key]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            return $changed ? 1 : 0;
        }
        // Staleness sweep: the stamp moves only when is_stale actually changes, as in the production CASE.
        if ( 1 === preg_match( "/^UPDATE wp_iarf_lms_localizations SET updated_at = CASE WHEN is_stale = (\\d+) THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, is_stale = (\\d+) WHERE id = (\\d+)$/", $query, $m ) ) {
            $id = (int) $m[3];
            $this->localization_update_calls++;
            if ( $id === $this->fail_localization_id ) return false;
            if ( ! isset( $this->localizations[$id] ) ) return 0;
            $changed = (int) ( $this->localizations[$id]['is_stale'] ?? -1 ) !== (int) $m[2];
            $this->localizations[$id]['is_stale'] = (int) $m[2];
            if ( $changed ) $this->localizations[$id]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            return $changed ? 1 : 0;
        }
        // Derivative demotion: the stamp moves only when the stored readiness or default flag changes.
        if ( 1 === preg_match( "/^UPDATE wp_iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status = '([^']*)' AND is_default = (\\d+) THEN updated_at ELSE UTC_TIMESTAMP\\(\\) END, readiness_status = '([^']*)', is_default = (\\d+) WHERE id = (\\d+) AND course_id = (\\d+)$/", $query, $m ) ) {
            $id = (int) $m[5];
            $course_id = (int) $m[6];
            ++$this->media_track_update_calls;
            if ( ! isset( $this->media_tracks[ $id ] ) || (int) $this->media_tracks[ $id ]['course_id'] !== $course_id ) return false;
            $row = $this->media_tracks[ $id ];
            $unchanged = (string) ( $row['readiness_status'] ?? '' ) === $m[1] && (int) ( $row['is_default'] ?? -1 ) === (int) $m[2];
            $this->media_tracks[ $id ]['readiness_status'] = $m[3];
            $this->media_tracks[ $id ]['is_default'] = (int) $m[4];
            if ( ! $unchanged ) $this->media_tracks[ $id ]['updated_at'] = gmdate( 'Y-m-d H:i:s' );
            return 1;
        }
        throw new RuntimeException( 'Unexpected fake DB query: ' . $query );
    }

    public bool $reviewed_via_column = false;

    public function get_var( string $query ) {
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
            $table = $this->matched_string( $query, "/'([^']+)'/" );
            if ( in_array( $table, [ 'wp_iarf_lms_courses', 'wp_iarf_lms_course_languages', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments', 'wp_iarf_lms_localizations' ], true ) ) return $table;
            return $this->structure_tables ? $table : 0;
        }
        if ( false !== strpos( $query, 'SHOW COLUMNS FROM' ) ) {
            return $this->reviewed_via_column && false !== strpos( $query, "'reviewed_via'" ) ? 'reviewed_via' : null;
        }
        if ( false !== strpos( $query, 'iarf_content_languages' ) ) {
            $language = $this->matched_string( $query, '/language_code = \'([^\']*)\'/' );
            return isset( $this->language_registry[$language] ) ? 1 : 0;
        }
        if ( false !== strpos( $query, 'iarf_lms_course_languages' ) ) {
            $course_id = (int) $this->matched_string( $query, '/course_id = (\d+)/' );
            $language = $this->matched_string( $query, '/language_code = \'([^\']*)\'/' );
            return isset( $this->course_languages[$course_id . ':' . $language] ) ? 1 : 0;
        }
        if ( false !== strpos( $query, 'COUNT(*) FROM wp_iarf_lms_courses' ) ) {
            $course_id = (int) $this->matched_string( $query, '/id = (\d+)/' );
            return isset( $this->courses[$course_id] ) ? 1 : 0;
        }
        if ( false !== strpos( $query, 'COUNT(*) FROM wp_iarf_lms_syllabus' ) ) {
            $entity_id = (int) $this->matched_string( $query, '/id = (\d+)/' );
            return isset( $this->syllabus[$entity_id] ) ? 1 : 0;
        }
        if ( false !== strpos( $query, 'COUNT(*) FROM wp_iarf_lms_attachments' ) ) return 0;
        if ( false !== strpos( $query, 'SELECT content_revision FROM wp_iarf_lms_courses' ) ) {
            $course_id = (int) $this->matched_string( $query, '/id = (\d+)/' );
            return $this->courses[$course_id]['content_revision'] ?? null;
        }
        return 0;
    }

    public function get_row( string $query, $output = null ) {
        if ( false !== strpos( $query, 'FOR UPDATE' ) ) $this->lock_reads++;
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses' ) ) {
			if ( false !== strpos( $query, 'source_language' ) ) {
				$this->source_reads[] = 'courses';
				$fault                = $this->injected_read( 'courses', 'get_row' );
				if ( $fault['injected'] ) {
					return $fault['result'];
				}
			}
            $course_id = (int) $this->matched_string( $query, '/id = (\d+)/' );
            $course = $this->courses[$course_id] ?? null;
            if ( ! $course ) return null;
            if ( false !== strpos( $query, 'SELECT source_language,title,description' ) || false !== strpos( $query, 'SELECT source_language, title, description' ) ) {
                $course = array_intersect_key( $course, array_flip( [ 'source_language', 'title', 'description' ] ) );
            }
            return ARRAY_A === $output ? $course : (object) $course;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_course_languages' ) ) {
            $course_id = (int) $this->matched_string( $query, '/course_id = (\d+)/' );
            $language  = $this->matched_string( $query, "/language_code = '([^']*)'/" );
            $row       = $this->course_languages[ $course_id . ':' . $language ] ?? null;
            if ( ! $row ) return null;
            $assignment = [
                'translator_user_id' => (int) ( $row['translator_user_id'] ?? 0 ),
                'reviewer_user_id'   => (int) ( $row['reviewer_user_id'] ?? 0 ),
            ];
            return ARRAY_A === $output ? $assignment : (object) $assignment;
        }
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_localizations' ) ) {
            $entity_type = $this->matched_string( $query, '/entity_type = \'([^\']*)\'/' );
            $entity_id = (int) $this->matched_string( $query, '/entity_id = (\d+)/' );
            $language = $this->matched_string( $query, '/language_code = \'([^\']*)\'/' );
            foreach ( $this->localizations as $row ) {
                if ( (int) $row['course_id'] === 9 && $row['entity_type'] === $entity_type && (int) $row['entity_id'] === $entity_id && $row['language_code'] === $language ) return $row;
            }
        }
        return null;
    }

	/**
	 * Return fake rows for source and candidate queries.
	 *
	 * @param string $query SQL query.
	 * @param mixed  $output Requested output format.
	 * @return mixed
	 * @throws RuntimeException When a configured fake read throws.
	 */
	public function get_results( string $query, $output = null ) {
		unset( $output );
		if ( false !== strpos( $query, 'wp_users' ) ) {
			$this->users_queries++;
			preg_match_all( '/\d+/', $query, $matches );
			$ids = array_map( 'intval', $matches[0] ?? [] );
			return array_values( array_filter( $this->user_rows, static fn( $row ) => in_array( (int) $row['ID'], $ids, true ) ) );
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_syllabus' ) ) {
			$this->source_reads[] = 'syllabus';
			$fault                = $this->injected_read( 'syllabus', 'get_results' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
			return $this->source_rows( array_values( $this->syllabus ), $query );
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_attachments' ) ) {
			$this->source_reads[] = 'attachments';
			$fault                = $this->injected_read( 'attachments', 'get_results' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
			return $this->source_rows( array_values( $this->attachments ), $query );
		}
		if ( false !== strpos( $query, 'FROM wp_free_library_item_versions' ) ) {
			$this->source_reads[] = 'versions';
			$fault                = $this->injected_read( 'versions', 'get_results' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
			return $this->source_rows( array_values( $this->versions ), $query );
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_media_tracks' ) ) {
			if ( false !== strpos( $query, "role = 'main'" ) ) {
				$this->source_reads[] = 'media_tracks';
				$fault                = $this->injected_read( 'source_media_tracks', 'get_results' );
				if ( $fault['injected'] ) {
					return $fault['result'];
				}
				$attachment_ids = $this->source_in_ids( $query, 'entity_id' );
				return array_values(
					array_filter(
						$this->media_tracks,
						static function ( array $row ) use ( $attachment_ids ): bool {
							return 9 === (int) $row['course_id']
							&& 'attachment' === (string) $row['entity_type']
							&& 'main' === (string) $row['role']
							&& 'ready' === (string) $row['readiness_status']
							&& null !== $attachment_ids
							&& in_array( (int) $row['entity_id'], $attachment_ids, true );
						}
					)
				);
			}
			$this->candidate_reads[] = 'media_tracks';
			$fault                   = $this->injected_read( 'media_tracks', 'get_results' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
			return array_values(
				array_filter(
					$this->media_tracks,
					static function ( array $row ): bool {
						return 9 === (int) $row['course_id']
							&& 'attachment' === (string) $row['entity_type']
							&& 'translated_document' === (string) $row['role'];
					}
				)
			);
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_media_sources' ) ) {
			$this->source_reads[] = 'media_sources';
			$fault                = $this->injected_read( 'media_sources', 'get_results' );
			if ( $fault['injected'] ) {
				return $fault['result'];
			}
			$track_ids = $this->source_in_ids( $query, 'track_id' );
			return array_values(
				array_filter(
					$this->media_sources,
					static function ( array $row ) use ( $track_ids ): bool {
						return 'ready' === (string) $row['readiness_status']
							&& null !== $track_ids
							&& in_array( (int) $row['track_id'], $track_ids, true );
					}
				)
			);
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_pages p' ) ) {
			$language = $this->matched_string( $query, "/t.language_code = '([^']*)'/" );
			$course_id = (int) $this->matched_string( $query, '/p.course_id = (\d+)/' );
			$rows = [];
			foreach ( $this->pages as $page ) {
				if ( (int) $page['course_id'] !== $course_id ) continue;
				$translation = $this->page_translations[ (int) $page['id'] . ':' . $language ] ?? null;
				$rows[] = [
					'title' => $page['title'],
					'body' => $page['body'],
					'body_hash' => $page['body_hash'],
					'translation_status' => $translation['status'] ?? null,
					'source_body_hash' => $translation['source_body_hash'] ?? null,
				];
			}
			return $rows;
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_sections s' ) ) {
			$language = $this->matched_string( $query, "/t.language_code = '([^']*)'/" );
			$course_id = (int) $this->matched_string( $query, '/s.course_id = (\d+)/' );
			$rows = [];
			foreach ( $this->sections as $section ) {
				if ( (int) $section['course_id'] !== $course_id ) continue;
				$translation = $this->section_translations[ (int) $section['id'] . ':' . $language ] ?? null;
				$rows[] = [
					'title' => $section['title'],
					'description' => $section['description'],
					'translation_status' => $translation['status'] ?? null,
				];
			}
			return $rows;
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_localizations' ) ) {
			if ( preg_match( '/SELECT\s+id,\s*course_id,\s*entity_type,\s*entity_id,\s*language_code,\s*source_hash\s+FROM/i', $query ) ) {
				$this->candidate_reads[] = 'localizations';
				$fault                   = $this->injected_read( 'localizations', 'get_results' );
				if ( $fault['injected'] ) {
					return $fault['result'];
				}
				return array_values(
					array_map(
						static function ( array $row ): array {
							return array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'entity_type', 'entity_id', 'language_code', 'source_hash' ) ) );
						},
						array_filter( $this->localizations, static fn( array $row ): bool => 9 === (int) $row['course_id'] )
					)
				);
			}
			$language = $this->matched_string( $query, '/language_code = \'([^\']*)\'/' );
			return array_values(
				array_filter(
					$this->localizations,
					static function ( array $row ) use ( $language ): bool {
						return '' === $language || $row['language_code'] === $language;
					}
				)
			);
		}
		return array();
	}

    public function update( string $table, array $data, array $where ) {
        if ( 'wp_iarf_lms_localizations' === $table ) {
            $id = (int) ( $where['id'] ?? 0 );
            $this->localization_update_calls++;
            if ( $id === $this->fail_localization_id ) return false;
            if ( ! isset( $this->localizations[$id] ) ) return false;
            $before = $this->localizations[$id];
            $this->localizations[$id] = array_merge( $before, $data );
            return $this->localizations[$id] === $before ? 0 : 1;
        }
        if ( 'wp_iarf_lms_course_languages' === $table ) {
            $this->completion_updates++;
            if ( $this->fail_completion ) return false;
            $key = (int) ( $where['course_id'] ?? 0 ) . ':' . (string) ( $where['language_code'] ?? '' );
            if ( isset( $this->course_languages[$key] ) ) $this->course_languages[$key] = array_merge( $this->course_languages[$key], $data );
            return 1;
		}
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			$id        = (int) ( $where['id'] ?? 0 );
			$course_id = (int) ( $where['course_id'] ?? 0 );
			++$this->media_track_update_calls;
			if ( ! isset( $this->media_tracks[ $id ] ) || (int) $this->media_tracks[ $id ]['course_id'] !== $course_id ) {
				return false;
			}
			$this->media_tracks[ $id ] = array_merge( $this->media_tracks[ $id ], $data );
			return 1;
        }
        throw new RuntimeException( 'Unexpected fake DB update: ' . $table );
    }

    public function insert( string $table, array $data ) {
        if ( 'wp_iarf_lms_localizations' !== $table ) throw new RuntimeException( 'Unexpected fake DB insert: ' . $table );
        $data['id'] = $this->next_localization_id++;
        $this->localizations[$data['id']] = $data;
        return 1;
    }

    private function matched_string( string $query, string $pattern ): string {
        return preg_match( $pattern, $query, $matches ) ? (string) $matches[1] : '';
    }

	/**
	 * Apply the SQL scope to fake source rows.
	 *
	 * @param array  $rows Candidate rows.
	 * @param string $query SQL query.
	 * @return array
	 */
	private function source_rows( array $rows, string $query ): array {
		$rows = array_values( array_filter( $rows, fn( array $row ): bool => $this->source_row_matches_scope( $query, $row ) ) );
		if ( false !== strpos( $query, 'wp_free_library_item_versions' ) ) {
			$ids = $this->source_in_ids( $query );
			return array_values( array_filter( $rows, static fn( array $row ): bool => in_array( (int) $row['id'], $ids, true ) ) );
		}
		return $rows;
	}

	/**
	 * Check whether a fake row matches the SQL identity scope.
	 *
	 * @param string $query SQL query.
	 * @param array  $row Candidate row.
	 * @return bool
	 */
	private function source_row_matches_scope( string $query, array $row ): bool {
		if ( preg_match( '/\\bcourse_id\\s*=\\s*(\\d+)/i', $query, $match ) && (int) ( $row['course_id'] ?? 0 ) !== (int) $match[1] ) {
			return false;
		}
		$ids = $this->source_in_ids( $query );
		return null === $ids || in_array( (int) $row['id'], $ids, true );
	}

	/**
	 * Read an optional ID list from fake SQL.
	 *
	 * @param string $query SQL query.
	 * @return array<int, int>|null
	 */
	private function source_in_ids( string $query, string $column = 'id' ): ?array {
		if ( ! preg_match( '/\\b' . preg_quote( $column, '/' ) . '\\s+IN\\s*\\(([^)]*)\\)/i', $query, $match ) ) {
			return null;
		}
		if ( '' === trim( $match[1] ) ) {
			return array();
		}
		return array_map( 'intval', explode( ',', $match[1] ) );
	}

	/**
	 * Return a configured read fault for the requested fake query.
	 *
	 * @param string $name Read family name.
	 * @param string $method Read method name.
	 * @return array{injected: bool, result: mixed}
	 * @throws RuntimeException When the fault is configured to throw.
	 */
	private function injected_read( string $name, string $method ): array {
		$fault = $this->read_faults[ $name ] ?? null;
		if ( null === $fault ) {
			return array(
				'injected' => false,
				'result'   => null,
			);
		}
		if ( 'throw' === $fault ) {
			throw new RuntimeException( 'Simulated source-read exception.' );
		}
		if ( 'sql_error' === $fault ) {
			$this->last_error = 'Simulated database read error.';
			return array(
				'injected' => true,
				'result'   => 'get_row' === $method ? null : array(),
			);
		}
		if ( 'false' === $fault ) {
			return array(
				'injected' => true,
				'result'   => false,
			);
		}
		if ( 'null' === $fault ) {
			return array(
				'injected' => true,
				'result'   => null,
			);
		}
		if ( 'malformed' === $fault ) {
			return array(
				'injected' => true,
				'result'   => array( array( 'id' => 1 ) ),
			);
		}
		return array(
			'injected' => false,
			'result'   => null,
		);
	}
	/**
	 * Capture in-memory rows for the fake transaction.
	 *
	 * @return array
	 */
	private function snapshot(): array {
		return array( $this->courses, $this->localizations, $this->course_languages, $this->media_tracks, $this->next_localization_id );
	}

	/**
	 * Restore in-memory rows after a fake rollback.
	 *
	 * @param array $snapshot State captured before the transaction.
	 * @return void
	 */
	private function restore( array $snapshot ): void {
		[ $this->courses, $this->localizations, $this->course_languages, $this->media_tracks, $this->next_localization_id ] = $snapshot;
	}
}

function localization_noop_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS localization no-op test failed: {$message}\n" );
        exit( 1 );
    }
}

function localization_noop_source_hash( string $language, string $title, string $description ): string {
    return hash( 'sha256', wp_json_encode( [
        'source_language' => $language,
        'title' => $title,
        'description' => $description,
        'material_identity' => null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}

function localization_noop_row( int $id, string $entity_type, int $entity_id, string $title, string $description, string $status, string $source_hash, int $revision = 3 ): array {
    return [
        'id' => $id,
        'course_id' => 9,
        'entity_type' => $entity_type,
        'entity_id' => $entity_id,
        'language_code' => 'pl',
        'title' => $title,
        'description' => $description,
        'workflow_status' => $status,
        'source_hash' => $source_hash,
        'is_stale' => 0,
        'provenance' => 'manual',
        'revision' => $revision,
        'translator_user_id' => 12,
        'reviewer_user_id' => 13,
        'review_notes' => 'Reviewed translation',
        'reviewed_at' => '2026-09-01 10:00:00',
        'reviewed_via' => null,
        'published_at' => '2026-09-02 10:00:00',
    ];
}

$service_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
$selected_case = null;
foreach ( array_slice( $argv ?? [], 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--service=' ) ) $service_path = substr( $argument, strlen( '--service=' ) );
    elseif ( str_starts_with( $argument, '--case=' ) ) $selected_case = substr( $argument, strlen( '--case=' ) );
}
require_once $service_path;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

function localization_noop_db_state( IARF_LMS_Localization_Noop_Test_DB $db ): string {
    return serialize( [ $db->courses, $db->localizations, $db->course_languages, $db->next_localization_id ] );
}

function localization_noop_db_hooks( IARF_LMS_Localization_Noop_Test_DB $db ): array {
    return $db->hooks;
}

function localization_noop_context( string $method, array $options = [] ): array {
    $db = new IARF_LMS_Localization_Noop_Test_DB( 8 );
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $lesson_hash = localization_noop_source_hash( 'en', 'Source lesson', 'Lesson description' );
    $db->localizations = [
        51 => localization_noop_row( 51, 'course', 9, 'Polish course', 'Polish description', $options['first_status'] ?? 'in_review', $course_hash, 6 ),
        52 => localization_noop_row( 52, 'syllabus', 2, 'Polish lesson', 'Lesson description', $options['second_status'] ?? 'in_review', $lesson_hash, 4 ),
    ];
    $GLOBALS['wpdb'] = $db;
    test_set_person( true );
    $GLOBALS['test_staff'] = [];
    $GLOBALS['test_meta'] = [];
    IARF_LMS_Translation_Access::reset_cache();
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $service = new IARF_LMS_Localization_Service();
    $units = [
        [ 'entity_type' => 'course', 'entity_id' => 9, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description' ],
        [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'source_hash' => $lesson_hash, 'title' => 'Polish lesson', 'description' => 'Lesson description' ],
    ];
    if ( ! empty( $options['changed'] ) ) $units[0]['title'] = 'Changed Polish course';
    if ( isset( $options['second_hash'] ) ) $units[1]['source_hash'] = $options['second_hash'];
    if ( isset( $options['unit_notes'] ) ) {
        foreach ( $options['unit_notes'] as $index => $notes ) $units[$index]['review_notes'] = $notes;
    }
    $invoke = static function () use ( $service, $method, $options, $course_hash, $units ) {
        if ( 'save_localization' === $method ) {
            $title = empty( $options['changed'] ) ? 'Polish course' : 'Changed Polish course';
            return $service->save_localization( 9, 'course', 9, 'pl', [
                'expected_revision' => 8, 'source_hash' => $course_hash, 'title' => $title,
                'description' => 'Polish description', 'provenance' => 'manual',
            ] );
        }
        if ( 'save_translation_drafts' === $method ) return $service->save_translation_drafts( 9, 'pl', $units, 8, 'en', 'manual' );
        if ( 'transition_localization' === $method ) {
            return $service->transition_localization( 9, 'course', 9, 'pl', $options['target'] ?? 'approved', 8, $options['notes'] ?? null, $course_hash );
        }
        if ( 'transition_translation_batch' === $method ) {
            return $service->transition_translation_batch( 9, 'pl', $units, $options['target'] ?? 'approved', 8, 'en', $options['notes'] ?? null );
        }
        throw new InvalidArgumentException( 'Unknown localization test method: ' . $method );
    };
    return [ $db, $invoke ];
}

/**
 * Build a fixture with stable source rows and matching translation candidates.
 *
 * @return array{0: IARF_LMS_Localization_Noop_Test_DB, 1: IARF_LMS_Localization_Service, 2: array<string, string>}
 */
function localization_noop_staleness_context(): array {
	$db                    = new IARF_LMS_Localization_Noop_Test_DB( 8 );
	$db->attachments[101]  = array(
		'id'                => 101,
		'course_id'         => 9,
		'syllabus_id'       => 2,
		'sort_order'        => 1,
		'custom_title'      => 'Source handout',
		'description'       => 'Source PDF description',
		'library_item_id'   => 701,
		'library_sync_mode' => 'owned',
		'file_version_id'   => 11,
		'gdrive_file_id'    => null,
		'url'               => 'https://files.example/source.pdf',
		'original_filename' => 'source.pdf',
	);
	$db->versions[11]      = array(
		'id'                => 11,
		'item_id'           => 701,
		'source_type'       => 'gdrive',
		'source_value'      => 'versions/file-11',
		'source_hash'       => 'source-version-hash',
		'source_version_id' => 0,
		'version_role'      => 'main',
		'language_code'     => 'en',
		'timeline_group'    => 'original',
		'readiness_status'  => 'ready',
	);
	$db->media_tracks[62]  = array(
		'id'               => 62,
		'course_id'        => 9,
		'entity_type'      => 'attachment',
		'entity_id'        => 101,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'is_default'       => 1,
		'sort_order'       => 0,
	);
	$db->media_sources[72] = array(
		'id'                 => 72,
		'track_id'           => 62,
		'library_version_id' => 11,
		'readiness_status'   => 'ready',
		'is_default'         => 1,
	);
	global $wpdb;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This CLI fixture installs its isolated fake database.
	$wpdb    = $db;
	$service = new IARF_LMS_Localization_Service();
	$hashes  = array();
	foreach ( array( array( 'course', 9 ), array( 'syllabus', 2 ), array( 'attachment', 101 ) ) as [ $type, $id ] ) {
		$hash = $service->source_hash( 9, $type, $id );
		localization_noop_assert( is_string( $hash ), 'staleness fixture could not read initial ' . $type . ' source hash' );
		$hashes[ $type . ':' . $id ] = $hash;
	}
	$db->localizations    = array(
		51 => localization_noop_row( 51, 'course', 9, 'Polish course', 'Polish description', 'approved', $hashes['course:9'] ),
		52 => localization_noop_row( 52, 'syllabus', 2, 'Polish lesson', 'Lesson description', 'published', $hashes['syllabus:2'] ),
		53 => localization_noop_row( 53, 'attachment', 101, 'Polish handout', 'Polish PDF description', 'approved', $hashes['attachment:101'] ),
	);
	$db->media_tracks[61] = array(
		'id'               => 61,
		'course_id'        => 9,
		'entity_type'      => 'attachment',
		'entity_id'        => 101,
		'role'             => 'translated_document',
		'source_hash'      => $hashes['attachment:101'],
		'readiness_status' => 'ready',
		'is_default'       => 1,
	);
	$db->source_reads     = array();
	$db->candidate_reads  = array();
	return array( $db, $service, $hashes );
}

/**
 * Assert the finite required-source-read error.
 *
 * @param mixed  $result Service result.
 * @param string $context Assertion context.
 * @return void
 */
function localization_noop_assert_source_unavailable( $result, string $context ): void {
	localization_noop_assert(
		is_wp_error( $result )
		&& 'translation_source_read_failed' === $result->get_error_code()
		&& 'Could not read the translation source.' === $result->get_error_message()
		&& 503 === ( $result->get_error_data()['status'] ?? null ),
		$context . ' did not return the finite translation-source 503'
	);
}

// Preserve the existing no-op, guard, and save behavior assertions as the default baseline group.
function localization_noop_existing_cases(): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $lesson_hash = localization_noop_source_hash( 'en', 'Source lesson', 'Lesson description' );

    // Same-value saves and an empty patch preserve approved/published review data.
    $single_db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $single_db->localizations = [
        31 => localization_noop_row( 31, 'course', 9, 'Polish course', 'Polish description', 'approved', $course_hash ),
        32 => array_merge( localization_noop_row( 32, 'course', 9, 'German course', 'German description', 'published', $course_hash ), [ 'language_code' => 'de' ] ),
    ];
    $GLOBALS['wpdb'] = $single_db;
    $service = new IARF_LMS_Localization_Service();
    $approved_before = $single_db->localizations[31];
    $approved_result = $service->save_localization( 9, 'course', 9, 'pl', [
        'expected_revision' => 5,
        'source_hash' => $course_hash,
        'title' => 'Polish course',
        'description' => 'Polish description',
        'provenance' => 'manual',
    ] );
    localization_noop_assert( ! is_wp_error( $approved_result ) && true === ( $approved_result['unchanged'] ?? false ), 'same-value approved localization was not reported as unchanged' );
    localization_noop_assert( $approved_result['localization']['status'] === 'approved' && $single_db->localizations[31] === $approved_before, 'approved row metadata or revision changed on no-op' );
    localization_noop_assert( 5 === $approved_result['content_revision'] && 5 === $single_db->courses[9]['content_revision'], 'single no-op advanced the course revision' );
    localization_noop_assert( [] === localization_noop_db_hooks( $single_db ), 'single save no-op fired a revision hook' );

    $published_before = $single_db->localizations[32];
    $empty_patch_result = $service->save_localization( 9, 'course', 9, 'de', [ 'expected_revision' => 5, 'source_hash' => $course_hash ] );
    localization_noop_assert( ! is_wp_error( $empty_patch_result ) && true === ( $empty_patch_result['unchanged'] ?? false ), 'empty patch did not preserve an identical effective localization' );
    localization_noop_assert( $single_db->localizations[32] === $published_before && 'published' === $empty_patch_result['localization']['status'], 'published row metadata changed on empty-patch no-op' );
    localization_noop_assert( 'published' === $single_db->courses[9]['publication_state'] && 41 === $single_db->courses[9]['published_revision_id'], 'single no-op changed publication state' );
    localization_noop_assert( 2 === count( array_filter( $single_db->events, static function ( string $event ): bool { return 'COMMIT' === $event; } ) ), 'single no-op did not commit its read transactions' );
    localization_noop_assert( 0 === $single_db->touch_calls && 0 === $single_db->completion_updates, 'single no-op touched course or recalculated completion' );

    $change_result = $service->save_localization( 9, 'course', 9, 'pl', [
        'expected_revision' => 5,
        'source_hash' => $course_hash,
        'title' => 'Changed Polish course',
        'description' => 'Polish description',
        'provenance' => 'manual',
    ] );
    localization_noop_assert( ! is_wp_error( $change_result ) && empty( $change_result['unchanged'] ), 'intentional single change was marked unchanged' );
    localization_noop_assert( 'draft' === $single_db->localizations[31]['workflow_status'] && 4 === $single_db->localizations[31]['revision'], 'intentional change did not demote and revise the localization' );
    localization_noop_assert( 0 === $single_db->localizations[31]['reviewer_user_id'] && null === $single_db->localizations[31]['reviewed_at'] && null === $single_db->localizations[31]['published_at'], 'intentional change retained review/publication metadata' );
    localization_noop_assert( 6 === $change_result['content_revision'] && 6 === $single_db->courses[9]['content_revision'] && 1 === $single_db->touch_calls && 1 === $single_db->completion_updates, 'intentional change did not advance/recalculate exactly once' );
    localization_noop_assert( 3 === $single_db->start_calls && 3 === $single_db->commit_calls && 0 === $single_db->rollback_calls, 'single save fixture did not commit both no-ops and its changed save' );
    localization_noop_assert( 1 === count( localization_noop_db_hooks( $single_db ) ) && false === localization_noop_db_hooks( $single_db )[0]['transaction_open'], 'changed single save did not notify once after commit' );

    // A review note travels with the draft save: unchanged text with the same
    // note stays a no-op, while a changed note alone is a change that keeps
    // the workflow state and actors instead of demoting the row to draft.
    $notes_db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $notes_db->localizations = [
        33 => array_merge( localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'in_review', $course_hash ), [ 'published_at' => null ] ),
    ];
    $GLOBALS['wpdb'] = $notes_db;
    $notes_service = new IARF_LMS_Localization_Service();
    $same_note = $notes_service->save_localization( 9, 'course', 9, 'pl', [
        'expected_revision' => 5,
        'source_hash' => $course_hash,
        'title' => 'Polish course',
        'description' => 'Polish description',
        'provenance' => 'manual',
        'review_notes' => 'Reviewed translation',
    ] );
    localization_noop_assert( ! is_wp_error( $same_note ) && true === ( $same_note['unchanged'] ?? false ), 'unchanged text with the same note was not a no-op' );
    localization_noop_assert( 3 === $notes_db->localizations[33]['revision'] && 0 === $notes_db->touch_calls, 'same-note save advanced the localization or course revision' );

    $changed_note = $notes_service->save_localization( 9, 'course', 9, 'pl', [
        'expected_revision' => 5,
        'source_hash' => $course_hash,
        'title' => 'Polish course',
        'description' => 'Polish description',
        'provenance' => 'manual',
        'review_notes' => 'Please check the second paragraph.',
    ] );
    localization_noop_assert( ! is_wp_error( $changed_note ) && empty( $changed_note['unchanged'] ), 'changed note alone was reported as unchanged' );
    localization_noop_assert( 'Please check the second paragraph.' === $notes_db->localizations[33]['review_notes'], 'draft save did not store the review note' );
    localization_noop_assert( 'in_review' === $notes_db->localizations[33]['workflow_status'] && 12 === $notes_db->localizations[33]['translator_user_id'] && 13 === $notes_db->localizations[33]['reviewer_user_id'] && '2026-09-01 10:00:00' === $notes_db->localizations[33]['reviewed_at'], 'notes-only save changed workflow state or actors' );
    localization_noop_assert( 4 === $notes_db->localizations[33]['revision'] && 5 === $changed_note['content_revision'] && 0 === $notes_db->touch_calls && 0 === $notes_db->completion_updates, 'notes-only save moved the course revision or recalculated completion' );

    $text_and_note = $notes_service->save_localization( 9, 'course', 9, 'pl', [
        'expected_revision' => 5,
        'source_hash' => $course_hash,
        'title' => 'Revised Polish course',
        'description' => 'Polish description',
        'provenance' => 'manual',
        'review_notes' => 'Revised together with the text.',
    ] );
    localization_noop_assert( ! is_wp_error( $text_and_note ) && empty( $text_and_note['unchanged'] ), 'text change with a note was reported as unchanged' );
    localization_noop_assert( 'draft' === $notes_db->localizations[33]['workflow_status'] && 'Revised together with the text.' === $notes_db->localizations[33]['review_notes'], 'text change with a note did not demote to draft and store the note' );

    // Existing guards still reject a stale revision or source fingerprint before no-op handling.
    $guard_db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $guard_db->localizations[41] = localization_noop_row( 41, 'course', 9, 'Polish course', 'Polish description', 'approved', $course_hash );
    $GLOBALS['wpdb'] = $guard_db;
    $guard_service = new IARF_LMS_Localization_Service();
    $stale_revision = $guard_service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 4, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description' ] );
    localization_noop_assert( is_wp_error( $stale_revision ) && 'course_revision_conflict' === $stale_revision->get_error_code(), 'stale course revision bypassed the existing conflict guard' );
    $stale_hash = $guard_service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 5, 'source_hash' => str_repeat( 'a', 64 ), 'title' => 'Polish course', 'description' => 'Polish description' ] );
    localization_noop_assert( is_wp_error( $stale_hash ) && 'localization_source_changed' === $stale_hash->get_error_code(), 'stale source fingerprint bypassed the existing conflict guard' );
    localization_noop_assert( 0 === $guard_db->touch_calls && 0 === count( array_filter( $guard_db->events, static function ( string $event ): bool { return 'COMMIT' === $event; } ) ), 'guard failure entered the no-op commit path' );

    $make_batch_db = static function (): IARF_LMS_Localization_Noop_Test_DB {
        $db = new IARF_LMS_Localization_Noop_Test_DB( 8 );
        $db->localizations = [
            51 => localization_noop_row( 51, 'course', 9, 'Polish course', 'Polish description', 'published', localization_noop_source_hash( 'en', 'Source course', 'Source description' ), 6 ),
            52 => localization_noop_row( 52, 'syllabus', 2, 'Polish lesson', 'Lesson description', 'approved', localization_noop_source_hash( 'en', 'Source lesson', 'Lesson description' ), 4 ),
        ];
        return $db;
    };

    $batch_units = [
        [ 'entity_type' => 'course', 'entity_id' => 9, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description' ],
        [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'source_hash' => $lesson_hash, 'title' => 'Polish lesson', 'description' => 'Lesson description' ],
    ];

    // A fully unchanged batch commits without touching course or language state.
    $batch_db = $make_batch_db();
    $GLOBALS['wpdb'] = $batch_db;
    $batch_service = new IARF_LMS_Localization_Service();
    $all_unchanged = $batch_service->save_translation_drafts( 9, 'pl', $batch_units, 8, 'en', 'manual' );
    localization_noop_assert( ! is_wp_error( $all_unchanged ) && 0 === $all_unchanged['updated'] && 2 === $all_unchanged['unchanged'], 'unchanged batch counts are incorrect' );
    localization_noop_assert( 2 === count( $all_unchanged['localizations'] ) && [ 'course', 'syllabus' ] === array_column( $all_unchanged['localizations'], 'entity_type' ), 'unchanged batch did not return every requested unit in request order' );
    localization_noop_assert( 'published' === $all_unchanged['localizations'][0]['status'] && 'approved' === $all_unchanged['localizations'][1]['status'], 'unchanged batch demoted an existing localization' );
    localization_noop_assert( 8 === $all_unchanged['content_revision'] && 8 === $batch_db->courses[9]['content_revision'] && 0 === $batch_db->touch_calls && 0 === $batch_db->completion_updates, 'unchanged batch touched course or recalculated completion' );
    localization_noop_assert( in_array( 'COMMIT', $batch_db->events, true ), 'unchanged batch did not commit its read transaction' );
    localization_noop_assert( [] === localization_noop_db_hooks( $batch_db ), 'unchanged batch fired a revision hook' );

    // A mixed batch updates only its changed row and still returns unchanged identities.
    $mixed_db = $make_batch_db();
    $GLOBALS['wpdb'] = $mixed_db;
    $mixed_service = new IARF_LMS_Localization_Service();
    $mixed_units = $batch_units;
    $mixed_units[1]['title'] = 'Changed Polish lesson';
    $mixed = $mixed_service->save_translation_drafts( 9, 'pl', $mixed_units, 8, 'en', 'manual' );
    localization_noop_assert( ! is_wp_error( $mixed ) && 1 === $mixed['updated'] && 1 === $mixed['unchanged'], 'mixed batch counts are incorrect' );
    localization_noop_assert( 2 === count( $mixed['localizations'] ), 'mixed batch omitted an unchanged requested unit' );
    localization_noop_assert( 'published' === $mixed_db->localizations[51]['workflow_status'] && 6 === $mixed_db->localizations[51]['revision'] && 13 === $mixed_db->localizations[51]['reviewer_user_id'], 'mixed batch changed metadata on the unchanged unit' );
    localization_noop_assert( 'draft' === $mixed_db->localizations[52]['workflow_status'] && 5 === $mixed_db->localizations[52]['revision'] && 0 === $mixed_db->localizations[52]['reviewer_user_id'], 'mixed batch did not demote only the changed unit' );
    localization_noop_assert( 9 === $mixed['content_revision'] && 9 === $mixed_db->courses[9]['content_revision'] && 1 === $mixed_db->touch_calls && 1 === $mixed_db->completion_updates, 'mixed batch did not touch/recalculate exactly once' );
    localization_noop_assert( 1 === $mixed_db->start_calls && 1 === $mixed_db->commit_calls && 0 === $mixed_db->rollback_calls, 'changed batch did not use one successful transaction' );
    localization_noop_assert( 1 === count( localization_noop_db_hooks( $mixed_db ) ) && false === localization_noop_db_hooks( $mixed_db )[0]['transaction_open'], 'changed batch did not notify once after commit' );

    // A later source guard or database failure rolls back earlier changed rows.
    $guard_rollback_db = $make_batch_db();
    $GLOBALS['wpdb'] = $guard_rollback_db;
    $guard_rollback_service = new IARF_LMS_Localization_Service();
    $bad_guard_units = $mixed_units;
    $bad_guard_units[0]['title'] = 'Changed Polish course';
    $bad_guard_units[1]['source_hash'] = str_repeat( 'b', 64 );
    $later_guard_failure = $guard_rollback_service->save_translation_drafts( 9, 'pl', $bad_guard_units, 8, 'en', 'manual' );
    localization_noop_assert( is_wp_error( $later_guard_failure ) && 'localization_source_changed' === $later_guard_failure->get_error_code(), 'later batch source guard returned the wrong failure' );
    localization_noop_assert( 'published' === $guard_rollback_db->localizations[51]['workflow_status'] && 'Polish course' === $guard_rollback_db->localizations[51]['title'] && 8 === $guard_rollback_db->courses[9]['content_revision'], 'later guard failure did not roll back earlier batch writes' );
    localization_noop_assert( 1 === $guard_rollback_db->localization_update_calls && 1 === $guard_rollback_db->rollback_calls && [] === localization_noop_db_hooks( $guard_rollback_db ), 'later guard did not fail after a changed first unit and roll back it' );

    $db_rollback_db = $make_batch_db();
    $db_rollback_db->fail_localization_id = 52;
    $GLOBALS['wpdb'] = $db_rollback_db;
    $db_rollback_service = new IARF_LMS_Localization_Service();
    $db_failure_units = $mixed_units;
    $db_failure_units[0]['title'] = 'Changed Polish course';
    $later_db_failure = $db_rollback_service->save_translation_drafts( 9, 'pl', $db_failure_units, 8, 'en', 'manual' );
    localization_noop_assert( is_wp_error( $later_db_failure ) && 'localization_batch_save_failed' === $later_db_failure->get_error_code(), 'later batch database failure returned the wrong error' );
    localization_noop_assert( 'published' === $db_rollback_db->localizations[51]['workflow_status'] && 'Polish course' === $db_rollback_db->localizations[51]['title'] && 8 === $db_rollback_db->courses[9]['content_revision'], 'later database failure did not roll back earlier batch writes' );
    localization_noop_assert( 2 === $db_rollback_db->localization_update_calls && 1 === $db_rollback_db->rollback_calls && [] === localization_noop_db_hooks( $db_rollback_db ), 'later database failure did not follow a changed first unit and roll it back' );
}

function localization_noop_failure_case( string $method, string $fault, string $expected_code, bool $changed = true ): Closure {
    return static function () use ( $method, $fault, $expected_code, $changed ): void {
        $options = [ 'changed' => $changed ];
        if ( ! $changed ) $options += [ 'first_status' => 'approved', 'second_status' => 'approved' ];
        [ $db, $invoke ] = localization_noop_context( $method, $options );
        $db->{'fail_' . $fault} = true;
        $before = localization_noop_db_state( $db );
        $result = $invoke();
        localization_noop_assert( is_wp_error( $result ), $fault . ' failure was not returned for ' . $method );
        localization_noop_assert( $expected_code === $result->get_error_code(), $fault . ' failure returned the wrong error for ' . $method );
        localization_noop_assert( 500 === ( $result->get_error_data()['status'] ?? null ), $fault . ' failure did not retain its 500 response for ' . $method );
        localization_noop_assert( $before === localization_noop_db_state( $db ), $fault . ' failure changed committed DB state for ' . $method );
        localization_noop_assert( 1 === $db->start_calls && ( 'start' === $fault ? 0 : 1 ) === $db->lock_reads, $fault . ' failure did not preserve transaction start/lock ordering for ' . $method );
        localization_noop_assert( ( 'start' === $fault ? 0 : 1 ) === $db->rollback_calls, $fault . ' failure used the wrong rollback count for ' . $method );
        localization_noop_assert( ( 'commit' === $fault ? 1 : 0 ) === $db->commit_calls, $fault . ' failure used the wrong commit count for ' . $method );
        $revision_attempts = $changed && in_array( $fault, [ 'revision', 'completion', 'commit' ], true ) ? 1 : 0;
        $completion_attempts = $changed && in_array( $fault, [ 'completion', 'commit' ], true ) ? 1 : 0;
        localization_noop_assert( $revision_attempts === $db->touch_calls, $fault . ' failure attempted the wrong revision write count for ' . $method );
        localization_noop_assert( $completion_attempts === $db->completion_updates, $fault . ' failure attempted the wrong completion write count for ' . $method );
        localization_noop_assert( [] === localization_noop_db_hooks( $db ), $fault . ' failure fired a revision hook for ' . $method );
    };
}

function localization_noop_assert_one_postcommit_hook( IARF_LMS_Localization_Noop_Test_DB $db, int $revision ): void {
    $hooks = localization_noop_db_hooks( $db );
    localization_noop_assert( 1 === count( $hooks ), 'expected exactly one revision hook after commit' );
    localization_noop_assert( [ 'iarf_lms_course_revision_advanced', 9, $revision ] === $hooks[0]['args'], 'revision hook arguments were incorrect' );
    localization_noop_assert( false === $hooks[0]['transaction_open'] && $revision === $hooks[0]['course_revision'], 'revision hook ran before commit or saw the wrong revision' );
    localization_noop_assert( $db->localizations === $hooks[0]['localizations'] && localization_noop_db_state( $db ) === $hooks[0]['db_state'], 'revision hook did not observe committed DB state' );
}

$test_cases = [];
$test_cases['mark_stale_batches_source_reads'] = static function (): void {
	[ $db, $service ]     = localization_noop_staleness_context();
	$before_localizations = $db->localizations;
	$before_track         = $db->media_tracks[61];
	$result               = $service->mark_stale_translations( 9 );
	localization_noop_assert( 0 === $result, 'healthy source hashes were incorrectly marked stale' );
	localization_noop_assert( $before_localizations === $db->localizations && $before_track === $db->media_tracks[61], 'matching localization or retained track was changed' );
	localization_noop_assert( array( 'localizations', 'media_tracks' ) === $db->candidate_reads, 'both stale-candidate sets were not read exactly once' );
	localization_noop_assert( array( 'courses', 'syllabus', 'attachments', 'media_tracks', 'media_sources', 'versions' ) === array_slice( $db->source_reads, 0, 6 ), 'staleness comparison did not use one fixed six-query filtered source read with canonical tracks' );
	localization_noop_assert( 12 === count( $db->source_reads ), 'source queries scaled with candidate entities instead of one comparison read plus one existing completion read' );
	localization_noop_assert( 3 === $db->localization_update_calls && 0 === $db->media_track_update_calls && 1 === $db->completion_updates, 'healthy stale check performed unexpected writes or completion recalculation' );

	[ $empty_db, $empty_service ] = localization_noop_staleness_context();
	$empty_db->localizations      = array();
	$empty_db->media_tracks       = array();
	$empty_db->source_reads       = array();
	$empty_db->candidate_reads    = array();
	$empty                        = $empty_service->mark_stale_translations( 9 );
	localization_noop_assert( 0 === $empty && array() === $empty_db->source_reads, 'empty candidate sets unnecessarily read the source graph' );
	localization_noop_assert( array( 'localizations', 'media_tracks' ) === $empty_db->candidate_reads && 0 === $empty_db->localization_update_calls && 0 === $empty_db->media_track_update_calls, 'empty stale check did not stop after its two candidate reads' );
};

$test_cases['mark_stale_detects_changes_and_removed_sources'] = static function (): void {
	[ $text_db, $text_service ]          = localization_noop_staleness_context();
	$text_db->syllabus[2]['description'] = 'Updated source lesson';
	$text_stale                          = $text_service->mark_stale_translations( 9 );
	localization_noop_assert( 1 === $text_stale && 1 === $text_db->localizations[52]['is_stale'], 'changed source text did not stale its localization' );
	localization_noop_assert( 'ready' === $text_db->media_tracks[61]['readiness_status'] && 0 === $text_db->media_track_update_calls, 'unrelated translated document was demoted after a text-only change' );

	[ $material_db, $material_service ]       = localization_noop_staleness_context();
	$material_db->versions[11]['source_hash'] = 'updated-source-version-hash';
	$material_stale                           = $material_service->mark_stale_translations( 9 );
	localization_noop_assert( 1 === $material_stale && 1 === $material_db->localizations[53]['is_stale'], 'changed material identity did not stale its localization' );
	localization_noop_assert( 'draft' === $material_db->media_tracks[61]['readiness_status'] && 0 === $material_db->media_tracks[61]['is_default'] && 1 === $material_db->media_track_update_calls, 'changed material identity did not demote its retained translated document' );

	[ $removed_db, $removed_service ] = localization_noop_staleness_context();
	unset( $removed_db->syllabus[2] );
	$removed_stale = $removed_service->mark_stale_translations( 9 );
	localization_noop_assert( 1 === $removed_stale && 1 === $removed_db->localizations[52]['is_stale'], 'cleanly removed source entity was not treated as stale' );
};

$test_cases['mark_stale_read_failures_do_not_write'] = static function (): void {
	foreach ( array( 'localizations', 'media_tracks' ) as $candidate ) {
		foreach ( array( 'sql_error', 'false', 'null', 'malformed', 'throw' ) as $fault ) {
			[ $db, $service ]              = localization_noop_staleness_context();
			$db->read_faults[ $candidate ] = $fault;
			$before                        = array( $db->localizations, $db->media_tracks, $db->course_languages );
			localization_noop_assert_source_unavailable( $service->mark_stale_translations( 9 ), $candidate . '/' . $fault );
			localization_noop_assert( array( $db->localizations, $db->media_tracks, $db->course_languages ) === $before, $candidate . '/' . $fault . ' changed business state' );
			localization_noop_assert( 0 === $db->localization_update_calls && 0 === $db->media_track_update_calls && 0 === $db->completion_updates, $candidate . '/' . $fault . ' attempted a business write before candidate reads completed' );
		}
	}
	foreach ( array( 'courses', 'syllabus', 'attachments', 'source_media_tracks', 'media_sources', 'versions' ) as $source ) {
		[ $db, $service ]           = localization_noop_staleness_context();
		$db->read_faults[ $source ] = 'sql_error';
		$before                     = array( $db->localizations, $db->media_tracks, $db->course_languages );
		localization_noop_assert_source_unavailable( $service->mark_stale_translations( 9 ), 'source/' . $source );
		localization_noop_assert( array( $db->localizations, $db->media_tracks, $db->course_languages ) === $before, 'source/' . $source . ' failure changed business state' );
		localization_noop_assert( array( 'localizations', 'media_tracks' ) === $db->candidate_reads && 0 === $db->localization_update_calls && 0 === $db->media_track_update_calls && 0 === $db->completion_updates, 'source/' . $source . ' failure did not stop before all writes' );
	}
	[ $db, $service ]                   = localization_noop_staleness_context();
	$db->localizations[52]['entity_id'] = '9223372036854775808';
	$before                             = array( $db->localizations, $db->media_tracks, $db->course_languages );
	localization_noop_assert_source_unavailable( $service->mark_stale_translations( 9 ), 'overflow candidate entity ID' );
	localization_noop_assert( array( $db->localizations, $db->media_tracks, $db->course_languages ) === $before, 'overflow candidate entity ID changed business state' );
	localization_noop_assert( array( 'localizations' ) === $db->candidate_reads && 0 === $db->localization_update_calls && 0 === $db->media_track_update_calls && 0 === $db->completion_updates, 'overflow candidate entity ID was not rejected before writes or the second candidate read' );
};

$test_cases['source_read_failure_rolls_back_localization_batch'] = static function (): void {
	[ $db, $invoke ]             = localization_noop_context( 'save_translation_drafts', array( 'changed' => true ) );
	$db->read_faults['syllabus'] = 'sql_error';
	$before                      = localization_noop_db_state( $db );
	localization_noop_assert_source_unavailable( $invoke(), 'transactional localization batch source read' );
	localization_noop_assert( localization_noop_db_state( $db ) === $before, 'failed batch source read changed persisted localization state' );
	localization_noop_assert( 1 === $db->start_calls && 1 === $db->lock_reads && 1 === $db->rollback_calls && 0 === $db->commit_calls, 'batch source failure did not use its existing transaction rollback path' );
	localization_noop_assert( 0 === $db->localization_update_calls && 0 === $db->touch_calls && array() === localization_noop_db_hooks( $db ), 'batch source failure attempted a localization/revision write or hook' );
};
$error_codes = [
    'save_localization' => 'localization_save_failed',
    'save_translation_drafts' => 'localization_batch_save_failed',
    'transition_localization' => 'localization_transition_failed',
    'transition_translation_batch' => 'localization_batch_transition_failed',
];
foreach ( $error_codes as $method => $error_code ) {
    $test_cases['start_' . $method] = localization_noop_failure_case( $method, 'start', $error_code );
    $test_cases['commit_' . $method] = localization_noop_failure_case( $method, 'commit', $error_code );
    $test_cases['completion_' . $method] = localization_noop_failure_case( $method, 'completion', 'localization_completion_update_failed' );
    $test_cases['revision_' . $method] = localization_noop_failure_case( $method, 'revision', 'course_revision_failed' );
}
$test_cases['commit_noop_localization'] = localization_noop_failure_case( 'save_localization', 'commit', 'localization_save_failed', false );
$test_cases['commit_noop_translation_batch'] = localization_noop_failure_case( 'save_translation_drafts', 'commit', 'localization_batch_save_failed', false );

$test_cases['approval_single'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'notes' => 'Single <b>review</b> note' ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 'approved' === $db->localizations[51]['workflow_status'], 'single approval did not complete' );
    localization_noop_assert( 77 === $db->localizations[51]['reviewer_user_id'] && '2026-10-03 12:34:56' === $db->localizations[51]['reviewed_at'], 'single approval reviewer or timestamp was incorrect' );
    localization_noop_assert( 'Single review note' === $db->localizations[51]['review_notes'], 'single approval notes were not sanitized' );
    localization_noop_assert( 50 === $db->course_languages['9:pl']['completion_percent'] && 'in_review' === $db->course_languages['9:pl']['workflow_status'], 'single approval did not recalculate completion from current unit states' );
    localization_noop_assert( 1 === $db->start_calls && 1 === $db->commit_calls && 0 === $db->rollback_calls && 1 === $db->completion_updates, 'single approval transaction/completion counts were incorrect' );
    localization_noop_assert_one_postcommit_hook( $db, 9 );
};
$test_cases['approval_batch'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch', [ 'notes' => 'Batch fallback', 'unit_notes' => [ 0 => 'Unit <i>note</i>' ] ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 2 === $result['updated'], 'batch approval did not transition both units' );
    foreach ( [ 51, 52 ] as $id ) localization_noop_assert( 'approved' === $db->localizations[$id]['workflow_status'] && 77 === $db->localizations[$id]['reviewer_user_id'] && '2026-10-03 12:34:56' === $db->localizations[$id]['reviewed_at'], 'batch approval metadata was incorrect for localization ' . $id );
    localization_noop_assert( 'Unit note' === $db->localizations[51]['review_notes'] && 'Batch fallback' === $db->localizations[52]['review_notes'], 'batch approval did not use per-unit notes with the overall fallback' );
    localization_noop_assert( 100 === $db->course_languages['9:pl']['completion_percent'] && 'approved' === $db->course_languages['9:pl']['workflow_status'], 'batch approval did not recalculate completed language state' );
    localization_noop_assert( 1 === $db->start_calls && 1 === $db->commit_calls && 0 === $db->rollback_calls && 1 === $db->completion_updates, 'batch approval transaction/completion counts were incorrect' );
    localization_noop_assert_one_postcommit_hook( $db, 9 );
};
$test_cases['agent_provenance_and_approval'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'save_localization', [ 'changed' => true ] );
    $db->reviewed_via_column = true;
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    test_set_person( false );
    $GLOBALS['test_staff'] = [ 77 => true ];
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ), 'an agent save by staff was refused' );
    localization_noop_assert( 'mcp' === $db->localizations[51]['provenance'], 'a non-person save was not forced to mcp provenance' );
    localization_noop_assert( array_key_exists( 'reviewed_via', $db->localizations[51] ) && null === $db->localizations[51]['reviewed_via'], 'a draft save did not clear reviewed_via' );

    [ $db2, $approve ] = localization_noop_context( 'transition_localization', [ 'target' => 'approved' ] );
    $db2->reviewed_via_column = true;
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    test_set_person( false );
    $GLOBALS['test_staff'] = [ 77 => true ];
    $approved = $approve();
    localization_noop_assert( ! is_wp_error( $approved ), 'an agent approval by staff was refused' );
    localization_noop_assert( 'approved' === $db2->localizations[51]['workflow_status'] && 77 === $db2->localizations[51]['reviewer_user_id'], 'the agent approval did not land' );
    localization_noop_assert( 'agent' === $db2->localizations[51]['reviewed_via'], 'an agent approval was not recorded as an agent approval' );

    [ $db3, $submit ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'draft', 'target' => 'in_review' ] );
    test_set_person( false );
    $GLOBALS['test_staff'] = [ 77 => true ];
    $submitted = $submit();
    localization_noop_assert( ! is_wp_error( $submitted ) && 'in_review' === $db3->localizations[51]['workflow_status'], 'an agent review request by staff was refused' );
};

$test_cases['person_approval_records_person'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'target' => 'approved' ] );
    $db->reviewed_via_column = true;
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ), 'a person approval was refused' );
    localization_noop_assert( 'person' === $db->localizations[51]['reviewed_via'], 'a person approval was not recorded as a person approval' );
};

$test_cases['manager_without_translator_row_moves_workflow'] = static function (): void {
    [ $db, $save ] = localization_noop_context( 'save_localization', [ 'changed' => true ] );
    $saved = $save();
    localization_noop_assert( ! is_wp_error( $saved ) && 'draft' === $db->localizations[51]['workflow_status'], 'a manager with no translator row could not save a draft' );
    [ $db2, $submit ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'draft', 'target' => 'in_review' ] );
    $submitted = $submit();
    localization_noop_assert( ! is_wp_error( $submitted ) && 'in_review' === $db2->localizations[51]['workflow_status'], 'a manager with no translator row could not request review' );
    [ $db3, $approve ] = localization_noop_context( 'transition_localization', [ 'target' => 'approved' ] );
    $approved = $approve();
    localization_noop_assert( ! is_wp_error( $approved ) && 'approved' === $db3->localizations[51]['workflow_status'], 'a manager with no translator row could not approve' );
};

$test_cases['mcp_translation_actions_map_to_workflow_routes'] = static function (): void {
    $save = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_translations', [
        'action' => 'save_drafts', 'course_id' => 9, 'language' => 'pl',
        'body' => [ 'units' => [], 'expected_revision' => 8, 'provenance' => 'manual' ],
    ] );
    localization_noop_assert( ! is_wp_error( $save ) && 'PATCH' === $save['method'] && str_ends_with( $save['arguments']['path'], '/translation-workspace/pl/drafts' ), 'save_drafts does not map to the draft route the workflow test drives' );
    $transition = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_translations', [
        'action' => 'transition_batch', 'course_id' => 9, 'language' => 'pl',
        'body' => [ 'units' => [], 'status' => 'approved', 'expected_revision' => 8 ],
    ] );
    localization_noop_assert( ! is_wp_error( $transition ) && 'POST' === $transition['method'] && str_ends_with( $transition['arguments']['path'], '/translation-workspace/pl/transition' ), 'transition_batch does not map to the transition route' );
    $unit = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_translations', [
        'action' => 'transition_unit', 'course_id' => 9, 'language' => 'pl', 'entity_type' => 'course', 'entity_id' => 9,
        'body' => [ 'status' => 'approved' ],
    ] );
    localization_noop_assert( ! is_wp_error( $unit ) && 'POST' === $unit['method'] && str_ends_with( $unit['arguments']['path'], '/localizations/course/9/pl/transition' ), 'transition_unit does not map to the single transition route' );
};

// The workflow steps the MCP translation actions map to (save, transition),
// plus the promotion publication performs; a publication request itself runs
// through the courses tool, not the translations one.
$test_cases['agent_workflow_steps_and_promotion'] = static function (): void {
    [ $db, $approve ] = localization_noop_context( 'transition_localization', [ 'target' => 'approved' ] );
    $db->reviewed_via_column = true;
    IARF_LMS_DB_Installer::reset_translation_access_cache();
    test_set_person( false );
    $GLOBALS['test_staff'] = [ 77 => true ];
    $approved = $approve();
    localization_noop_assert( ! is_wp_error( $approved ) && 'agent' === $db->localizations[51]['reviewed_via'], 'the agent approval did not land before publication' );
    $row = $db->localizations[51];
    $snapshot = [
        'localizations' => [ array_merge( $row, [ 'language' => 'pl' ] ) ],
        'languages' => [ [ 'language' => 'pl' ] ],
    ];
    $method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'publish_snapshot_workflow' );
    $method->setAccessible( true );
    $published = $method->invoke( new IARF_LMS_Publication_Service(), 9, $snapshot );
    localization_noop_assert( true === $published, 'publication of the agent-approved row failed' );
    localization_noop_assert( 'published' === $db->localizations[51]['workflow_status'] && ! empty( $db->localizations[51]['published_at'] ), 'the approved row was not promoted to published' );
    localization_noop_assert( 'published' === $db->course_languages['9:pl']['workflow_status'], 'the language target was not promoted to published' );
    localization_noop_assert( 'agent' === $db->localizations[51]['reviewed_via'], 'publication rewrote how the approval came about' );
};

$test_cases['review_submission_single'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'draft', 'target' => 'in_review', 'notes' => 'Ready for review' ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 'in_review' === $db->localizations[51]['workflow_status'] && 'Ready for review' === $db->localizations[51]['review_notes'], 'single review submission failed' );
    localization_noop_assert( 1 === $db->commit_calls && 1 === $db->completion_updates, 'single review submission did not commit/recalculate once' );
    localization_noop_assert_one_postcommit_hook( $db, 9 );
};
$test_cases['review_submission_batch'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch', [ 'first_status' => 'draft', 'second_status' => 'draft', 'target' => 'in_review', 'notes' => 'Ready for review' ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 2 === $result['updated'] && 'in_review' === $db->localizations[51]['workflow_status'] && 'in_review' === $db->localizations[52]['workflow_status'], 'batch review submission failed' );
    localization_noop_assert( 1 === $db->commit_calls && 1 === $db->completion_updates, 'batch review submission did not commit/recalculate once' );
    localization_noop_assert_one_postcommit_hook( $db, 9 );
};

$test_cases['transition_without_notes_keeps_the_stored_note'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'draft', 'target' => 'in_review' ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 'in_review' === $db->localizations[51]['workflow_status'], 'a submission without notes failed' );
    localization_noop_assert( 'Reviewed translation' === $db->localizations[51]['review_notes'], 'a single submission without notes erased the stored review note' );
    [ $batch_db, $batch ] = localization_noop_context( 'transition_translation_batch', [ 'first_status' => 'draft', 'second_status' => 'draft', 'target' => 'in_review' ] );
    $batch_result = $batch();
    localization_noop_assert( ! is_wp_error( $batch_result ) && 'in_review' === $batch_db->localizations[51]['workflow_status'], 'a batch submission without notes failed' );
    localization_noop_assert( 'Reviewed translation' === $batch_db->localizations[51]['review_notes'], 'a batch submission without notes erased the stored review note' );
};

$test_cases['send_back_to_draft'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'in_review', 'target' => 'draft', 'notes' => 'Please recheck the dates.' ] );
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ) && 'draft' === $db->localizations[51]['workflow_status'], 'sending an in-review translation back to draft failed' );
    localization_noop_assert( 'Please recheck the dates.' === $db->localizations[51]['review_notes'], 'the send-back note was not stored as the review note' );
    localization_noop_assert( null === $db->localizations[51]['published_at'], 'send-back retained a publication time' );
    localization_noop_assert( 1 === $db->commit_calls && 1 === $db->completion_updates, 'send-back did not commit/recalculate once' );
};

$test_cases['completion_counts_texts_and_headings'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $lesson_hash = localization_noop_source_hash( 'en', 'Source lesson', 'Lesson description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [
        // Neither localization is complete: one in review, one draft.
        61 => localization_noop_row( 61, 'course', 9, 'Polish course', 'Polish description', 'in_review', $course_hash, 2 ),
        62 => localization_noop_row( 62, 'syllabus', 2, 'Polish lesson', 'Lesson description', 'draft', $lesson_hash, 2 ),
    ];
    $db->pages = [
        11 => [ 'id' => 11, 'course_id' => 9, 'title' => 'A text', 'body' => '<p>Body</p>', 'body_hash' => str_repeat( '1', 64 ) ],
        12 => [ 'id' => 12, 'course_id' => 9, 'title' => 'Another text', 'body' => '<p>More</p>', 'body_hash' => str_repeat( '2', 64 ) ],
        13 => [ 'id' => 13, 'course_id' => 9, 'title' => '', 'body' => '<p></p>', 'body_hash' => str_repeat( '3', 64 ) ],
    ];
    $db->page_translations = [
        // Ready but stale against page 11: never complete.
        '11:pl' => [ 'status' => 'ready', 'source_body_hash' => str_repeat( '9', 64 ) ],
        '12:pl' => [ 'status' => 'draft', 'source_body_hash' => str_repeat( '2', 64 ) ],
        '13:pl' => [ 'status' => 'ready', 'source_body_hash' => str_repeat( '3', 64 ) ],
    ];
    $db->sections = [
        21 => [ 'id' => 21, 'course_id' => 9, 'title' => 'First section', 'description' => '' ],
        22 => [ 'id' => 22, 'course_id' => 9, 'title' => 'Second section', 'description' => 'Words' ],
        23 => [ 'id' => 23, 'course_id' => 9, 'title' => '', 'description' => '' ],
    ];
    $db->section_translations = [
        '21:pl' => [ 'status' => 'ready' ],
        '22:pl' => [ 'status' => 'draft' ],
    ];
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['test_options'] = [];
    $workflow = new IARF_LMS_Localization_Workflow( new IARF_LMS_Language_Registry(), new IARF_LMS_Translation_Source_Reader(), new IARF_LMS_Course_Revision_Store() );

    // With course structure off, only the two localizations count: 0 of 2.
    localization_noop_assert( true === $workflow->recalculate_completion( 9, 'pl' ), 'completion recalculation failed with structure off' );
    localization_noop_assert( 0 === $db->course_languages['9:pl']['completion_percent'], 'structure-off completion counted texts or headings' );

    // Structure on: 6 countable units (2 localizations, 2 texts, 2 headings;
    // empty sources skipped), 1 complete (the ready heading) -> floored 16%.
    $GLOBALS['test_options'] = [ 'iarf_lms_course_structure_enabled' => '1' ];
    $db->structure_tables = true;
    IARF_LMS_Course_Structure_Schema::reset_cache();
    localization_noop_assert( true === $workflow->recalculate_completion( 9, 'pl' ), 'completion recalculation failed with structure on' );
    localization_noop_assert( 16 === $db->course_languages['9:pl']['completion_percent'], 'extended completion did not count texts and headings the same way (expected floored 1 of 6)' );
    localization_noop_assert( 'in_review' === $db->course_languages['9:pl']['workflow_status'], 'extended completion changed the workflow status derivation' );

    $GLOBALS['test_options'] = [];
    $db->structure_tables = false;
    IARF_LMS_Course_Structure_Schema::reset_cache();
};

$test_cases['workspace_actor_names_one_query'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [
        71 => array_merge( localization_noop_row( 71, 'course', 9, 'Polish course', 'Polish description', 'approved', $course_hash, 2 ), [ 'updated_at' => '2026-09-03 09:30:00', 'reviewed_via' => 'agent' ] ),
    ];
    $db->user_rows = [
        [ 'ID' => 12, 'display_name' => 'Translator Twelve' ],
        [ 'ID' => 13, 'display_name' => 'Reviewer Thirteen' ],
    ];
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_LMS_Localization_Service();
    $workspace = $service->get_translation_workspace( 9, 'pl', [], 77 );
    localization_noop_assert( is_array( $workspace ) && 2 === count( $workspace['units'] ?? [] ), 'workspace read failed for the actor-names case' );
    $course_unit = null;
    foreach ( $workspace['units'] as $unit ) {
        if ( 'course' === $unit['entity_type'] ) $course_unit = $unit;
    }
    localization_noop_assert( null !== $course_unit, 'workspace did not list the course unit' );
    localization_noop_assert( 'Translator Twelve' === $course_unit['target']['translator_name'] && 'Reviewer Thirteen' === $course_unit['target']['reviewer_name'], 'workspace unit did not carry actor names' );
    localization_noop_assert( 'agent' === $course_unit['target']['reviewed_via'] && '2026-09-03 09:30:00' === $course_unit['target']['updated_at'] && '2026-09-01 10:00:00' === $course_unit['target']['reviewed_at'] && '2026-09-02 10:00:00' === $course_unit['target']['published_at'], 'workspace unit did not carry review timestamps and reviewed_via' );
    localization_noop_assert( 1 === $db->users_queries, 'actor names were not resolved in one query for the page' );
};

$test_cases['note_only_keeps_agent_row'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [ 33 => array_merge( localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'in_review', $course_hash ), [ 'provenance' => 'mcp', 'published_at' => null ] ) ];
    $GLOBALS['wpdb'] = $db;
    test_set_person( true );
    $service = new IARF_LMS_Localization_Service();
    // The workspace always claims manual provenance; a note must not relabel
    // an agent's row, demote it, or make the note-writer its translator.
    $result = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 5, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description', 'provenance' => 'manual', 'review_notes' => 'Note only' ] );
    localization_noop_assert( ! is_wp_error( $result ), 'note on an mcp in-review row failed' );
    $row = $db->localizations[33];
    localization_noop_assert( 'in_review' === $row['workflow_status'] && 'mcp' === $row['provenance'] && 12 === $row['translator_user_id'] && 13 === $row['reviewer_user_id'] && 'Note only' === $row['review_notes'] && $course_hash === $row['source_hash'], 'note-only save rewrote an agent row' );
    localization_noop_assert( 5 === $db->courses[9]['content_revision'] && 0 === $db->touch_calls && 0 === $db->completion_updates, 'note-only save moved the course revision' );
};

$test_cases['agent_note_only_keeps_person_row'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [ 33 => localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'approved', $course_hash ) ];
    $GLOBALS['wpdb'] = $db;
    test_set_person( false );
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 5, 'source_hash' => $course_hash, 'review_notes' => 'Agent note' ] );
    test_set_person( true );
    localization_noop_assert( ! is_wp_error( $result ), 'agent note on a manual approved row failed' );
    $row = $db->localizations[33];
    localization_noop_assert( 'approved' === $row['workflow_status'] && 'manual' === $row['provenance'] && 13 === $row['reviewer_user_id'] && 'Agent note' === $row['review_notes'], 'agent note-only save demoted or relabelled a person row' );
    localization_noop_assert( 5 === $db->courses[9]['content_revision'] && 0 === $db->touch_calls, 'agent note-only save moved the course revision' );
};

$test_cases['note_only_keeps_stale_row_stale'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $old_hash = str_repeat( 'b', 64 );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [ 33 => array_merge( localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'approved', $old_hash ), [ 'is_stale' => 1 ] ) ];
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 5, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description', 'provenance' => 'manual', 'review_notes' => 'Source changed, needs a look' ] );
    localization_noop_assert( ! is_wp_error( $result ), 'note on a stale row failed' );
    $row = $db->localizations[33];
    localization_noop_assert( 'approved' === $row['workflow_status'] && 1 === (int) $row['is_stale'] && $old_hash === $row['source_hash'] && 'Source changed, needs a look' === $row['review_notes'], 'note-only save cleared staleness or rewrote the source hash' );
    $approve = $service->transition_localization( 9, 'course', 9, 'pl', 'approved', 5, 'ok', $course_hash );
    localization_noop_assert( is_wp_error( $approve ), 'stale row became approvable after a note-only save' );
};

$test_cases['still_correct_clears_stale_and_keeps_step'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $old_hash = str_repeat( 'b', 64 );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [ 33 => array_merge( localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'in_review', $old_hash ), [ 'is_stale' => 1, 'published_at' => null ] ) ];
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 5, 'source_hash' => $course_hash, 'still_correct' => true, 'provenance' => 'manual' ] );
    localization_noop_assert( ! is_wp_error( $result ) && empty( $result['unchanged'] ), 'still correct on a stale row failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
    $row = $db->localizations[33];
    localization_noop_assert( 0 === (int) $row['is_stale'] && $course_hash === $row['source_hash'], 'still correct did not clear the stale mark or store the current source hash' );
    localization_noop_assert( 'in_review' === $row['workflow_status'] && 'Polish course' === $row['title'] && 'Polish description' === $row['description'], 'still correct demoted the row or changed its text' );
    localization_noop_assert( 6 === $result['content_revision'] && 6 === $db->courses[9]['content_revision'], 'still correct did not advance the course revision like a save' );
    $again = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 6, 'source_hash' => $course_hash, 'still_correct' => true, 'provenance' => 'manual' ] );
    localization_noop_assert( ! is_wp_error( $again ) && true === ( $again['unchanged'] ?? false ), 'a current row confirmed again is a no-op' );
    $stale_hash = str_repeat( 'c', 64 );
    $refused = $service->save_localization( 9, 'course', 9, 'pl', [ 'expected_revision' => 6, 'source_hash' => $stale_hash, 'still_correct' => true, 'provenance' => 'manual' ] );
    localization_noop_assert( is_wp_error( $refused ) && 'localization_source_changed' === $refused->get_error_code(), 'still correct against an older source was not refused' );
};

$test_cases['batch_note_only_keeps_row_and_legacy_null'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 8 );
    $db->reviewed_via_column = true;
    $db->localizations = [ 51 => array_merge( localization_noop_row( 51, 'course', 9, 'Polish course', 'Polish description', 'approved', $course_hash ), [ 'provenance' => 'mcp' ] ) ];
    $GLOBALS['wpdb'] = $db;
    test_set_person( true );
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_translation_drafts( 9, 'pl', [ [ 'entity_type' => 'course', 'entity_id' => 9, 'source_hash' => $course_hash, 'title' => 'Polish course', 'description' => 'Polish description', 'review_notes' => 'batch note' ] ], 8, 'en', 'manual' );
    localization_noop_assert( ! is_wp_error( $result ), 'batch note-only save failed' );
    $row = $db->localizations[51];
    localization_noop_assert( 'approved' === $row['workflow_status'] && 'mcp' === $row['provenance'] && null === $row['reviewed_via'] && 'batch note' === $row['review_notes'], 'batch note-only save rewrote the row or persisted a derived reviewed_via' );
    localization_noop_assert( 1 === ( $result['updated'] ?? null ) && 8 === $result['content_revision'] && 0 === $db->touch_calls, 'batch note-only save moved the course revision' );
};

$test_cases['send_back_stale_item'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $old_hash = str_repeat( 'b', 64 );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    $db->localizations = [ 33 => array_merge( localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'in_review', $old_hash ), [ 'is_stale' => 1, 'published_at' => null ] ) ];
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_LMS_Localization_Service();
    $approve = $service->transition_localization( 9, 'course', 9, 'pl', 'approved', 5, 'ok', $course_hash );
    localization_noop_assert( is_wp_error( $approve ) && 'localization_source_changed' === $approve->get_error_code(), 'approving a stale item stopped being refused' );
    $result = $service->transition_localization( 9, 'course', 9, 'pl', 'draft', 5, 'Source changed, please update', $course_hash );
    localization_noop_assert( ! is_wp_error( $result ) && 'draft' === $db->localizations[33]['workflow_status'] && 'Source changed, please update' === $db->localizations[33]['review_notes'], 'sending back a stale in-review item failed' );
};

$test_cases['reviewed_at_read_as_gmt'] = static function (): void {
    $course_hash = localization_noop_source_hash( 'en', 'Source course', 'Source description' );
    $db = new IARF_LMS_Localization_Noop_Test_DB( 5 );
    // reviewed_at is stored site-local (Europe/Warsaw in September is UTC+2);
    // published_at is stored with UTC_TIMESTAMP() and must not be converted.
    $db->localizations = [ 33 => localization_noop_row( 33, 'course', 9, 'Polish course', 'Polish description', 'published', $course_hash ) ];
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['test_site_timezone'] = 'Europe/Warsaw';
    $service = new IARF_LMS_Localization_Service();
    $rows = $service->get_localizations( 9, [ 'language' => 'pl' ], true );
    $GLOBALS['test_site_timezone'] = 'UTC';
    localization_noop_assert( 1 === count( $rows ), 'reviewed_at read fixture failed' );
    localization_noop_assert( '2026-09-01 08:00:00' === $rows[0]['reviewed_at'], 'site-local reviewed_at was not converted to GMT at read' );
    localization_noop_assert( '2026-09-02 10:00:00' === $rows[0]['published_at'], 'already-UTC published_at was converted again' );
};

$test_cases['approval_time_is_read_as_the_moment_of_approval'] = static function (): void {
    foreach ( [ 'transition_localization', 'transition_translation_batch' ] as $method ) {
        $GLOBALS['test_site_timezone'] = 'Europe/Warsaw';
        [ $db, $invoke ] = localization_noop_context( $method );
        $result = $invoke();
        $rows   = array_column( ( new IARF_LMS_Localization_Service() )->get_localizations( 9, [ 'language' => 'pl' ], true ), 'reviewed_at', 'id' );
        $GLOBALS['test_site_timezone'] = 'UTC';
        localization_noop_assert( ! is_wp_error( $result ) && 'approved' === $db->localizations[51]['workflow_status'], $method . ' did not approve the translation' );
        // 12:34:56 on the site's clock in Warsaw, two hours ahead of UTC.
        localization_noop_assert( '2026-10-03 10:34:56' === ( $rows[51] ?? null ), $method . ' approval is shown at another time than it was given: ' . ( $rows[51] ?? 'none' ) );
    }
};

$test_cases['zero_affected_same_draft_transition'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'first_status' => 'draft', 'target' => 'draft' ] );
    $db->localizations[51]['review_notes'] = '';
    $db->localizations[51]['published_at'] = null;
    $before_row = $db->localizations[51];
    $result = $invoke();
    localization_noop_assert( ! is_wp_error( $result ), 'same-draft transition treated a zero-affected update as failure' );
    localization_noop_assert( 1 === $db->localization_update_calls, 'same-draft transition did not make one localization update attempt' );
    localization_noop_assert( $before_row === $db->localizations[51] && 9 === $db->courses[9]['content_revision'], 'same-draft zero-affected transition changed row data or failed to advance revision' );
    localization_noop_assert_one_postcommit_hook( $db, 9 );
};

foreach ( [ 'save_localization', 'transition_translation_batch' ] as $method ) {
    $test_cases['zero_transaction_' . $method] = static function () use ( $method ): void {
        [ $db, $invoke ] = localization_noop_context( $method, [ 'changed' => true ] );
        $db->transaction_result = 0;
        $result = $invoke();
        localization_noop_assert( ! is_wp_error( $result ) && 9 === $result['content_revision'], 'zero-result transaction failed for ' . $method );
        localization_noop_assert( 1 === $db->start_calls && 1 === $db->commit_calls && 0 === $db->rollback_calls, 'zero-result transaction boundaries changed for ' . $method );
        localization_noop_assert_one_postcommit_hook( $db, 9 );
    };
}

foreach ( [
    'later_transition_stale_hash' => [ 'second_hash' => str_repeat( 'b', 64 ) ],
    'later_transition_invalid_state' => [ 'second_status' => 'approved' ],
    'later_transition_database_failure' => [],
] as $case_name => $options ) {
    $test_cases[$case_name] = static function () use ( $case_name, $options ): void {
        [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch', $options );
        if ( 'later_transition_database_failure' === $case_name ) $db->fail_localization_id = 52;
        $before = localization_noop_db_state( $db );
        $result = $invoke();
        $expected_code = 'later_transition_stale_hash' === $case_name ? 'localization_source_changed' : ( 'later_transition_invalid_state' === $case_name ? 'invalid_workflow_transition' : 'localization_batch_transition_failed' );
        localization_noop_assert( is_wp_error( $result ) && $expected_code === $result->get_error_code(), $case_name . ' returned the wrong failure' );
        localization_noop_assert( $before === localization_noop_db_state( $db ) && 1 === $db->rollback_calls && 0 === $db->touch_calls, $case_name . ' did not restore the first unit and course state' );
        localization_noop_assert( ( 'later_transition_database_failure' === $case_name ? 2 : 1 ) === $db->localization_update_calls, $case_name . ' did not attempt the first unit update before the later failure' );
        localization_noop_assert( [] === localization_noop_db_hooks( $db ), $case_name . ' fired a revision hook' );
    };
}

$test_cases['publication_gate_single'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_localization', [ 'target' => 'published' ] );
    $result = $invoke();
    localization_noop_assert( is_wp_error( $result ) && 'publication_request_required' === $result->get_error_code() && 409 === $result->get_error_data()['status'], 'single publication attempt did not retain its publication gate' );
    localization_noop_assert( 0 === $db->start_calls && 0 === $db->lock_reads && [] === localization_noop_db_hooks( $db ), 'single publication gate entered a transaction or fired a hook' );
};
$test_cases['publication_gate_batch'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch', [ 'target' => 'published' ] );
    $result = $invoke();
    localization_noop_assert( is_wp_error( $result ) && 'invalid_workflow_status' === $result->get_error_code() && 400 === $result->get_error_data()['status'], 'batch publication attempt did not retain its status gate' );
    localization_noop_assert( 0 === $db->start_calls && 0 === $db->lock_reads && [] === localization_noop_db_hooks( $db ), 'batch publication gate entered a transaction or fired a hook' );
};

$test_cases['hook_throw_single_save'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'save_localization', [ 'changed' => true ] );
    $db->throw_on_hook = true;
    $thrown = false;
    try { $invoke(); } catch ( RuntimeException $error ) { $thrown = 'Test hook failure after commit.' === $error->getMessage(); }
    localization_noop_assert( $thrown, 'single save did not preserve the post-commit listener exception' );
    localization_noop_assert( 1 === $db->commit_calls && 0 === $db->rollback_calls && 9 === $db->courses[9]['content_revision'] && 'Changed Polish course' === $db->localizations[51]['title'], 'single save rolled back or lost committed writes after a listener exception' );
    localization_noop_assert( 1 === count( localization_noop_db_hooks( $db ) ) && false === localization_noop_db_hooks( $db )[0]['transaction_open'], 'single save retried the hook or fired it inside the transaction' );
};
$test_cases['hook_throw_batch_transition'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch' );
    $db->throw_on_hook = true;
    $thrown = false;
    try { $invoke(); } catch ( RuntimeException $error ) { $thrown = 'Test hook failure after commit.' === $error->getMessage(); }
    localization_noop_assert( $thrown, 'batch transition did not preserve the post-commit listener exception' );
    localization_noop_assert( 1 === $db->commit_calls && 0 === $db->rollback_calls && 9 === $db->courses[9]['content_revision'] && 'approved' === $db->localizations[51]['workflow_status'] && 'approved' === $db->localizations[52]['workflow_status'], 'batch transition rolled back or lost committed writes after a listener exception' );
    localization_noop_assert( 1 === count( localization_noop_db_hooks( $db ) ) && false === localization_noop_db_hooks( $db )[0]['transaction_open'], 'batch transition retried the hook or fired it inside the transaction' );
};

/* Write refusals through the real workflow and access services. The
 * policy now defers to the permission callbacks, so save_denied and
 * transition_denied are the only refusal for a non-manager writer. */
$test_cases['refusal_session_grant_other_session_drafts'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'save_translation_drafts', [ 'changed' => true ] );
    unset( $invoke );
    $db->course_languages['9:pl']['translator_user_id'] = 201;
    $db->course_languages['9:pl']['reviewer_user_id']   = 202;
    $GLOBALS['test_meta'][203]['iarf_translation_review_grants'] = json_encode( [ 'v' => 1, 'grants' => [ [
        'id' => 'g000000000021', 'language' => 'pl', 'role' => 'editor',
        'scope' => [ 'owner' => 'network', 'refs' => [ 'session.2' ] ],
        'expires_at' => null, 'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z',
        'granted_via' => 'person', 'assignment' => null, 'note' => '',
    ] ] ] );
    $GLOBALS['test_current_user'] = 203;
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $service = new IARF_LMS_Localization_Service();
    $units = [
        [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'source_hash' => $db->localizations[52]['source_hash'], 'title' => 'Changed Polish lesson' ],
        [ 'entity_type' => 'course', 'entity_id' => 9, 'source_hash' => $db->localizations[51]['source_hash'], 'title' => 'Changed Polish course' ],
    ];
    $before = localization_noop_db_state( $db );
    $result = $service->save_translation_drafts( 9, 'pl', $units, 8, 'en', 'manual' );
    localization_noop_assert( is_wp_error( $result ) && 'translation_access_denied' === $result->get_error_code() && 403 === $result->get_error_data()['status'], 'a session grant holder saving a mixed batch was not refused with translation_access_denied' );
    localization_noop_assert( $before === localization_noop_db_state( $db ) && 0 === $db->start_calls && [] === localization_noop_db_hooks( $db ), 'a refused mixed batch wrote a row, opened a transaction or fired a hook' );
    $GLOBALS['test_current_user'] = 77;
};
$test_cases['session_grant_own_session_drafts_allowed'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'save_translation_drafts', [ 'changed' => true ] );
    unset( $invoke );
    $db->course_languages['9:pl']['translator_user_id'] = 201;
    $db->course_languages['9:pl']['reviewer_user_id']   = 202;
    $GLOBALS['test_meta'][203]['iarf_translation_review_grants'] = json_encode( [ 'v' => 1, 'grants' => [ [
        'id' => 'g000000000021', 'language' => 'pl', 'role' => 'editor',
        'scope' => [ 'owner' => 'network', 'refs' => [ 'session.2' ] ],
        'expires_at' => null, 'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z',
        'granted_via' => 'person', 'assignment' => null, 'note' => '',
    ] ] ] );
    $GLOBALS['test_current_user'] = 203;
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $service = new IARF_LMS_Localization_Service();
    $result = $service->save_translation_drafts( 9, 'pl', [
        [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'source_hash' => $db->localizations[52]['source_hash'], 'title' => 'Changed Polish lesson' ],
    ], 8, 'en', 'manual' );
    localization_noop_assert( ! is_wp_error( $result ) && 'Changed Polish lesson' === $db->localizations[52]['title'], 'a session grant holder could not save their own session unit' . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() . ' ' . $result->get_error_message() : '' ) );
    $GLOBALS['test_current_user'] = 77;
};
$test_cases['refusal_declared_reviewer_drafts'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'save_translation_drafts', [ 'changed' => true ] );
    unset( $invoke );
    $db->course_languages['9:pl']['translator_user_id'] = 201;
    $db->course_languages['9:pl']['reviewer_user_id']   = 202;
    $GLOBALS['test_current_user'] = 202;
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $service = new IARF_LMS_Localization_Service();
    $before = localization_noop_db_state( $db );
    $result = $service->save_translation_drafts( 9, 'pl', [
        [ 'entity_type' => 'syllabus', 'entity_id' => 2, 'source_hash' => $db->localizations[52]['source_hash'], 'title' => 'Reviewer change' ],
    ], 8, 'en', 'manual' );
    localization_noop_assert( is_wp_error( $result ) && 'translation_access_denied' === $result->get_error_code() && 403 === $result->get_error_data()['status'], 'a declared reviewer saving a draft was not refused with translation_access_denied' );
    localization_noop_assert( $before === localization_noop_db_state( $db ) && 0 === $db->start_calls, 'a refused reviewer save wrote a row or opened a transaction' );
    $GLOBALS['test_current_user'] = 77;
};
$test_cases['refusal_translator_cannot_approve_batch'] = static function (): void {
    [ $db, $invoke ] = localization_noop_context( 'transition_translation_batch', [ 'target' => 'approved' ] );
    $db->course_languages['9:pl']['translator_user_id'] = 201;
    $db->course_languages['9:pl']['reviewer_user_id']   = 202;
    $GLOBALS['test_current_user'] = 201;
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    $before = localization_noop_db_state( $db );
    $result = $invoke();
    localization_noop_assert( is_wp_error( $result ) && 'translation_access_denied' === $result->get_error_code() && 403 === $result->get_error_data()['status'], 'an assigned translator approving a batch was not refused with the service code translation_access_denied' );
    localization_noop_assert( $before === localization_noop_db_state( $db ) && 0 === $db->start_calls, 'a refused approval wrote a row or opened a transaction' );
    $GLOBALS['test_current_user'] = 77;
};

if ( in_array( '--list-cases', $argv ?? [], true ) ) {
    echo "existing\n" . implode( "\n", array_keys( $test_cases ) ) . "\n";
    exit( 0 );
}
if ( null === $selected_case ) {
    localization_noop_existing_cases();
    foreach ( $test_cases as $case_name => $case ) {
        $case();
        echo 'PASS ' . $case_name . "\n";
    }
    echo "LMS localization no-op behavioral test passed.\n";
    exit( 0 );
}
if ( 'existing' === $selected_case ) {
    localization_noop_existing_cases();
    echo "PASS existing\n";
    exit( 0 );
}
if ( ! isset( $test_cases[$selected_case] ) ) {
    fwrite( STDERR, "Unknown case: {$selected_case}\n" );
    exit( 2 );
}
$test_cases[$selected_case]();
echo 'PASS ' . $selected_case . "\n";
