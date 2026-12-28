<?php
/**
 * Course texts (P2 contract 5.2-5.4): page writes in their mutate_page
 * transaction, each error code, the publication-candidate refusal, dry runs,
 * the after-commit revision action, published and working reads, previews,
 * the switch and missing tables, the structure block and detached texts.
 *
 * An in-memory $wpdb built on the SQL-aware lifecycle adapter; the real
 * normaliser, vocabulary, lifecycle transaction, revision store, access policy,
 * preview service and projection read-source method. Needs pinned WordPress
 * core for the normaliser; fails without it.
 *
 *   php ../tests/lms_page_service_test.php     (from frontend/)
 */

declare(strict_types=1);

require __DIR__ . '/lms_page_wp_core.php';
if ( '' === iarf_lms_page_wp_core() ) {
	fwrite( STDERR, "FAIL LMS page service: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

$GLOBALS['iarf_test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 5 ) );
$GLOBALS['test_user']         = 0;
$GLOBALS['test_actions']      = array();

if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); } }
if ( ! function_exists( 'user_can' ) ) { function user_can( $user_id, $capability ) { return 1 === (int) $user_id; } }
if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( $capability ) { return 1 === (int) $GLOBALS['test_user']; } }
if ( ! function_exists( 'get_user_meta' ) ) { function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['page_test_user_meta'][ (int) $user_id ][ $key ] ?? ''; } }
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return (int) $GLOBALS['test_user']; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); } }
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return (int) $GLOBALS['test_user'] > 0; } }
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['test_actions'][] = array( $hook, $args, (bool) $GLOBALS['wpdb']->transaction_open );
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) { function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); } }
if ( ! function_exists( 'rest_sanitize_boolean' ) ) { function rest_sanitize_boolean( $value ) { return is_string( $value ) ? ! in_array( strtolower( $value ), array( '', '0', 'false' ), true ) : (bool) $value; } }

class WP_REST_Response {
	public $data;
	public $status = 200;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function set_status( $status ) { $this->status = (int) $status; }
	public function get_data() { return $this->data; }
}
class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $url = array(), private array $query = array(), private ?array $json = null ) {}
	public function get_param( $key ) { return $this->json[ $key ] ?? $this->query[ $key ] ?? $this->url[ $key ] ?? null; }
	public function get_query_params() { return $this->query; }
	public function get_body_params() { return array(); }
	public function get_json_params() { return $this->json; }
	public function offsetExists( $offset ): bool { return isset( $this->url[ $offset ] ); }
	public function offsetGet( $offset ): mixed { return $this->url[ $offset ] ?? null; }
	public function offsetSet( $offset, $value ): void { $this->url[ $offset ] = $value; }
	public function offsetUnset( $offset ): void { unset( $this->url[ $offset ] ); }
}
class IARF_LMS_Course_Staff_Repository {
	public function get( $course_id, $user_id, $fresh = false, $lock = false ) { return null; }
}
class IARF_LMS_Translation_Invitation_Service {
	const CAPABILITY_TARGET_TRANSLATION = 'target_translation';
	public function granted_languages_for_user( $course_id, $user_id ) {
		return 27 === (int) $user_id ? array( 'pt' ) : array();
	}
	public function capabilities_for_user( $course_id, $language, $user_id ) {
		return 'pt' === $language && 27 === (int) $user_id ? array( 'source_subtitles' ) : array();
	}
}
class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) { $code = strtolower( str_replace( '_', '-', trim( (string) $code ) ) ); return '' === $code ? 'und' : ( preg_match( '/^[a-z]{2,8}(-[a-z0-9]{1,8})*$/D', $code ) ? $code : '' ); }
}
/** Figure media doubles: object 12 readable by everyone, 15 by course workers only. */
final class IARF_Media_Registry {
	public static $objects = array();
	public static function get_object_by_attachment_id( $attachment_id ) {
		return self::$objects[ (int) $attachment_id ] ?? null;
	}
}
final class IARF_Media_Delivery_Service {
	public static function url_for( $object, $profile = 'original', $user_id = null, $shared = false ) {
		$allowed = (array) ( $object['viewers'] ?? array() );
		if ( ! in_array( (int) $user_id, $allowed, true ) ) return '';
		if ( isset( $object['profiles'] ) && ! in_array( $profile, (array) $object['profiles'], true ) ) return '';
		return 'https://media.test/' . (int) $object['id'] . '/' . sanitize_key( (string) $profile );
	}
}
if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( $attachment_id ) {
		$sizes = array( 12 => array( 1024, 683 ), 15 => array( 640, 480 ) );
		$size  = $sizes[ (int) $attachment_id ] ?? null;
		return $size ? array( 'width' => $size[0], 'height' => $size[1] ) : array();
	}
}
class IARF_LMS_Publication_Service {
	public static $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ (int) $course_id ] ?? null; }
}

class Page_Service_Test_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
	public $courses     = array();
	public $syllabus    = array();
	public $pages       = array();
	public $versions    = array();
	public $translations = array();
	public $revisions   = array();
	public $attachments = array();
	public $figure_attachments = array();
	public $tracks      = array();
	public $enrollment  = array();
	public $grants      = array();
	public $page_tables = true;
	public $translation_tables = true;
	public $section_tables = false;
	public $language_table = false;
	public $translator_languages = array();
	public $localizations = array();
	public $fail_completion_read = false;
	public $course_languages = array();
	public $sections = array();
	public $headings = array();
	public $translation_deletes = 0;
	public $insert_id   = 0;
	public $fail        = '';
	public $outside_writes = 0;
	public $unlocked_reads = 0;
	private $preimage   = null;
	private $next_page  = 100;

	public function __construct() {
		parent::__construct();
		$this->engines['wp_iarf_lms_pages']         = 'InnoDB';
		$this->engines['wp_iarf_lms_page_versions'] = 'InnoDB';
		$this->engines['wp_iarf_lms_page_translations'] = 'InnoDB';
	}
	public function set_translation_tables( bool $present ): void {
		$this->translation_tables = $present;
		if ( $present ) $this->engines['wp_iarf_lms_page_translations'] = 'InnoDB';
		else unset( $this->engines['wp_iarf_lms_page_translations'] );
		IARF_LMS_Course_Structure_Schema::reset_cache();
	}
	public function set_page_tables( bool $present ): void {
		$this->page_tables = $present;
		if ( $present ) {
			$this->engines['wp_iarf_lms_pages']         = 'InnoDB';
			$this->engines['wp_iarf_lms_page_versions'] = 'InnoDB';
		} else {
			unset( $this->engines['wp_iarf_lms_pages'], $this->engines['wp_iarf_lms_page_versions'] );
		}
		IARF_LMS_Course_Structure_Schema::reset_cache();
	}
	private function state(): array { return array( $this->courses, $this->pages, $this->translations, $this->versions, $this->revisions, $this->next_page ); }
	public function fingerprint(): string { return json_encode( $this->state() ); }

	public function query( string $sql ) {
		if ( 'START TRANSACTION' === $sql ) $this->preimage = $this->state();
		if ( str_starts_with( $sql, 'UPDATE ' ) ) {
			$prepared = $this->consume( $sql );
			$this->last_error = '';
			if ( ! $this->transaction_open ) ++$this->outside_writes;
			if ( str_contains( $prepared['sql'], 'SET content_revision = content_revision + 1' ) ) {
				if ( 'advance' === $this->fail ) return false;
				$id = (int) $prepared['bindings'][1];
				++$this->courses[ $id ]['content_revision'];
				$this->courses[ $id ]['sync_state'] = $prepared['bindings'][0];
				return 1;
			}
				if ( str_contains( $prepared['sql'], 'SET updated_at = CASE WHEN completion_percent = %d AND workflow_status = %s' ) ) {
					// Completion recalculation: the stamp moves only when the stored figure or status differs from the new one.
					$b   = $prepared['bindings'];
					$key = (int) $b[4] . ':' . $b[5];
					$row     = $this->course_languages[ $key ] ?? array( 'course_id' => (int) $b[4], 'language_code' => $b[5] );
					$changed = (int) ( $row['completion_percent'] ?? -1 ) !== (int) $b[2] || ( $row['workflow_status'] ?? null ) !== $b[3];
					$row['completion_percent'] = (int) $b[2];
					$row['workflow_status']    = $b[3];
					if ( $changed ) $row['updated_at'] = gmdate( 'Y-m-d H:i:s' );
					$this->course_languages[ $key ] = $row;
					return $changed ? 1 : 0;
				}
			throw new RuntimeException( 'Unexpected UPDATE: ' . $prepared['sql'] );
		}
		$result = parent::query( $sql );
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql && ! $this->transaction_open && null !== $this->preimage ) {
			list( $this->courses, $this->pages, $this->translations, $this->versions, $this->revisions, $this->next_page ) = $this->preimage;
			$this->preimage = null;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) $this->preimage = null;
		return $result;
	}

	public function get_var( string $sql ) {
		if ( 'SELECT @@session.autocommit' === $sql ) return parent::get_var( $sql );
		$p = $this->consume( $sql );
		$this->last_error = '';
		$t = $p['sql']; $b = $p['bindings'];
		if ( 'SHOW TABLES LIKE %s' === $t ) {
			$table = (string) $b[0];
			if ( str_ends_with( $table, 'iarf_lms_course_languages' ) ) return $this->language_table ? $table : null;
			if ( ! $this->page_tables && ( str_ends_with( $table, 'iarf_lms_pages' ) || str_ends_with( $table, 'iarf_lms_page_versions' ) ) ) return null;
			if ( ! $this->translation_tables && str_ends_with( $table, 'iarf_lms_page_translations' ) ) return null;
			if ( ! $this->section_tables && preg_match( '/iarf_lms_(sections|unit_settings|section_translations)$/', $table ) ) return null;
			return $table;
		}
		if ( str_starts_with( $t, 'SELECT content_revision FROM wp_iarf_lms_courses' ) ) return (string) $this->courses[ (int) $b[0] ]['content_revision'];
		if ( str_starts_with( $t, 'SELECT status FROM wp_iarf_lms_enrollment' ) ) return $this->enrollment[ (int) $b[1] ] ?? null;
		if ( str_starts_with( $t, 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND entity_type' ) ) {
			$count = 0;
			foreach ( $this->tracks as $track ) {
				$owner = $this->syllabus[ $track['entity_id'] ] ?? null;
				if ( 'main' === $track['role'] && $owner && ( (int) $owner['id'] === (int) $b[4] || (int) $owner['parent_id'] === (int) $b[5] ) ) ++$count;
			}
			return (string) $count;
		}
		throw new RuntimeException( 'Unexpected get_var: ' . $t );
	}

	public function get_row( string $sql, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $sql ) return parent::get_row( $sql, $output );
		$p = $this->consume( $sql );
		$this->last_error = '';
		$t = $p['sql']; $b = $p['bindings'];
		$row = null;
		if ( str_contains( $t, 'FOR UPDATE' ) && ! $this->transaction_open ) ++$this->unlocked_reads;
		if ( str_starts_with( $t, 'SELECT id, source_language, title, description, content_revision' ) ) {
			$course = $this->courses[ (int) $b[0] ] ?? null;
			if ( ! $course ) return null;
			$row = array_merge(
				array( 'title' => '', 'description' => '' ),
				array_intersect_key( $course, array_flip( array( 'id', 'source_language', 'title', 'description', 'content_revision' ) ) )
			);
			return ARRAY_A === $output ? $row : (object) $row;
		} elseif ( str_starts_with( $t, 'SELECT id, source_language, content_revision' ) ) {
			$course = $this->courses[ (int) $b[0] ] ?? null;
			$row    = $course ? array_intersect_key( $course, array_flip( array( 'id', 'source_language', 'content_revision', 'published_revision_id', 'publication_state', 'sync_state' ) ) ) : null;
		} elseif ( str_starts_with( $t, 'SELECT translator_user_id,reviewer_user_id FROM' ) ) {
			$translator = 0;
			foreach ( $this->translator_languages as $user_id => $languages ) {
				if ( in_array( (string) $b[1], (array) $languages, true ) ) { $translator = (int) $user_id; break; }
			}
			$row = array( 'translator_user_id' => $translator, 'reviewer_user_id' => 0 );
		} elseif ( str_starts_with( $t, 'SELECT * FROM wp_iarf_lms_courses WHERE id = %d LIMIT 1' ) ) {
			$row = $this->courses[ (int) $b[0] ] ?? null;
		} elseif ( str_starts_with( $t, 'SELECT id, course_id, parent_id FROM %i' ) ) {
			$unit = $this->syllabus[ (int) $b[1] ] ?? null;
			$row  = $unit && (int) $unit['course_id'] === (int) $b[2] ? $unit : null;
		} elseif ( str_starts_with( $t, 'SELECT * FROM %i WHERE id = %d AND course_id = %d' ) ) {
			if ( 'page_read' === $this->fail ) { $this->last_error = 'read failure'; return null; }
			$page = $this->pages[ (int) $b[1] ] ?? null;
			$row  = $page && (int) $page['course_id'] === (int) $b[2] ? $page : null;
		} elseif ( str_starts_with( $t, 'SELECT * FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s' ) ) {
			$key = (int) $b[2] . ':' . $b[3];
			$row = $this->translations[ $key ] ?? null;
		} elseif ( str_starts_with( $t, 'SELECT id, created_at FROM %i WHERE course_id = %d AND revision_state = %s' ) ) {
			foreach ( array_reverse( $this->revisions ) as $revision ) {
				if ( (int) $revision['course_id'] === (int) $b[1] && $revision['revision_state'] === $b[2] ) {
					$row = $revision;
					break;
				}
			}
		} elseif ( str_starts_with( $t, 'SELECT body, outline, created_at FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s AND body_hash = %s' ) ) {
			foreach ( $this->versions as $version ) {
				if ( (int) $version['course_id'] === (int) $b[1] && (int) $version['page_id'] === (int) $b[2] && $version['language_code'] === $b[3] && $version['body_hash'] === $b[4] ) { $row = $version; break; }
			}
		} elseif ( str_contains( $t, 'iarf_lms_course_preview_grants' ) ) {
			$row = in_array( (int) $b[1], $this->grants[ (int) $b[0] ] ?? array(), true ) ? array( 'id' => 1, 'course_id' => (int) $b[0], 'user_id' => (int) $b[1], 'granted_by' => 7, 'created_at' => '', 'expires_at' => '2999-01-01 00:00:00', 'revoked_at' => null ) : null;
			return $row;
		} else {
			throw new RuntimeException( 'Unexpected get_row: ' . $t );
		}
		if ( null === $row ) return null;
		return ARRAY_A === $output ? $row : (object) $row;
	}

	public function get_results( string $sql, $output = null ) {
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) return parent::get_results( $sql, $output );
		$p = $this->consume( $sql );
		$this->last_error = '';
		$t = $p['sql']; $b = $p['bindings'];
		if ( str_contains( $t, 'FOR UPDATE' ) && ! $this->transaction_open ) ++$this->unlocked_reads;
		$rows = array();
		if ( str_starts_with( $t, 'SELECT id FROM %i WHERE course_id = %d AND parent_id = 0' ) ) {
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $b[1] && 0 === (int) $unit['parent_id'] ) $rows[] = $unit;
			usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		} elseif ( str_starts_with( $t, 'SELECT id, syllabus_id, title, sort_order, word_count FROM %i WHERE course_id = %d AND syllabus_id = %d' ) ) {
			foreach ( $this->pages as $page ) if ( (int) $page['course_id'] === (int) $b[1] && (int) $page['syllabus_id'] === (int) $b[2] ) $rows[] = $page;
			usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		} elseif ( str_starts_with( $t, 'SELECT id, syllabus_id, title, sort_order, word_count FROM %i WHERE course_id = %d ORDER BY' ) ) {
			foreach ( $this->pages as $page ) if ( (int) $page['course_id'] === (int) $b[1] ) $rows[] = $page;
			usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		} elseif ( str_starts_with( $t, 'SELECT id, course_id, parent_id, sort_order, title, description' ) ) {
			foreach ( $this->syllabus as $unit ) {
				if ( (int) $unit['course_id'] !== (int) $b[0] ) continue;
				$rows[] = array( 'id' => (int) $unit['id'], 'course_id' => (int) $unit['course_id'], 'parent_id' => (int) ( $unit['parent_id'] ?? 0 ), 'sort_order' => (int) ( $unit['sort_order'] ?? 0 ), 'title' => (string) ( $unit['title'] ?? '' ), 'description' => (string) ( $unit['description'] ?? '' ) );
			}
			return $rows;
		} elseif ( str_starts_with( $t, 'SELECT id, course_id, syllabus_id, sort_order, custom_title' ) ) {
			return array();
		} elseif ( str_contains( $t, 'iarf_lms_localizations' ) ) {
			return array_values( array_filter( $this->localizations, static fn( $row ) => (int) $row['course_id'] === (int) $b[0] && (string) $row['language_code'] === (string) $b[1] ) );
		} elseif ( str_contains( $t, 'iarf_lms_pages p' ) ) {
			foreach ( $this->pages as $page ) {
				if ( (int) $page['course_id'] !== (int) $b[1] ) continue;
				$translation = $this->translations[ (int) $page['id'] . ':' . $b[0] ] ?? null;
				$rows[] = array( 'title' => (string) ( $page['title'] ?? '' ), 'body' => (string) ( $page['body'] ?? '' ), 'body_hash' => (string) ( $page['body_hash'] ?? '' ), 'translation_status' => is_array( $translation ) ? ( $translation['status'] ?? null ) : null, 'source_body_hash' => is_array( $translation ) ? ( $translation['source_body_hash'] ?? null ) : null );
			}
			return $rows;
		} elseif ( str_contains( $t, 'iarf_lms_sections s' ) ) {
			foreach ( $this->sections as $section ) {
				if ( (int) $section['course_id'] !== (int) $b[1] ) continue;
				$translation = $this->headings[ (int) $section['id'] . ':' . $b[0] ] ?? null;
				$rows[] = array( 'title' => (string) ( $section['title'] ?? '' ), 'description' => (string) ( $section['description'] ?? '' ), 'translation_status' => $translation['status'] ?? null );
			}
			return $rows;
		} elseif ( str_starts_with( $t, 'SELECT language_code FROM wp_iarf_lms_course_languages' ) ) {
			if ( $this->fail_completion_read ) { $this->last_error = 'read failure'; return null; }
			if ( ! $this->language_table ) return array();
			$targets = array( 'pt' );
			foreach ( $this->translator_languages as $languages ) $targets = array_merge( $targets, (array) $languages );
			foreach ( array_values( array_unique( $targets ) ) as $code ) $rows[] = array( 'language_code' => $code );
			return $rows;
		} elseif ( str_starts_with( $t, 'SELECT id,parent_id FROM wp_iarf_lms_syllabus WHERE course_id = %d' ) ) {
			// The sessions of a course, for the translation grants (a session reaches its own rows).
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $b[0] ) $rows[] = array( 'id' => (int) $unit['id'], 'parent_id' => (int) $unit['parent_id'] );
			usort( $rows, static fn( $l, $r ) => $l['id'] <=> $r['id'] );
			return $rows;
		} elseif ( str_starts_with( $t, 'SELECT id,syllabus_id FROM wp_iarf_lms_attachments WHERE course_id = %d' ) ) {
			// The attachments of a course, tied to a session or to the course.
			foreach ( $this->attachments as $attachment ) if ( (int) $attachment['course_id'] === (int) $b[0] ) $rows[] = array( 'id' => (int) $attachment['id'], 'syllabus_id' => (int) $attachment['syllabus_id'] );
			return $rows;
		} else {
			throw new RuntimeException( 'Unexpected get_results: ' . $t );
		}
		return array_map( static fn( $row ) => (object) $row, $rows );
	}

	public function get_col( string $sql ) {
		$p = $this->consume( $sql );
		$this->last_error = '';
		if ( str_starts_with( $p['sql'], 'SELECT language_code FROM' ) && ! str_contains( $p['sql'], 'translator_user_id' ) ) {
			if ( ! $this->language_table ) return array();
			// The seeded course targets: every seeded translator language,
			// plus the invitation language the cases below use.
			$targets = array( 'pt' );
			foreach ( $this->translator_languages as $languages ) $targets = array_merge( $targets, (array) $languages );
			return array_values( array_unique( $targets ) );
		}
		if ( str_starts_with( $p['sql'], 'SELECT language_code FROM' ) && str_contains( $p['sql'], 'translator_user_id = %d' ) ) {
			if ( ! $this->language_table ) return array();
			$offset = str_starts_with( $p['sql'], 'SELECT language_code FROM %i' ) ? 1 : 0;
			return array_values( (array) ( $this->translator_languages[ (int) $p['bindings'][ $offset + 1 ] ] ?? array() ) );
		}
		if ( str_starts_with( $p['sql'], 'SELECT o.legacy_attachment_id FROM' ) ) return array_map( 'strval', $this->figure_attachments );
		if ( ! str_starts_with( $p['sql'], 'SELECT id FROM %i WHERE course_id = %d AND syllabus_id IN (0, %d)' ) ) throw new RuntimeException( 'Unexpected get_col: ' . $p['sql'] );
		$ids = array();
		foreach ( $this->attachments as $attachment ) {
			if ( (int) $attachment['course_id'] === (int) $p['bindings'][1] && in_array( (int) $attachment['syllabus_id'], array( 0, (int) $p['bindings'][2] ), true ) ) $ids[] = (string) $attachment['id'];
		}
		return $ids;
	}

	public function insert( $table, $data, $format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( ! str_ends_with( $table, 'iarf_lms_pages' ) ) throw new RuntimeException( 'Unexpected insert into ' . $table );
		if ( 'insert' === $this->fail ) return false;
		$id                 = $this->next_page++;
		$this->pages[ $id ] = array( 'id' => $id ) + $data;
		$this->insert_id    = $id;
		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( str_ends_with( $table, 'iarf_lms_course_languages' ) ) {
			$key = (int) $where['course_id'] . ':' . $where['language_code'];
			$this->course_languages[ $key ] = array_merge(
				isset( $this->course_languages[ $key ] ) ? $this->course_languages[ $key ] : array( 'course_id' => (int) $where['course_id'], 'language_code' => $where['language_code'] ),
				$data
			);
			return 1;
		}
		if ( ! str_ends_with( $table, 'iarf_lms_pages' ) ) throw new RuntimeException( 'Unexpected update of ' . $table );
		if ( 'update' === $this->fail ) return false;
		$id = (int) $where['id'];
		if ( ! isset( $this->pages[ $id ] ) || (int) $this->pages[ $id ]['course_id'] !== (int) $where['course_id'] ) return 0;
		$this->pages[ $id ] = array_merge( $this->pages[ $id ], $data );
		return 1;
	}

	public function delete( $table, $where, $format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( str_ends_with( $table, 'iarf_lms_page_translations' ) ) {
			++$this->translation_deletes;
			if ( 'delete' === $this->fail ) return false;
			$page_id = (int) $where['page_id'];
			$removed = 0;
			foreach ( $this->translations as $key => $row ) {
				if ( (int) $row['page_id'] !== $page_id ) continue;
				unset( $this->translations[ $key ] );
				++$removed;
			}
			return $removed;
		}
		if ( ! str_ends_with( $table, 'iarf_lms_pages' ) ) throw new RuntimeException( 'Unexpected delete from ' . $table );
		$id = (int) $where['id'];
		if ( ! isset( $this->pages[ $id ] ) ) return 0;
		unset( $this->pages[ $id ] );
		return 1;
	}
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $root . '/services/class-access-policy.php';
require_once $root . '/services/class-translation-access.php';
require_once $root . '/services/class-course-preview-grant-repository.php';
require_once $root . '/services/class-course-preview-service.php';
require_once $root . '/services/class-course-projection-service.php';
require_once $root . '/services/class-page-service.php';
require_once $root . '/services/class-share-access.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-network-media-svg-helper.php';
require_once $root . '/services/class-page-translation-service.php';
require_once $root . '/api/class-page-controller.php';

$checks = 0;
function page_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function page_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}
function as_user( int $user ): void { $GLOBALS['test_user'] = $user; }
function revision_actions(): array {
	return array_values( array_filter( $GLOBALS['test_actions'], static fn( $action ) => 'iarf_lms_course_revision_advanced' === $action[0] ) );
}

$db = new Page_Service_Test_DB();
$GLOBALS['wpdb'] = $db;
$db->courses[5] = array( 'id' => 5, 'title' => 'Course', 'status' => 'published', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 50, 'publication_state' => 'published', 'sync_state' => 'idle' );
$db->courses[6] = array( 'id' => 6, 'title' => 'Other', 'status' => 'draft', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 1, 'published_revision_id' => 0, 'publication_state' => 'draft', 'sync_state' => 'idle' );
$db->syllabus = array(
	10 => array( 'id' => 10, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 1 ),
	11 => array( 'id' => 11, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 0 ),
	12 => array( 'id' => 12, 'course_id' => 5, 'parent_id' => 10, 'sort_order' => 0 ),
	20 => array( 'id' => 20, 'course_id' => 6, 'parent_id' => 0, 'sort_order' => 0 ),
);
$db->attachments = array( array( 'id' => 137, 'course_id' => 5, 'syllabus_id' => 10 ) );
$db->enrollment  = array( 9 => 'active' );
$db->grants      = array( 5 => array( 11 ) );
$service = new IARF_LMS_Page_Service();
as_user( 7 );

$body_one = '<h2>Reading the sources</h2><p>One two three. See <a class="iarf-lms-material" data-iarf-resource-id="137" href="https://example.org/m/137">the reader</a>.</p>';
$body_two = '<h2>Reading the sources</h2><p>Changed text with four more words.</p>';

// --- Create: every refusal before any write -----------------------------------
$before = $db->fingerprint();
page_check( page_error( $service->create_page( 5, 10, array( 'title' => 'Reader' ), 7 ), 'expected_revision_required', 428 ), 'missing expected_revision is not 428' );
$stale = $service->create_page( 5, 10, array( 'title' => 'Reader', 'expected_revision' => 2 ), 7 );
page_check( page_error( $stale, 'course_revision_conflict', 409 ) && 3 === $stale->get_error_data()['content_revision'], 'stale expected_revision is not 409 with content_revision' );
page_check( page_error( $service->create_page( 5, 10, array( 'title' => '  ', 'expected_revision' => 3 ), 7 ), 'page_title_required', 422 ), 'blank title is not 422' );
page_check( page_error( $service->create_page( 5, 10, array( 'expected_revision' => 3 ), 7 ), 'page_title_required', 422 ), 'missing title is not 422' );
page_check( page_error( $service->create_page( 5, 10, array( 'title' => str_repeat( 'x', 201 ), 'expected_revision' => 3 ), 7 ), 'page_title_required', 422 ), 'a 201-character title is not 422' );
page_check( page_error( $service->create_page( 5, 12, array( 'title' => 'Slot', 'expected_revision' => 3 ), 7 ), 'page_requires_unit', 422 ), 'a time slot is not 422 page_requires_unit' );
page_check( page_error( $service->create_page( 5, 99, array( 'title' => 'Nowhere', 'expected_revision' => 3 ), 7 ), 'syllabus_item_not_found', 404 ), 'an unknown unit is not 404' );
page_check( page_error( $service->create_page( 5, 20, array( 'title' => 'Foreign', 'expected_revision' => 3 ), 7 ), 'syllabus_item_not_found', 404 ), 'another course\'s unit is not 404' );
$refused = $service->create_page( 5, 10, array( 'title' => 'Bad', 'body' => '<p>x</p><img src="x">', 'expected_revision' => 3 ), 7 );
page_check( page_error( $refused, 'page_markup_refused', 422 ) && 'body > img[1]' === $refused->get_error_data()['place']['path'], 'refused markup does not name its place' );
page_check( page_error( $service->create_page( 5, 10, array( 'title' => 'Big', 'body' => str_repeat( '<p>x</p>', 4097 ), 'expected_revision' => 3 ), 7 ), 'page_too_large', 422 ), 'a too-large body is not 422' );
page_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a refused create wrote or notified' );

// --- dry_run writes nothing and fires nothing ----------------------------------
$dry = $service->create_page( 5, 10, array( 'title' => '<b>Reader</b>', 'body' => $body_one, 'expected_revision' => 3, 'dry_run' => true ), 7 );
page_check( is_array( $dry ) && true === $dry['dry_run'] && 3 === $dry['content_revision'] && 'Reader' === $dry['title'] && 0 === $dry['id'], 'create dry_run shape differs' );
page_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'create dry_run wrote or notified' );

// --- Create -------------------------------------------------------------------
$created = $service->create_page( 5, 10, array( 'title' => 'Reader', 'body' => $body_one, 'expected_revision' => 3 ), 7 );
page_check( is_array( $created ) && false === $created['dry_run'] && 4 === $created['content_revision'], 'create did not advance the revision' );
$page_a = $created['id'];
page_check( 10 === $created['syllabus_id'] && 'Reader' === $created['title'] && 'en' === $created['language'] && false === $created['fallback'] && 'draft' === $created['state'], 'created page shape differs' );
page_check( array( array( 'id' => 'h-reading-the-sources', 'level' => 2, 'text' => 'Reading the sources' ) ) === $created['outline'] && 1 === $created['reading_minutes'], 'created outline or reading minutes differ' );
page_check( array() === $created['checks'], 'an attached material was reported as not attached' );
page_check( null === $created['differs_from_published'], 'differs_from_published is not null without a published snapshot' );
page_check( (bool) preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $created['updated_at'] ), 'updated_at is not RFC 3339 UTC' );
page_check( 0 === (int) $db->pages[ $page_a ]['sort_order'] && 7 === (int) $db->pages[ $page_a ]['updated_by'], 'first page sort_order or updated_by differs' );
page_check( array( array( 'iarf_lms_course_revision_advanced', array( 5, 4 ), false ) ) === $GLOBALS['test_actions'], 'the revision action did not fire once, after commit, with the new revision' );
page_check( 0 === $db->outside_writes && 0 === $db->unlocked_reads, 'a write or locking read ran outside the transaction' );
$second = $service->create_page( 5, 10, array( 'title' => 'Handout', 'expected_revision' => 4 ), 7 );
page_check( 1 === (int) $db->pages[ $second['id'] ]['sort_order'] && hash( 'sha256', '' ) === $second['body_hash'] && '' === $db->pages[ $second['id'] ]['body'], 'a second page is not appended with an empty body' );
$page_b = $second['id'];
$checked = $service->create_page( 5, 10, array( 'title' => 'Checks', 'body' => '<p><a class="iarf-lms-material" data-iarf-resource-id="999" href="/m/999">x</a> <a class="iarf-lms-seek" data-iarf-seek="5" href="#recording">0:05</a></p>', 'expected_revision' => 5, 'dry_run' => true ), 7 );
page_check( array( 'material_not_attached', 'seek_without_recording' ) === array_column( $checked['checks'], 'code' ), 'unit facts were not passed to the checks' );
$db->tracks = array( array( 'entity_id' => 12, 'role' => 'main' ) );
$checked = $service->create_page( 5, 10, array( 'title' => 'Checks', 'body' => '<p><a class="iarf-lms-seek" data-iarf-seek="5" href="#recording">0:05</a></p>', 'expected_revision' => 5, 'dry_run' => true ), 7 );
page_check( array() === $checked['checks'], 'a time slot recording did not count for the unit' );

// --- Save ---------------------------------------------------------------------
$GLOBALS['test_actions'] = array();
$hash_one = $db->pages[ $page_a ]['body_hash'];
page_check( page_error( $service->save_page( 5, $page_a, array( 'body' => $body_two, 'expected_revision' => 5 ), 7 ), 'expected_body_hash_required', 428 ), 'a body without expected_body_hash is not 428' );
$changed = $service->save_page( 5, $page_a, array( 'body' => $body_two, 'expected_revision' => 5, 'expected_body_hash' => str_repeat( 'a', 64 ) ), 7 );
page_check( page_error( $changed, 'page_changed', 409 ) && $hash_one === $changed->get_error_data()['body_hash'], 'a stale body hash is not 409 page_changed with body_hash' );
page_check( page_error( $service->save_page( 5, $page_a, array( 'body' => $body_two, 'expected_revision' => 5, 'expected_body_hash' => null ), 7 ), 'page_changed', 409 ), 'null expected_body_hash matched a page with a body' );
page_check( page_error( $service->save_page( 5, 999, array( 'title' => 'x', 'expected_revision' => 5 ), 7 ), 'page_not_found', 404 ), 'an unknown page is not 404' );
page_check( page_error( $service->save_page( 5, $page_a, array( 'syllabus_id' => 12, 'expected_revision' => 5 ), 7 ), 'page_requires_unit', 422 ), 'a move to a time slot is not 422' );
$null_ok = $service->save_page( 5, $page_b, array( 'body' => '<p>First words.</p>', 'expected_revision' => 5, 'expected_body_hash' => null ), 7 );
page_check( is_array( $null_ok ) && 6 === $null_ok['content_revision'], 'null expected_body_hash did not match a page with no body' );
$saved = $service->save_page( 5, $page_a, array( 'body' => $body_two, 'title' => 'Reader (revised)', 'expected_revision' => 6, 'expected_body_hash' => $hash_one ), 7 );
page_check( is_array( $saved ) && 7 === $saved['content_revision'] && 'Reader (revised)' === $saved['title'] && hash( 'sha256', $db->pages[ $page_a ]['body'] ) === $saved['body_hash'], 'save did not write title and body' );
$unchanged = $service->save_page( 5, $page_a, array( 'title' => 'Reader (revised)', 'expected_revision' => 7 ), 7 );
page_check( is_array( $unchanged ) && 7 === $unchanged['content_revision'] && false === $unchanged['dry_run'] && 7 === $db->courses[5]['content_revision'], 'a no-op save advanced the revision' );
$dry_save = $service->save_page( 5, $page_a, array( 'body' => $body_one, 'expected_revision' => 7, 'expected_body_hash' => str_repeat( 'b', 64 ), 'dry_run' => true ), 7 );
page_check( page_error( $dry_save, 'page_changed', 409 ), 'dry_run skipped the body hash check' );
page_check( page_error( $service->save_page( 5, $page_a, array( 'title' => 'x', 'expected_revision' => 6, 'dry_run' => true ), 7 ), 'course_revision_conflict', 409 ), 'dry_run skipped the revision check' );
page_check( 2 === count( revision_actions() ), 'saves did not each fire one revision action' );

// Completion recalculates on page writes: with a ready de translation seeded
// for the revised page, the next source edit moves the stored figure.
$db->language_table = true;
$db->translator_languages = array( 7 => array( 'de' ) );
$db->translations[ $page_a . ':de' ] = array( 'page_id' => $page_a, 'course_id' => 5, 'language_code' => 'de', 'title' => 'Leser', 'body' => '<p>Text</p>', 'body_hash' => hash( 'sha256', '<p>Text</p>' ), 'word_count' => 1, 'outline' => '[]', 'source_body_hash' => $db->pages[ $page_a ]['body_hash'], 'status' => 'ready', 'updated_by' => 12, 'updated_at' => '2026-12-08 12:00:00' );
$recalculated = $service->save_page( 5, $page_a, array( 'title' => 'Reader (revised again)', 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
page_check( is_array( $recalculated ), 'the page save behind the completion check failed' );
page_check( 33 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'a page source edit did not recalculate the stored completion figure' );
// A failed completion read keeps the previously stored figure and rolls back.
$db->fail_completion_read = true;
$blocked_read = $service->save_page( 5, $page_a, array( 'title' => 'Blocked by read failure', 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
$db->fail_completion_read = false;
page_check( is_wp_error( $blocked_read ) && 'Reader (revised again)' === $db->pages[ $page_a ]['title'] && 33 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'a failed completion read stored a partial figure or kept the write' );
$db->language_table = false;
$db->translator_languages = array();
$db->courses[5]['content_revision'] = 7;
unset( $db->translations[ $page_a . ':de' ] );

// --- An active publication candidate -------------------------------------------
$db->revisions[] = array( 'id' => 60, 'course_id' => 5, 'revision_state' => 'candidate', 'created_at' => '2026-12-06 10:15:00' ); // stored in UTC
$GLOBALS['test_actions'] = array();
$before = $db->fingerprint();
$blocked = $service->save_page( 5, $page_a, array( 'title' => 'During publication', 'expected_revision' => 7 ), 7 );
page_check( page_error( $blocked, 'publication_candidate_active', 409 ) && '2026-12-06T10:15:00Z' === $blocked->get_error_data()['since'], 'a save during a publication is not 409 with since' );
page_check( page_error( $service->create_page( 5, 10, array( 'title' => 'New', 'expected_revision' => 7 ), 7 ), 'publication_candidate_active', 409 ), 'a create during a publication was not refused' );
page_check( page_error( $service->delete_page( 5, $page_b, array( 'expected_revision' => 7 ), 7 ), 'publication_candidate_active', 409 ), 'a delete during a publication was not refused' );
page_check( page_error( $service->reorder_pages( 5, 10, array( 'page_ids' => array( $page_b, $page_a ), 'expected_revision' => 7 ), 7 ), 'publication_candidate_active', 409 ), 'a reorder during a publication was not refused' );
page_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a refused save wrote or notified' );
$dry_during = $service->save_page( 5, $page_a, array( 'title' => 'During publication', 'expected_revision' => 7, 'dry_run' => true ), 7 );
page_check( is_array( $dry_during ) && true === $dry_during['dry_run'] && $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'dry_run was refused for a publication or wrote' );
$superseding = $service->save_page( 5, $page_a, array( 'title' => 'During publication', 'expected_revision' => 7, 'supersede_candidate' => true ), 7 );
page_check( is_array( $superseding ) && 8 === $superseding['content_revision'] && array( array( 'iarf_lms_course_revision_advanced', array( 5, 8 ), false ) ) === $GLOBALS['test_actions'], 'supersede_candidate did not save and fire the action after commit' );
$db->revisions = array();
$db->revisions[] = array( 'id' => 61, 'course_id' => 5, 'revision_state' => 'candidate', 'created_at' => '2026-07-06 10:15:00' );
$summer = $service->delete_page( 5, $page_b, array( 'expected_revision' => 8 ), 7 );
page_check( page_error( $summer, 'publication_candidate_active', 409 ) && '2026-07-06T10:15:00Z' === $summer->get_error_data()['since'], 'since is not the instant in UTC under summer time' );
$db->revisions = array();

// --- Rollback: nothing written, nothing fired -----------------------------------
foreach ( array( 'update', 'advance' ) as $fault ) {
	$GLOBALS['test_actions'] = array();
	$db->fail = $fault;
	$before   = $db->fingerprint();
	$failed   = $service->save_page( 5, $page_a, array( 'title' => 'Rolled back', 'expected_revision' => 8 ), 7 );
	page_check( is_wp_error( $failed ) && $before === $db->fingerprint() && array() === $GLOBALS['test_actions'] && false === $db->transaction_open, "a {$fault} failure was not rolled back silently" );
}
$db->fail = '';

// --- Move, reorder, delete -------------------------------------------------------
$moved = $service->save_page( 5, $page_b, array( 'syllabus_id' => 11, 'expected_revision' => 8 ), 7 );
page_check( is_array( $moved ) && 11 === $moved['syllabus_id'] && 0 === (int) $db->pages[ $page_b ]['sort_order'], 'a move did not append to the target unit' );
$page_c = $service->create_page( 5, 10, array( 'title' => 'Third', 'expected_revision' => 9 ), 7 )['id'];
page_check( 1 === (int) $db->pages[ $page_c ]['sort_order'], 'sort_order is not max + 1 within the unit' );
foreach ( array( array( $page_a ), array( $page_a, $page_c, $page_c ), array( $page_a, $page_b ), 'x', array( $page_c, $page_a, 999 ) ) as $bad ) {
	page_check( page_error( $service->reorder_pages( 5, 10, array( 'page_ids' => $bad, 'expected_revision' => 10 ), 7 ), 'page_order_mismatch', 422 ), 'a wrong order list was not 422 page_order_mismatch' );
}
$dry_order = $service->reorder_pages( 5, 10, array( 'page_ids' => array( $page_c, $page_a ), 'expected_revision' => 10, 'dry_run' => true ), 7 );
page_check( true === $dry_order['dry_run'] && 0 === (int) $db->pages[ $page_a ]['sort_order'] && array( $page_c, $page_a ) === array_column( $dry_order['pages'], 'id' ), 'reorder dry_run wrote or planned wrongly' );
$ordered = $service->reorder_pages( 5, 10, array( 'page_ids' => array( $page_c, $page_a ), 'expected_revision' => 10 ), 7 );
page_check( 11 === $ordered['content_revision'] && 10 === $ordered['syllabus_id'] && array( array( $page_c, 0 ), array( $page_a, 1 ) ) === array_map( static fn( $e ) => array( $e['id'], $e['sort_order'] ), $ordered['pages'] ), 'reorder did not set the order' );
// A reorder that changes nothing opens no transaction, keeps the revision and cancels no publication.
$db->revisions[] = array( 'id' => 62, 'course_id' => 5, 'revision_state' => 'candidate', 'created_at' => '2026-12-06 10:15:00' );
$before_noop = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$noop = $service->reorder_pages( 5, 10, array( 'page_ids' => array( $page_c, $page_a ), 'expected_revision' => 11, 'supersede_candidate' => true ), 7 );
page_check( is_array( $noop ) && 11 === $noop['content_revision'] && false === $noop['dry_run'] && array( $page_c, $page_a ) === array_column( $noop['pages'], 'id' ) && $before_noop === $db->fingerprint() && array() === $GLOBALS['test_actions'] && 11 === (int) $db->courses[5]['content_revision'], 'an unchanged reorder moved the revision, wrote or fired the action' );
$db->revisions = array();
page_check( page_error( $service->reorder_pages( 5, 12, array( 'page_ids' => array(), 'expected_revision' => 11 ), 7 ), 'page_requires_unit', 422 ), 'reordering a time slot is not 422' );
page_check( page_error( $service->delete_page( 5, $page_c, array(), 7 ), 'expected_revision_required', 428 ), 'delete without expected_revision is not 428' );
$before_dry = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$dry_delete = $service->delete_page( 5, $page_c, array( 'expected_revision' => 11, 'dry_run' => true ), 7 );
page_check( array( 'deleted' => false, 'dry_run' => true, 'id' => $page_c, 'content_revision' => 11 ) === $dry_delete && isset( $db->pages[ $page_c ] ) && $before_dry === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'delete dry_run deleted, wrote or notified' );
page_check( page_error( $service->delete_page( 5, $page_c, array( 'expected_revision' => 10, 'dry_run' => true ), 7 ), 'course_revision_conflict', 409 ), 'delete dry_run skipped the revision check' );
$deleted = $service->delete_page( 5, $page_c, array( 'expected_revision' => 11 ), 7 );
page_check( array( 'deleted' => true, 'id' => $page_c, 'content_revision' => 12 ) === $deleted && ! isset( $db->pages[ $page_c ] ), 'delete shape or effect differs' );
page_check( page_error( $service->delete_page( 5, $page_c, array( 'expected_revision' => 12 ), 7 ), 'page_not_found', 404 ), 'deleting a deleted page is not 404' );

// Deleting a text also deletes its translation rows on a version-2 site.
$page_d = $service->create_page( 5, 10, array( 'title' => 'With translation', 'expected_revision' => $db->courses[5]['content_revision'] ), 7 )['id'];
$db->translations[ $page_d . ':de' ] = array( 'page_id' => $page_d, 'course_id' => 5, 'language_code' => 'de', 'title' => 'Mit', 'body' => '<p>Mit</p>', 'body_hash' => hash( 'sha256', '<p>Mit</p>' ), 'word_count' => 1, 'outline' => '[]', 'source_body_hash' => hash( 'sha256', '' ), 'status' => 'draft', 'updated_by' => 12, 'updated_at' => '2026-12-08 12:00:00' );
$deletes_before = $db->translation_deletes;
$service->delete_page( 5, $page_d, array( 'expected_revision' => $db->courses[5]['content_revision'] ), 7 );
page_check( ! isset( $db->translations[ $page_d . ':de' ] ) && $db->translation_deletes === $deletes_before + 1, 'deleting a text left its translation rows behind' );
// On a version-1 site the missing table is never queried.
$db->set_translation_tables( false );
$page_e = $service->create_page( 5, 10, array( 'title' => 'Version one', 'expected_revision' => $db->courses[5]['content_revision'] ), 7 )['id'];
$deletes_before = $db->translation_deletes;
$service->delete_page( 5, $page_e, array( 'expected_revision' => $db->courses[5]['content_revision'] ), 7 );
page_check( ! isset( $db->pages[ $page_e ] ) && $db->translation_deletes === $deletes_before, 'a version-1 delete queried the missing translation table' );
$db->set_translation_tables( true );

// --- Structure: unit order, detached texts, never swept ----------------------------
$structure = $service->working_structure( (object) $db->courses[5], true );
page_check( array( $page_b, $page_a ) === array_column( $structure['pages'], 'id' ) && array() === $structure['detached_pages'], 'structure is not in unit order (unit 11 before unit 10)' );
page_check( array( 'id', 'syllabus_id', 'title', 'sort_order', 'reading_minutes', 'word_count' ) === array_keys( $structure['pages'][0] ), 'structure entry keys differ' );
// A whole-syllabus replace deletes omitted rows only from its own tables; a text whose unit is gone is detached and kept.
$draft_writer = (string) file_get_contents( $root . '/services/class-course-draft-write-service.php' );
page_check( false === strpos( $draft_writer, 'iarf_lms_pages' ) && false === strpos( $draft_writer, 'iarf_lms_page_versions' ), 'the syllabus writer touches the page tables' );
$unit_eleven = $db->syllabus[11];
unset( $db->syllabus[11] );
$structure = $service->working_structure( (object) $db->courses[5], true );
page_check( array( $page_a ) === array_column( $structure['pages'], 'id' ) && array( array( 'id' => $page_b, 'title' => 'Handout' ) ) === $structure['detached_pages'] && isset( $db->pages[ $page_b ] ), 'a deleted unit\'s text is not shown as detached and kept' );
page_check( ! array_key_exists( 'detached_pages', $service->working_structure( (object) $db->courses[5], false ) ), 'detached_pages reached a non-manager' );
$listed = $service->list_pages( 5, 10 );
page_check( 5 === $listed['course_id'] && $db->courses[5]['content_revision'] === $listed['content_revision'] && array( $page_a ) === array_column( $listed['structure']['pages'], 'id' ) && 1 === count( $listed['structure']['detached_pages'] ), 'the pages list shape differs' );
$rescued = $service->save_page( 5, $page_b, array( 'syllabus_id' => 10, 'expected_revision' => $db->courses[5]['content_revision'] ), 7 );
page_check( is_array( $rescued ) && 10 === $rescued['syllabus_id'], 'a detached text could not be moved to a unit' );
$db->syllabus[11] = $unit_eleven;

// --- Reads: published version while the draft moves on ------------------------------
$row_a = $db->pages[ $page_a ];
IARF_LMS_Publication_Service::$snapshots[5] = array(
	'course'      => array( 'id' => 5, 'title' => 'Course', 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'EN', 'manager_user_id' => 7, 'instructor_id' => 7 ),
	'syllabus'    => array(),
	'attachments' => array(),
	'structure'   => array( 'pages' => array( array( 'id' => $page_a, 'syllabus_id' => 10, 'title' => 'Published title', 'sort_order' => 1, 'body_hash' => $row_a['body_hash'], 'word_count' => 9, 'translations' => array() ) ) ),
);
$db->versions[] = array( 'course_id' => 5, 'page_id' => $page_a, 'language_code' => 'en', 'body_hash' => $row_a['body_hash'], 'title' => 'stale version title', 'body' => $row_a['body'], 'outline' => $row_a['outline'], 'created_at' => '2026-12-05 09:00:00' );
as_user( 7 );
$manager_same = $service->get_page( 5, $page_a, 7 );
page_check( true === $manager_same['differs_from_published'], 'a title-only difference was not reported' );
$db->pages[ $page_a ]['title'] = 'Published title';
page_check( false === $service->get_page( 5, $page_a, 7 )['differs_from_published'], 'an unchanged page reported a difference' );
$db->pages[ $page_a ]['body'] = '<p>Draft moved on.</p>';
$db->pages[ $page_a ]['body_hash'] = hash( 'sha256', '<p>Draft moved on.</p>' );
as_user( 9 );
$learner = $service->get_page( 5, $page_a, 9 );
page_check( is_array( $learner ) && $row_a['body'] === $learner['body'] && 'published' === $learner['state'] && false === $learner['differs_from_published'] && 'Published title' === $learner['title'] && 9 === $learner['word_count'], 'a learner did not get the published version' );
page_check( '2026-12-05T09:00:00Z' === $learner['updated_at'] && 'en' === $learner['language'] && array( 'h-reading-the-sources' ) === array_column( $learner['outline'], 'id' ), 'published read details differ' );
// The version read is scoped to the course: another course's row is never served.
$db->versions[ array_key_last( $db->versions ) ]['course_id'] = 6;
$foreign = $service->get_page( 5, $page_a, 9 );
page_check( is_wp_error( $foreign ) && 'page_version_unavailable' === $foreign->get_error_code(), 'a version row of another course was served' );
$db->versions[ array_key_last( $db->versions ) ]['course_id'] = 5;
$learner_de = $service->get_page( 5, $page_a, 9, 'de' );
page_check( true === $learner_de['fallback'] && 'en' === $learner_de['language'], 'another language did not fall back to the source language' );
// A region or case difference is the language asked for; an unreadable tag asks for none.
foreach ( array( 'en-US', 'en_GB', 'EN', '!!', '' ) as $asked ) {
	page_check( false === $service->get_page( 5, $page_a, 9, $asked )['fallback'], "the published read reported a fallback for lang={$asked} on an English text" );
}
as_user( 7 );
foreach ( array( 'en-US', 'en_GB', 'EN', '!!', '' ) as $asked ) {
	page_check( false === $service->get_page( 5, $page_a, 7, $asked )['fallback'], "the working read reported a fallback for lang={$asked} on an English text" );
}
page_check( true === $service->get_page( 5, $page_a, 7, 'de' )['fallback'], 'the working read did not report a fallback for German' );
$manager = $service->get_page( 5, $page_a, 7 );
page_check( '<p>Draft moved on.</p>' === $manager['body'] && 'draft' === $manager['state'] && true === $manager['differs_from_published'], 'a manager did not read the working row' );
as_user( 9 );
page_check( page_error( $service->get_page( 5, $page_b, 9 ), 'page_not_found', 404 ), 'a page absent from the snapshot was served to a learner' );
as_user( 0 );
$teaser = $service->get_page( 5, $page_a, 0 );
page_check( is_array( $teaser ) && null === $teaser['body'] && null === $teaser['body_hash'] && array() === $teaser['outline'] && 'Published title' === $teaser['title'] && 9 === $teaser['word_count'], 'a reader without content did not get the teaser' );
// --- Locked unit (P10): the teaser carries the lock; the open unit serves its body --
IARF_LMS_Publication_Service::$snapshots[5]['course']['type'] = 'self-paced';
IARF_LMS_Publication_Service::$snapshots[5]['course']['units_open'] = 'in_order';
IARF_LMS_Publication_Service::$snapshots[5]['syllabus'] = array(
	array( 'id' => 10, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 0 ),
	array( 'id' => 12, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 1 ),
);
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][] = array( 'id' => 999, 'syllabus_id' => 12, 'title' => 'Locked title', 'sort_order' => 1, 'body_hash' => str_repeat( 'b', 64 ), 'word_count' => 5, 'translations' => array() );
as_user( 9 );
$locked_page = $service->get_page( 5, 999, 9 );
page_check( is_array( $locked_page ) && null === $locked_page['body'] && null === $locked_page['body_hash'] && array() === $locked_page['outline'] && 'Locked title' === $locked_page['title'] && array( 'reason' => 'order', 'after_unit_id' => 10 ) === $locked_page['lock'], 'a locked unit text did not read as the teaser with its lock: ' . json_encode( $locked_page ) );
$open_page = $service->get_page( 5, $page_a, 9 );
page_check( is_array( $open_page ) && null === $open_page['lock'] && $row_a['body'] === $open_page['body'], 'the first unit text did not serve its body unlocked' );
$working_page = $service->get_page( 5, $page_a, 7 );
page_check( is_array( $working_page ) && null === $working_page['lock'], 'a working read did not carry a null lock' );
unset( IARF_LMS_Publication_Service::$snapshots[5]['course']['type'], IARF_LMS_Publication_Service::$snapshots[5]['course']['units_open'] );
IARF_LMS_Publication_Service::$snapshots[5]['syllabus'] = array();
array_pop( IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'] );
as_user( 0 );
// --- Published translations (P5) ----------------------------------------------------
$de_body = '<p>Deutsch.</p>';
$pt_body = '<p>Português.</p>';
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][0]['translations'] = array(
	array( 'language' => 'de', 'title' => 'Leser', 'body_hash' => hash( 'sha256', $de_body ), 'word_count' => 1 ),
	array( 'language' => 'pt-BR', 'title' => 'Leitor', 'body_hash' => hash( 'sha256', $pt_body ), 'word_count' => 1 ),
);
$db->versions[] = array( 'course_id' => 5, 'page_id' => $page_a, 'language_code' => 'de', 'body_hash' => hash( 'sha256', $de_body ), 'title' => 'Leser', 'body' => $de_body, 'outline' => '[]', 'created_at' => '2026-12-05 10:00:00' );
$db->versions[] = array( 'course_id' => 5, 'page_id' => $page_a, 'language_code' => 'pt-BR', 'body_hash' => hash( 'sha256', $pt_body ), 'title' => 'Leitor', 'body' => $pt_body, 'outline' => '[]', 'created_at' => '2026-12-05 10:30:00' );
as_user( 9 );
$learner_de = $service->get_page( 5, $page_a, 9, 'de' );
page_check( is_array( $learner_de ) && $de_body === $learner_de['body'] && 'Leser' === $learner_de['title'] && 'de' === $learner_de['language'] && 'en' === $learner_de['source_language'] && false === $learner_de['fallback'] && 1 === $learner_de['word_count'], 'a published translation was not served in its language' );
page_check( '2026-12-05T10:00:00Z' === $learner_de['updated_at'] && 'en' === $learner_de['source_language'], 'a published translation reports the wrong version time' );
$learner_pt = $service->get_page( 5, $page_a, 9, 'pt' );
page_check( is_array( $learner_pt ) && $row_a['body'] === $learner_pt['body'] && 'en' === $learner_pt['language'] && true === $learner_pt['fallback'], 'a bare primary subtag picked a region translation instead of the source' );
$learner_pt_br = $service->get_page( 5, $page_a, 9, 'pt-BR' );
page_check( is_array( $learner_pt_br ) && $pt_body === $learner_pt_br['body'] && 'pt-BR' === $learner_pt_br['language'] && false === $learner_pt_br['fallback'], 'the exact regional translation was not served' );
// A script or source-primary fallback never crosses to another translation.
$zh_body = '<p>简体。</p>';
$en_gb_body = '<p>British English.</p>';
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][0]['translations'][] = array( 'language' => 'zh-Hans', 'title' => '读者', 'body_hash' => hash( 'sha256', $zh_body ), 'word_count' => 1 );
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][0]['translations'][] = array( 'language' => 'en-GB', 'title' => 'Reader (UK)', 'body_hash' => hash( 'sha256', $en_gb_body ), 'word_count' => 2 );
$db->versions[] = array( 'course_id' => 5, 'page_id' => $page_a, 'language_code' => 'zh-Hans', 'body_hash' => hash( 'sha256', $zh_body ), 'title' => '读者', 'body' => $zh_body, 'outline' => '[]', 'created_at' => '2026-12-05 11:00:00' );
$db->versions[] = array( 'course_id' => 5, 'page_id' => $page_a, 'language_code' => 'en-GB', 'body_hash' => hash( 'sha256', $en_gb_body ), 'title' => 'Reader (UK)', 'body' => $en_gb_body, 'outline' => '[]', 'created_at' => '2026-12-05 11:30:00' );
$learner_zh = $service->get_page( 5, $page_a, 9, 'zh-Hant' );
page_check( is_array( $learner_zh ) && $row_a['body'] === $learner_zh['body'] && 'en' === $learner_zh['language'] && true === $learner_zh['fallback'], 'a different script was served another script translation' );
$learner_en = $service->get_page( 5, $page_a, 9, 'en' );
page_check( is_array( $learner_en ) && $row_a['body'] === $learner_en['body'] && 'en' === $learner_en['language'] && false === $learner_en['fallback'], 'a source-language reader was served a regional source-language translation' );
$learner_en_gb = $service->get_page( 5, $page_a, 9, 'en-GB' );
page_check( is_array( $learner_en_gb ) && $en_gb_body === $learner_en_gb['body'] && 'en-GB' === $learner_en_gb['language'] && false === $learner_en_gb['fallback'], 'an exact regional translation was not served to its reader' );
page_check( 'Published title' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'zh-Hant' )['pages'][0]['title'], 'the structure crossed to another script' );
page_check( 'Published title' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'en' )['pages'][0]['title'], 'the structure served a regional source-language translation to a source reader' );
$learner_fr = $service->get_page( 5, $page_a, 9, 'fr' );
page_check( is_array( $learner_fr ) && $row_a['body'] === $learner_fr['body'] && 'en' === $learner_fr['language'] && true === $learner_fr['fallback'], 'a language without a translation did not fall back to the source' );
as_user( 0 );
$teaser_de = $service->get_page( 5, $page_a, 0, 'de' );
page_check( is_array( $teaser_de ) && 'Leser' === $teaser_de['title'] && 1 === $teaser_de['word_count'] && null === $teaser_de['body'] && false === $teaser_de['fallback'], 'a teaser did not carry the translated title' );
// The course read's structure follows the same choice.
$structure_de = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'de' );
page_check( 'Leser' === $structure_de['pages'][0]['title'] && 1 === $structure_de['pages'][0]['word_count'] && 1 === $structure_de['pages'][0]['reading_minutes'], 'the course read structure did not follow the published translation' );
page_check( 'Leitor' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'pt-BR' )['pages'][0]['title'], 'the exact regional structure read did not follow the translation' );
page_check( 'Published title' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'pt' )['pages'][0]['title'], 'a bare primary subtag picked a structure translation' );
page_check( 'Published title' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'fr' )['pages'][0]['title'], 'a structure read without a translation changed the title' );
page_check( 'Published title' === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false )['pages'][0]['title'], 'a structure read with no language changed the title' );
// A working translation is read by an editor with lang=xx, whatever its status.
$working_body = '<p>Entwurf.</p>';
$db->translations[ $page_a . ':de' ] = array( 'page_id' => $page_a, 'course_id' => 5, 'language_code' => 'de', 'title' => 'Leser (Entwurf)', 'body' => $working_body, 'body_hash' => hash( 'sha256', $working_body ), 'word_count' => 1, 'outline' => '[]', 'source_body_hash' => $row_a['body_hash'], 'status' => 'draft', 'updated_by' => 12, 'updated_at' => '2026-12-08 10:00:00' );
as_user( 7 );
$manager_de = $service->get_page( 5, $page_a, 7, 'de' );
page_check( is_array( $manager_de ) && $working_body === $manager_de['body'] && 'Leser (Entwurf)' === $manager_de['title'] && 'de' === $manager_de['language'] && false === $manager_de['fallback'] && 'draft' === $manager_de['state'] && true === $manager_de['differs_from_published'], 'an editor did not read the working translation with lang=de' );
as_user( 9 );
page_check( $de_body === $service->get_page( 5, $page_a, 9, 'de' )['body'], 'a learner saw the working translation instead of the published one' );
// A translator reads only the languages they are assigned, never another's draft.
$fr_body = '<p>Français.</p>';
$db->translations[ $page_a . ':fr' ] = array( 'page_id' => $page_a, 'course_id' => 5, 'language_code' => 'fr', 'title' => 'Lecteur', 'body' => $fr_body, 'body_hash' => hash( 'sha256', $fr_body ), 'word_count' => 1, 'outline' => '[]', 'source_body_hash' => $row_a['body_hash'], 'status' => 'draft', 'updated_by' => 13, 'updated_at' => '2026-12-08 11:00:00' );
$db->language_table = true;
$db->translator_languages = array( 12 => array( 'fr' ), 13 => array( 'de' ) );
IARF_LMS_Translation_Access::reset_cache();
$projection = new IARF_LMS_Course_Projection_Service();
page_check( method_exists( $projection, 'translation_target_languages' ) && array( 'fr' ) === $projection->translation_target_languages( 5, 12 ), 'the target languages of a translator are not exposed' );
page_check( array( 'de' ) === $projection->translation_target_languages( 5, 13 ), 'the other translator lost their language' );
// An invitee who may read the working text with only source_subtitles is
// admitted by the working read, though not as a target translator.
page_check( array( 'pt' ) === $projection->working_read_languages( 5, 27 ), 'an invitee with only source_subtitles was not admitted to the working read' );
page_check( array() === $projection->translation_target_languages( 5, 27 ), 'an invitee without the target capability became a target translator' );
$invited_read = $projection->resolve_read_source( (object) $db->courses[5], 27, '' );
page_check( is_array( $invited_read ) && true === $invited_read['can_read_working'] && false === $invited_read['can_translate'] && array( 'pt' ) === $invited_read['translation_languages'], 'resolve_read_source does not admit an invitee with only source_subtitles to the working read (without making them a translator)' );
as_user( 12 );
$leak = $service->get_page( 5, $page_a, 12, 'de' );
page_check( is_array( $leak ) && $db->pages[ $page_a ]['body'] === $leak['body'] && 'en' === $leak['language'] && true === $leak['fallback'], 'a translator read another language\'s draft through the page read' );
$db->grants[5] = array( 11, 12 );
$leak_view = $service->get_page( 5, $page_a, 12, 'de', 'working_draft' );
page_check( is_array( $leak_view ) && $db->pages[ $page_a ]['body'] === $leak_view['body'] && 'en' === $leak_view['language'], 'a translator read another language\'s draft through a granted preview' );
$own = $service->get_page( 5, $page_a, 12, 'fr' );
page_check( is_array( $own ) && $fr_body === $own['body'] && 'fr' === $own['language'] && false === $own['fallback'], 'a translator could not read their own working translation' );
as_user( 13 );
$own_de = $service->get_page( 5, $page_a, 13, 'de' );
page_check( is_array( $own_de ) && $working_body === $own_de['body'], 'a translator assigned two languages lost one of them' );
// A translator of one session reads that session's working text only. Another
// session's draft is never served: the published text is served, or nothing.
$GLOBALS['page_test_user_meta'] = array(
	31 => array(
		'iarf_translation_review_grants' => (string) json_encode(
			array(
				'v'      => 1,
				'grants' => array(
					array(
						'id'          => 'g0123456789ab',
						'language'    => 'fr',
						'role'        => 'editor',
						'scope'       => array( 'owner' => 'network', 'refs' => array( 'session.' . (int) $db->pages[ $page_a ]['syllabus_id'] ) ),
						'expires_at'  => null,
						'granted_by'  => 7,
						'granted_at'  => '2026-12-01T00:00:00Z',
						'granted_via' => 'person',
						'assignment'  => null,
						'note'        => '',
					),
				),
			)
		),
	),
);
require_once dirname( $root ) . '/review-v1/class-translation-review-v1.php';
IARF_Translation_Review_V1::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
// Page B moves to the second unit for these checks, and goes back afterwards.
$saved_unit_of_page_b = $db->pages[ $page_b ]['syllabus_id'];
$db->pages[ $page_b ]['syllabus_id'] = 11;
page_check( (int) $db->pages[ $page_a ]['syllabus_id'] !== (int) $db->pages[ $page_b ]['syllabus_id'], 'the two pages are in one session, so the session checks prove nothing' );
page_check( isset( $db->translations[ $page_a . ':fr' ] ), 'the fixture has no French text of the first page' );
as_user( 31 );
page_check( 1 === count( IARF_Translation_Review_V1::grants( 31 ) ), 'the session grant was not accepted, so the checks below would prove nothing' );
$own_fr = $service->get_page( 5, $page_a, 31, 'fr' );
page_check( is_array( $own_fr ) && $db->translations[ $page_a . ':fr' ]['body'] === $own_fr['body'], 'a translator could not read the French text of their own session' );
$own_source = $service->get_page( 5, $page_a, 31 );
page_check( is_array( $own_source ) && $db->pages[ $page_a ]['body'] === $own_source['body'], 'a translator could not read the source text of their own session' );
$other_drafts = array_values( array_filter( array( $db->pages[ $page_b ]['body'], $db->translations[ $page_b . ':fr' ]['body'] ?? null ), 'is_string' ) );
foreach ( array( '' => 'source', 'fr' => 'French', 'de' => 'German' ) as $asked => $label ) {
	$other = $service->get_page( 5, $page_b, 31, $asked );
	page_check( ! is_array( $other ) || ! in_array( $other['body'] ?? null, $other_drafts, true ), "a translator of another session read a draft of a session they do not hold ({$label} request)" );
}
$db->pages[ $page_b ]['syllabus_id'] = $saved_unit_of_page_b;
$GLOBALS['page_test_user_meta'] = array();
IARF_Translation_Review_V1::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
as_user( 9 );

as_user( 9 );
$learner_de = $service->get_page( 5, $page_a, 9, 'de' );
page_check( is_array( $learner_de ) && $de_body === $learner_de['body'], 'a learner saw the working translation instead of the published one' );
$db->language_table = false;
$db->translator_languages = array();
IARF_LMS_Translation_Access::reset_cache();
// A translation whose version row is missing is unavailable, like the source.
$db->versions = array_values( array_filter( $db->versions, static fn( $version ) => ! ( 'de' === $version['language_code'] && (int) $version['page_id'] === $page_a && 5 === (int) $version['course_id'] ) ) );
$missing_version = $service->get_page( 5, $page_a, 9, 'de' );
page_check( is_wp_error( $missing_version ) && 'page_version_unavailable' === $missing_version->get_error_code(), 'a missing translation version row was not 503' );
unset( $db->translations[ $page_a . ':de' ] );
as_user( 9 );
// A page deleted in the draft is still served from the snapshot.
as_user( 7 );
$service->delete_page( 5, $page_a, array( 'expected_revision' => $db->courses[5]['content_revision'] ), 7 );
page_check( page_error( $service->get_page( 5, $page_a, 7 ), 'page_not_found', 404 ), 'a manager still read a deleted working row' );
as_user( 9 );
page_check( $row_a['body'] === $service->get_page( 5, $page_a, 9 )['body'], 'a page deleted in the draft is not served from the snapshot' );
$db->versions = array();
page_check( page_error( $service->get_page( 5, $page_a, 9 ), 'page_version_unavailable', 503 ), 'a missing version row was not 503' );
// view=working_draft follows the course read's rule.
$db->courses[5]['status'] = 'draft';
page_check( page_error( $service->get_page( 5, $page_b, 9 ), 'page_not_found', 404 ), 'a withdrawn course served a learner' );
page_check( page_error( $service->get_page( 5, $page_b, 9, '', 'working_draft' ), 'preview_forbidden', 403 ), 'an ungranted learner previewed the draft' );
page_check( page_error( $service->get_page( 5, $page_b, 9, '', 'bogus' ), 'invalid_view', 400 ), 'an unknown view was not declined' );
as_user( 11 );
$preview = $service->get_page( 5, $page_b, 11, '', 'working_draft' );
page_check( is_array( $preview ) && 'draft' === $preview['state'] && '<p>First words.</p>' === $preview['body'], 'a granted preview did not read the working row' );
page_check( page_error( $service->get_page( 5, $page_b, 11 ), 'page_not_found', 404 ), 'a grantee read the draft without view=working_draft' );
$db->courses[5]['status'] = 'published';

// --- Structure for the course read --------------------------------------------------
$published_structure = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false );
page_check( array( 'pages' => array( array( 'id' => $page_a, 'syllabus_id' => 10, 'title' => 'Published title', 'sort_order' => 1, 'reading_minutes' => 1, 'word_count' => 9 ) ) ) === $published_structure, 'published readers do not get the snapshot structure' );
page_check( array( 'pages' => array() ) === $service->structure_for_read( (object) $db->courses[5], null, false, false ), 'a reader without a snapshot got working texts' );
page_check( array_key_exists( 'detached_pages', $service->structure_for_read( (object) $db->courses[5], null, true, true ) ), 'a working manager read lacks detached_pages' );
page_check( array( 'pages' => array() ) === $service->structure_for_read( (object) $db->courses[6], null, true, true ), 'the switch off did not give exactly { pages: [] }' );

// --- The switch off: 403 on write, 404 on read, empty list --------------------------
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array();
as_user( 7 );
page_check( page_error( $service->create_page( 5, 10, array( 'title' => 'x', 'expected_revision' => 1 ), 7 ), 'course_structure_disabled', 403 ), 'a write with the switch off is not 403' );
page_check( page_error( $service->get_page( 5, $page_b, 7 ), 'page_not_found', 404 ), 'a read with the switch off is not 404' );
page_check( array( 'pages' => array() ) === $service->list_pages( 5 )['structure'], 'the list with the switch off is not empty' );
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_enabled'] = '1';
page_check( is_array( $service->get_page( 5, $page_b, 7 ) ), 'the global switch did not turn texts on' );
unset( $GLOBALS['iarf_test_options']['iarf_lms_course_structure_enabled'] );
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array( 5 );

// --- Without the tables: 503 on write, nothing on read -------------------------------
$db->set_page_tables( false );
foreach ( array(
	$service->create_page( 5, 10, array( 'title' => 'x', 'expected_revision' => 1 ), 7 ),
	$service->save_page( 5, $page_b, array( 'title' => 'x', 'expected_revision' => 1 ), 7 ),
	$service->delete_page( 5, $page_b, array( 'expected_revision' => 1 ), 7 ),
	$service->reorder_pages( 5, 10, array( 'page_ids' => array(), 'expected_revision' => 1 ), 7 ),
) as $result ) {
	page_check( page_error( $result, 'course_structure_schema_unavailable', 503 ), 'a write without the tables is not 503' );
}
page_check( array( 'pages' => array() ) === $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false ), 'structure without the tables is not empty' );
page_check( page_error( $service->get_page( 5, $page_b, 7 ), 'page_not_found', 404 ), 'a read without the tables is not 404' );
$db->set_page_tables( true );

// --- Controller: statuses and the null body hash key ---------------------------------
as_user( 7 );
$controller = new IARF_LMS_Page_Controller( $service );
$revision   = $db->courses[5]['content_revision'];
$response   = $controller->create_page( new WP_REST_Request( array( 'id' => 5, 'syllabus_id' => 10 ), array(), array( 'title' => 'Via REST', 'expected_revision' => $revision, 'dry_run' => true ) ) );
page_check( $response instanceof WP_REST_Response && 200 === $response->status && true === $response->data['dry_run'], 'a dry-run create is not 200' );
$response = $controller->create_page( new WP_REST_Request( array( 'id' => 5, 'syllabus_id' => 10 ), array(), array( 'title' => 'Via REST', 'expected_revision' => $revision ) ) );
page_check( $response instanceof WP_REST_Response && 201 === $response->status, 'a create is not 201' );
$rest_page = $response->data;
$response  = $controller->update_page( new WP_REST_Request( array( 'id' => 5, 'page_id' => $rest_page['id'] ), array(), array( 'body' => '<p>Hello</p>', 'expected_body_hash' => null, 'expected_revision' => $rest_page['content_revision'] ) ) );
page_check( $response instanceof WP_REST_Response && 200 === $response->status && '<p>Hello</p>' === $response->data['body'], 'a JSON null expected_body_hash was lost' );
// The read takes lang, as the course read does, and language as its alias (lang wins).
$read_lang = static function ( array $query ) use ( $controller, $rest_page ) {
	$read = $controller->get_page( new WP_REST_Request( array( 'id' => 5, 'page_id' => $rest_page['id'] ), $query ) );
	return $read instanceof WP_REST_Response ? $read->data['fallback'] : null;
};
page_check( true === $read_lang( array( 'lang' => 'de' ) ) && false === $read_lang( array( 'lang' => 'en-US' ) ), 'the page read does not take lang' );
page_check( true === $read_lang( array( 'language' => 'de' ) ) && false === $read_lang( array( 'lang' => 'en-US', 'language' => 'de' ) ), 'language is not an alias of lang, or it wins over lang' );
$response = $controller->delete_page( new WP_REST_Request( array( 'id' => 5, 'page_id' => $rest_page['id'] ), array( 'expected_revision' => (string) $response->data['content_revision'] ) ) );
page_check( $response instanceof WP_REST_Response && true === $response->data['deleted'], 'a DELETE with expected_revision in the query string failed' );
$schema = $controller->get_schema( new WP_REST_Request() );
page_check( 1 === $schema->data['vocabulary']['version'] && 262144 === $schema->data['limits']['max_bytes'] && in_array( 'empty_heading', $schema->data['checks'], true ) && 220 === $schema->data['reading_minutes_rule']['words_per_minute'], 'the schema read shape differs' );

// --- Text figures (P6): the save rule and the read transform ------------------------
IARF_Media_Registry::$objects[12] = array( 'id' => 80, 'state' => 'ready', 'mime_type' => 'image/jpeg', 'viewers' => array( 0, 7, 9, 11, 12, 13 ) );
IARF_Media_Registry::$objects[15] = array( 'id' => 81, 'state' => 'ready', 'mime_type' => 'image/svg+xml', 'viewers' => array( 7 ) );
IARF_Media_Registry::$objects[16] = array( 'id' => 82, 'state' => 'ready', 'mime_type' => 'image/gif', 'viewers' => array( 0, 7, 9 ), 'profiles' => array( 'original' ) );
$db->figure_attachments = array( 12, 15, 16 );
as_user( 7 );
$figure_revision = (int) $db->courses[5]['content_revision'];
$unknown_figure  = $service->create_page( 5, 10, array( 'title' => 'Bad figure', 'body' => '<p>a</p><figure class="iarf-figure"><img data-iarf-attachment-id="99" alt="x"></figure>', 'expected_revision' => $figure_revision ), 7 );
page_check( page_error( $unknown_figure, 'page_figure_unknown', 422 ) && 'body > figure[1] > img[1]' === $unknown_figure->get_error_data()['path'] && 99 === $unknown_figure->get_error_data()['attachment_id'], 'an unknown figure id was not refused at its path' );
page_check( ! isset( $db->pages[ $unknown_figure->get_error_data()['attachment_id'] ] ), 'a refused figure wrote a page' );
$figure_body = '<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="12" alt="A river"><figcaption>At dusk</figcaption></figure><figure class="iarf-figure"><img data-iarf-attachment-id="15" alt="Diagram"></figure><figure class="iarf-figure"><img data-iarf-attachment-id="16" alt="Motion"></figure>';
$figure_page = $service->create_page( 5, 10, array( 'title' => 'Figures', 'body' => $figure_body, 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
page_check( is_array( $figure_page ) && $figure_body === $db->pages[ $figure_page['id'] ]['body'], 'a body with known figures was not stored as sent' );
$no_alt = $service->create_page( 5, 10, array( 'title' => 'No alt', 'body' => '<figure class="iarf-figure"><img data-iarf-attachment-id="12"></figure>', 'expected_revision' => (int) $db->courses[5]['content_revision'], 'dry_run' => true ), 7 );
page_check( is_array( $no_alt ) && array( 'image_without_alt' ) === array_column( $no_alt['checks'], 'code' ) && 'body > figure[1] > img[1]' === $no_alt['checks'][0]['anchor'], 'a source save did not report image_without_alt at the image path' );
$figure_working = $service->get_page( 5, $figure_page['id'], 7 );
page_check( false !== strpos( $figure_working['body'], 'src="https://media.test/80/large"' ) && false !== strpos( $figure_working['body'], 'data-iarf-full-src="https://media.test/80/original"' ), 'a working figure was not signed' );
page_check( false !== strpos( $figure_working['body'], 'width="1024"' ) && false !== strpos( $figure_working['body'], 'height="683"' ) && false !== strpos( $figure_working['body'], 'loading="lazy"' ) && false !== strpos( $figure_working['body'], 'decoding="async"' ) && false !== strpos( $figure_working['body'], 'data-iarf-media-kind="image"' ), 'a working figure lacks its size, loading or kind' );
page_check( false !== strpos( $figure_working['body'], 'src="https://media.test/81/original"' ) && false !== strpos( $figure_working['body'], 'data-iarf-media-kind="diagram"' ), 'an SVG figure was not served as the original diagram' );
page_check( false !== strpos( $figure_working['body'], 'src="https://media.test/82/original"' ) && false !== strpos( $figure_working['body'], 'data-iarf-media-kind="image"' ), 'a figure without a ready large profile was not served from its original' );
page_check( hash( 'sha256', $figure_body ) === $figure_working['body_hash'] && false === strpos( $db->pages[ $figure_page['id'] ]['body'], 'src=' ), 'the read transform reached the stored body or its hash' );
// The published read: the learner gets figure 12, not the worker-only 15.
$figure_published_body = $figure_body;
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][] = array( 'id' => $figure_page['id'], 'syllabus_id' => 10, 'title' => 'Figures', 'sort_order' => 2, 'body_hash' => hash( 'sha256', $figure_published_body ), 'word_count' => 4, 'translations' => array() );
$db->versions[] = array( 'course_id' => 5, 'page_id' => $figure_page['id'], 'language_code' => 'en', 'body_hash' => hash( 'sha256', $figure_published_body ), 'title' => 'Figures', 'body' => $figure_published_body, 'outline' => '[]', 'created_at' => '2026-12-05 12:00:00' );
as_user( 9 );
$figure_learner = $service->get_page( 5, $figure_page['id'], 9 );
page_check( is_array( $figure_learner ) && false !== strpos( $figure_learner['body'], 'src="https://media.test/80/large"' ) && false === strpos( $figure_learner['body'], 'media.test/81/' ), 'a learner did not get exactly the published figures' );
page_check( false !== strpos( $figure_learner['body'], 'data-iarf-missing="1"' ) && hash( 'sha256', $figure_published_body ) === $figure_learner['body_hash'], 'an unseen published figure was not marked missing, or the hash moved' );
// A figure that is gone from the registry is marked missing rather than addressed.
$gone_body = '<figure class="iarf-figure"><img data-iarf-attachment-id="14" alt="Gone"></figure>';
IARF_LMS_Publication_Service::$snapshots[5]['structure']['pages'][1]['body_hash'] = hash( 'sha256', $gone_body );
$db->versions[] = array( 'course_id' => 5, 'page_id' => $figure_page['id'], 'language_code' => 'en', 'body_hash' => hash( 'sha256', $gone_body ), 'title' => 'Figures', 'body' => $gone_body, 'outline' => '[]', 'created_at' => '2026-12-05 12:30:00' );
$figure_gone = $service->get_page( 5, $figure_page['id'], 9 );
page_check( is_array( $figure_gone ) && false !== strpos( $figure_gone['body'], 'data-iarf-missing="1"' ) && false === strpos( $figure_gone['body'], 'src=' ), 'a deleted object was not marked missing' );
// The working translation carries its own signed figures.
$translated_figure = '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="Fluss"></figure>';
$db->translations[ $figure_page['id'] . ':de' ] = array( 'page_id' => $figure_page['id'], 'course_id' => 5, 'language_code' => 'de', 'title' => 'Abbildungen', 'body' => $translated_figure, 'body_hash' => hash( 'sha256', $translated_figure ), 'word_count' => 1, 'outline' => '[]', 'source_body_hash' => hash( 'sha256', $figure_body ), 'status' => 'draft', 'updated_by' => 7, 'updated_at' => '2026-12-08 12:00:00' );
as_user( 7 );
$figure_translation = $service->get_page( 5, $figure_page['id'], 7, 'de' );
page_check( is_array( $figure_translation ) && 'de' === $figure_translation['language'] && false !== strpos( $figure_translation['body'], 'src="https://media.test/80/large"' ) && hash( 'sha256', $translated_figure ) === $figure_translation['body_hash'], 'a working translation was not signed or its hash moved' );
unset( $db->translations[ $figure_page['id'] . ':de' ] );
as_user( 9 );

echo "LMS page service: {$checks} checks passed.\n";
