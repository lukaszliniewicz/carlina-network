<?php
/**
 * Course sections (P7 contract: storage, membership, the structure write,
 * heading translations, published reads and the loss guard).
 *
 * An in-memory $wpdb built on the SQL-aware lifecycle adapter; the real section
 * service, page service, lifecycle transaction, revision store and the real
 * syllabus reorder endpoint (its controller and contract, with a stub writer).
 *
 *   php ../tests/lms_course_section_service_test.php     (from frontend/)
 */

declare(strict_types=1);

if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';

$GLOBALS['iarf_test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 5 ) );
$GLOBALS['test_user']         = 0;
$GLOBALS['test_actions']      = array();

if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); } }
if ( ! function_exists( 'user_can' ) ) { function user_can( $user_id, $capability ) { return 1 === (int) $user_id; } }
if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( $capability ) { return 1 === (int) $GLOBALS['test_user']; } }
if ( ! function_exists( 'get_user_meta' ) ) { function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['test_meta'][(int) $user_id][ $key ] ?? ''; } }
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return (int) $GLOBALS['test_user']; } }
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return (int) $GLOBALS['test_user'] > 0; } }
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['test_actions'][] = array( $hook, $args, (bool) $GLOBALS['wpdb']->transaction_open );
	}
}
// No callback of the site refuses a course's content.
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $hook, $value, ...$args ) { return $value; } }
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $GLOBALS['iarf_test_options'][ $name ] ?? $default; } }
if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); } }
if ( ! function_exists( 'rest_ensure_response' ) ) { function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); } }
if ( ! function_exists( 'rest_url' ) ) { function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); } }

class WP_REST_Response {
	public $data;
	public $status = 200;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function set_status( $status ) { $this->status = (int) $status; }
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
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
class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) {
		$code = strtolower( str_replace( '_', '-', trim( (string) $code ) ) );
		if ( '' === $code ) return 'und';
		return preg_match( '/^[a-z]{2,8}(-[a-z0-9]{1,8})*$/D', $code ) ? $code : '';
	}
}
class IARF_LMS_Publication_Service {
	public static $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ (int) $course_id ] ?? null; }
}
class IARF_LMS_Permalink_Service {
	public static function resolve_course( $identifier ) { return null; }
	public static function course_url( $course, $context = '', $item = null ) { return 'https://example.test/courses/' . (int) $course->id; }
}

class Section_Service_Test_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
	public $courses      = array();
	public $syllabus     = array();
	public $sections     = array();
	public $settings     = array();
	public $headings     = array();
	public $revisions    = array();
	public $languages    = array();
	public $pages        = array();
	public $page_translations = array();
	public $fail_completion_read = false;
	public $localizations = array();
	public $course_languages = array();
	public $language_assignments = array();
	public $attachments  = array();
	public $page_tables  = true;
	public $section_tables = true;
	public $available_column = false;
	public $translation_tables = true;
	public $translator_languages = array();
	public $language_table = false;
	public $insert_id    = 0;
	public $fail         = '';
	public $outside_writes = 0;
	public $unlocked_reads = 0;
	private $preimage    = null;
	public $next_section = 100;

	public function __construct() {
		parent::__construct();
		$this->engines['wp_iarf_lms_pages']                 = 'InnoDB';
		$this->engines['wp_iarf_lms_page_versions']         = 'InnoDB';
		$this->engines['wp_iarf_lms_page_translations']     = 'InnoDB';
		$this->engines['wp_iarf_lms_sections']              = 'InnoDB';
		$this->engines['wp_iarf_lms_unit_settings']         = 'InnoDB';
		$this->engines['wp_iarf_lms_section_translations']  = 'InnoDB';
	}
	public function set_section_tables( bool $present ): void {
		$this->section_tables = $present;
		foreach ( array( 'iarf_lms_sections', 'iarf_lms_unit_settings', 'iarf_lms_section_translations' ) as $suffix ) {
			if ( $present ) $this->engines[ 'wp_' . $suffix ] = 'InnoDB';
			else unset( $this->engines[ 'wp_' . $suffix ] );
		}
		IARF_LMS_Course_Structure_Schema::reset_cache();
	}
	private function state(): array { return array( $this->courses, $this->syllabus, $this->sections, $this->settings, $this->headings, $this->revisions, $this->next_section ); }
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
		if ( str_starts_with( $sql, 'DELETE FROM ' ) ) {
			$prepared = $this->consume( $sql );
			$this->last_error = '';
			if ( ! $this->transaction_open ) ++$this->outside_writes;
			if ( 'delete' === $this->fail ) return false;
			$t = $prepared['prepared'];
			$b = $prepared['bindings'];
			$removed = 0;
			if ( str_contains( $t, 'iarf_lms_section_translations' ) && str_contains( $t, 'section_id IN' ) ) {
				$ids = array_map( 'intval', array_slice( $b, 1 ) );
				foreach ( $this->headings as $key => $row ) {
					if ( in_array( (int) $row['section_id'], $ids, true ) ) { unset( $this->headings[ $key ] ); ++$removed; }
				}
				return $removed;
			}
			if ( str_contains( $t, 'iarf_lms_sections' ) && str_contains( $t, 'id IN' ) ) {
				$ids = array_map( 'intval', array_slice( $b, 2 ) );
				foreach ( $this->sections as $id => $row ) {
					if ( in_array( (int) $id, $ids, true ) && (int) $row['course_id'] === (int) $b[1] ) { unset( $this->sections[ $id ] ); ++$removed; }
				}
				return $removed;
			}
			if ( str_contains( $t, 'iarf_lms_unit_settings' ) && str_contains( $t, 'syllabus_id IN' ) ) {
				$ids = array_map( 'intval', array_slice( $b, 2 ) );
				foreach ( $this->settings as $id => $row ) {
					if ( in_array( (int) $id, $ids, true ) && (int) $row['course_id'] === (int) $b[1] ) { unset( $this->settings[ $id ] ); ++$removed; }
				}
				return $removed;
			}
			throw new RuntimeException( 'Unexpected DELETE: ' . $t );
		}
		$result = parent::query( $sql );
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql && ! $this->transaction_open && null !== $this->preimage ) {
			list( $this->courses, $this->syllabus, $this->sections, $this->settings, $this->headings, $this->revisions, $this->next_section ) = $this->preimage;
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
			if ( ! $this->page_tables && preg_match( '/iarf_lms_page(s|_versions)$/', $table ) ) return null;
			if ( ! $this->translation_tables && str_ends_with( $table, 'iarf_lms_page_translations' ) ) return null;
			if ( ! $this->section_tables && preg_match( '/iarf_lms_(sections|unit_settings|section_translations)$/', $table ) ) return null;
			return $table;
		}
		if ( str_starts_with( $t, 'SHOW COLUMNS FROM' ) && 'available_at' === ( $b[0] ?? null ) ) return $this->available_column ? 'available_at' : null;
		if ( str_starts_with( $t, 'SELECT content_revision FROM wp_iarf_lms_courses' ) ) return (string) $this->courses[ (int) $b[0] ]['content_revision'];
		if ( str_starts_with( $t, 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND language_code = %s' ) ) {
			return (string) ( in_array( $b[2], $this->languages[ (int) $b[1] ] ?? array(), true ) ? 1 : 0 );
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
		} elseif ( str_starts_with( $t, 'SELECT * FROM wp_iarf_lms_courses WHERE id = %d LIMIT 1' ) ) {
			$row = $this->courses[ (int) $b[0] ] ?? null;
		} elseif ( str_starts_with( $t, 'SELECT translator_user_id,reviewer_user_id FROM' ) ) {
			$row = $this->language_assignments[ (int) $b[0] . ':' . (string) $b[1] ] ?? array( 'translator_user_id' => 0, 'reviewer_user_id' => 0 );
		} elseif ( str_starts_with( $t, 'SELECT id, created_at FROM %i WHERE course_id = %d AND revision_state = %s' ) ) {
			foreach ( array_reverse( $this->revisions ) as $revision ) {
				if ( (int) $revision['course_id'] === (int) $b[1] && $revision['revision_state'] === $b[2] ) {
					$row = $revision;
					break;
				}
			}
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
		if ( ARRAY_A === $output && str_starts_with( $t, 'SELECT id,parent_id FROM' ) ) {
			$entity_rows = array();
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $b[0] ) $entity_rows[] = array( 'id' => (int) $unit['id'], 'parent_id' => (int) $unit['parent_id'] );
			usort( $entity_rows, static fn( $l, $r ) => $l['id'] <=> $r['id'] );
			return $entity_rows;
		}
		if ( ARRAY_A === $output && str_starts_with( $t, 'SELECT id,syllabus_id FROM' ) ) {
			$entity_rows = array();
			foreach ( $this->attachments as $attachment ) if ( (int) $attachment['course_id'] === (int) $b[0] ) $entity_rows[] = array( 'id' => (int) $attachment['id'], 'syllabus_id' => (int) $attachment['syllabus_id'] );
			usort( $entity_rows, static fn( $l, $r ) => $l['id'] <=> $r['id'] );
			return $entity_rows;
		}
		if ( str_starts_with( $t, 'SELECT id FROM %i WHERE course_id = %d AND parent_id = 0' ) ) {
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $b[1] && 0 === (int) $unit['parent_id'] ) $rows[] = $unit;
			usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		} elseif ( str_starts_with( $t, 'SELECT id, title, description FROM %i WHERE course_id = %d ORDER BY id ASC' ) ) {
			if ( 'sections' === $this->fail ) { $this->last_error = 'read failure'; return null; }
			foreach ( $this->sections as $section ) if ( (int) $section['course_id'] === (int) $b[1] ) $rows[] = $section;
			usort( $rows, static fn( $l, $r ) => (int) $l['id'] <=> (int) $r['id'] );
		} elseif ( str_starts_with( $t, 'SELECT syllabus_id, section_id, no_meeting' ) ) {
			foreach ( $this->settings as $setting ) if ( (int) $setting['course_id'] === (int) $b[1] ) $rows[] = $setting;
			usort( $rows, static fn( $l, $r ) => (int) $l['syllabus_id'] <=> (int) $r['syllabus_id'] );
		} elseif ( str_starts_with( $t, 'SELECT id, syllabus_id, title, sort_order, word_count FROM %i WHERE course_id = %d ORDER BY' ) ) {
			foreach ( $this->pages as $page ) if ( (int) $page['course_id'] === (int) $b[1] ) $rows[] = $page;
			usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		} elseif ( str_starts_with( $t, 'SELECT t.section_id, t.title, t.description, t.status, t.updated_at FROM %i t INNER JOIN %i c' ) ) {
			foreach ( $this->headings as $heading ) {
				$section = $this->sections[ (int) $heading['section_id'] ] ?? null;
				if ( ! $section || (int) $section['course_id'] !== (int) $b[2] || $heading['language_code'] !== $b[3] ) continue;
				$rows[] = $heading;
			}
			usort( $rows, static fn( $l, $r ) => (int) $l['section_id'] <=> (int) $r['section_id'] );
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
				$translation = $this->page_translations[ (int) $page['id'] . ':' . $b[0] ] ?? null;
				$rows[] = array( 'title' => (string) ( $page['title'] ?? '' ), 'body' => (string) ( $page['body'] ?? '' ), 'body_hash' => (string) ( $page['body_hash'] ?? '' ), 'translation_status' => $translation['status'] ?? null, 'source_body_hash' => $translation['source_body_hash'] ?? null );
			}
			return $rows;
		} elseif ( str_contains( $t, 'iarf_lms_sections s' ) ) {
			if ( $this->fail_completion_read ) { $this->last_error = 'read failure'; return null; }
			foreach ( $this->sections as $section ) {
				if ( (int) $section['course_id'] !== (int) $b[1] ) continue;
				$translation = $this->headings[ (int) $section['id'] . ':' . $b[0] ] ?? null;
				$rows[] = array( 'title' => (string) ( $section['title'] ?? '' ), 'description' => (string) ( $section['description'] ?? '' ), 'translation_status' => $translation['status'] ?? null );
			}
			return $rows;
		} elseif ( str_starts_with( $t, 'SELECT language_code FROM wp_iarf_lms_course_languages' ) ) {
			foreach ( (array) ( $this->languages[ (int) $b[0] ] ?? array() ) as $code ) $rows[] = array( 'language_code' => $code );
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
			return array_values( (array) ( $this->languages[ (int) $p['bindings'][0] ] ?? array() ) );
		}
		if ( str_starts_with( $p['sql'], 'SELECT language_code FROM' ) && str_contains( $p['sql'], 'translator_user_id = %d' ) ) {
			if ( ! $this->language_table ) return array();
			$offset = str_starts_with( $p['sql'], 'SELECT language_code FROM %i' ) ? 1 : 0;
			return array_values( (array) ( $this->translator_languages[ (int) $p['bindings'][ $offset + 1 ] ] ?? array() ) );
		}
		if ( str_starts_with( $p['sql'], 'SELECT syllabus_id FROM %i WHERE course_id = %d' ) ) {
			$ids = array();
			foreach ( $this->settings as $setting ) if ( (int) $setting['course_id'] === (int) $p['bindings'][1] ) $ids[] = (string) $setting['syllabus_id'];
			return $ids;
		}
		throw new RuntimeException( 'Unexpected get_col: ' . $p['sql'] );
	}

	public function insert( $table, $data, $format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( 'insert' === $this->fail ) return false;
		if ( str_ends_with( $table, 'iarf_lms_sections' ) ) {
			$id                    = $this->next_section++;
			$this->sections[ $id ] = array( 'id' => $id ) + $data;
			$this->insert_id       = $id;
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_unit_settings' ) ) {
			$this->settings[ (int) $data['syllabus_id'] ] = $data;
			$this->insert_id = (int) $data['syllabus_id'];
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_section_translations' ) ) {
			$this->headings[ $data['section_id'] . ':' . $data['language_code'] ] = $data;
			$this->insert_id = (int) $data['section_id'];
			return 1;
		}
		throw new RuntimeException( 'Unexpected insert into ' . $table );
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( 'update' === $this->fail ) return false;
		if ( str_ends_with( $table, 'iarf_lms_sections' ) ) {
			$id = (int) $where['id'];
			if ( ! isset( $this->sections[ $id ] ) || (int) $this->sections[ $id ]['course_id'] !== (int) $where['course_id'] ) return 0;
			$this->sections[ $id ] = array_merge( $this->sections[ $id ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_unit_settings' ) ) {
			$id = (int) $where['syllabus_id'];
			if ( ! isset( $this->settings[ $id ] ) ) return 0;
			$this->settings[ $id ] = array_merge( $this->settings[ $id ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_section_translations' ) ) {
			$key = $where['section_id'] . ':' . $where['language_code'];
			if ( ! isset( $this->headings[ $key ] ) ) return 0;
			$this->headings[ $key ] = array_merge( $this->headings[ $key ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_course_languages' ) ) {
			$key = (int) $where['course_id'] . ':' . $where['language_code'];
			$this->course_languages[ $key ] = array_merge(
				isset( $this->course_languages[ $key ] ) ? $this->course_languages[ $key ] : array( 'course_id' => (int) $where['course_id'], 'language_code' => $where['language_code'] ),
				$data
			);
			return 1;
		}
		throw new RuntimeException( 'Unexpected update of ' . $table );
	}

	public function delete( $table, $where, $format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( 'delete' === $this->fail ) return false;
		if ( str_ends_with( $table, 'iarf_lms_unit_settings' ) ) {
			$id = (int) $where['syllabus_id'];
			if ( ! isset( $this->settings[ $id ] ) ) return 0;
			unset( $this->settings[ $id ] );
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_sections' ) ) {
			$id = (int) $where['id'];
			if ( ! isset( $this->sections[ $id ] ) || (int) $this->sections[ $id ]['course_id'] !== (int) $where['course_id'] ) return 0;
			unset( $this->sections[ $id ] );
			return 1;
		}
		if ( str_ends_with( $table, 'iarf_lms_section_translations' ) ) {
			if ( ! array_key_exists( 'language_code', $where ) ) {
				$removed = 0;
				foreach ( $this->headings as $key => $row ) {
					if ( (int) $row['section_id'] !== (int) $where['section_id'] ) continue;
					unset( $this->headings[ $key ] );
					++$removed;
				}
				return $removed;
			}
			$key = $where['section_id'] . ':' . $where['language_code'];
			if ( ! isset( $this->headings[ $key ] ) ) return 0;
			unset( $this->headings[ $key ] );
			return 1;
		}
		throw new RuntimeException( 'Unexpected delete from ' . $table );
	}
}

$root   = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $root . '/services/class-syllabus-contract.php';
require_once $root . '/services/class-access-policy.php';
require_once $root . '/services/class-course-preview-grant-repository.php';
require_once $root . '/services/class-course-preview-service.php';
require_once $root . '/services/class-course-projection-service.php';
require_once $root . '/services/class-page-normalizer.php';
require_once $root . '/services/class-page-translation-service.php';
require_once $root . '/services/class-section-service.php';
require_once $root . '/services/class-page-service.php';
require_once $root . '/services/class-publication-translation-loss-guard.php';
require_once $root . '/api/class-syllabus-controller.php';
require_once $root . '/api/class-structure-controller.php';

$checks = 0;
function section_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function section_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}
function section_actions(): array {
	return array_values( array_filter( $GLOBALS['test_actions'], static fn( $action ) => 'iarf_lms_course_revision_advanced' === $action[0] ) );
}
function as_user( int $user ): void { $GLOBALS['test_user'] = $user; }
function section_ids( array $block ): array {
	return array_map( static fn( $entry ) => $entry['id'], $block['sections'] );
}
function section_block_title( array $block, int $id ): string {
	foreach ( $block['sections'] as $entry ) if ( $entry['id'] === $id ) return $entry['title'];
	return '';
}

/**
 * The old reorder endpoint's effect on a section: it moves rows' sort_order and
 * touches nothing else. Driven through the real controller and contract below.
 */
function old_reorder( Section_Service_Test_DB $db, int $course_id, array $item_ids ) {	$course_service = new class( $db ) {
		public function __construct( private $db ) {}
		public function get_syllabus_write_snapshot( $course_id ) {
			$items = array();
			foreach ( $this->db->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $course_id ) $items[] = $unit;
			usort( $items, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
			return array( 'items' => $items, 'course_materials' => array(), 'revision_attachments' => array() );
		}
		public function get_course_record( $course_id ) { return (object) $this->db->courses[ (int) $course_id ]; }
		public function get_syllabus_warnings() { return array(); }
		public function update_syllabus( $course_id, $items, $materials, $expected_revision = null ) {
			unset( $materials );
			$sort = 0;
			foreach ( $items as $item ) {
				$id = (int) ( $item['id'] ?? 0 );
				if ( $id > 0 && isset( $this->db->syllabus[ $id ] ) ) $this->db->syllabus[ $id ]['sort_order'] = $sort;
				++$sort;
			}
			++$this->db->courses[ (int) $course_id ]['content_revision'];
			return array( 'created_ids' => array(), 'content_revision' => $this->db->courses[ (int) $course_id ]['content_revision'] );
		}
	};
	$controller = new IARF_LMS_Syllabus_Controller(
		$course_service,
		null,
		static fn() => true,
		static fn() => new WP_Error( 'x', 'x' ),
		static fn( $course_id ) => true
	);
	$request = new WP_REST_Request( array( 'id' => $course_id ), array(), array(
		'expected_revision' => $db->courses[ $course_id ]['content_revision'],
		'item_ids'          => $item_ids,
	) );
	return $controller->reorder_syllabus( $request );
}

/**
 * The old syllabus path's delete: the row goes and its siblings are repacked.
 * Nothing else is touched, which is the point of these section tests.
 */
function old_delete_unit( Section_Service_Test_DB $db, int $course_id, int $unit_id ) {
	unset( $db->syllabus[ $unit_id ] );
	$rows = array();
	foreach ( $db->syllabus as $row ) if ( (int) $row['course_id'] === $course_id && 0 === (int) $row['parent_id'] ) $rows[] = $row;
	usort( $rows, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
	foreach ( $rows as $index => $row ) $db->syllabus[ (int) $row['id'] ]['sort_order'] = $index;
	++$db->courses[ $course_id ]['content_revision'];
}

// Reuse this fixture and helpers without running the standalone cases.
if ( defined( 'IARF_SECTION_FIXTURE_ONLY' ) && IARF_SECTION_FIXTURE_ONLY ) return;

$db = new Section_Service_Test_DB();
$GLOBALS['wpdb'] = $db;
$db->courses[5] = array( 'id' => 5, 'title' => 'Course C', 'status' => 'published', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 50, 'publication_state' => 'published', 'sync_state' => 'idle' );
$db->courses[6] = array( 'id' => 6, 'title' => 'Other', 'status' => 'draft', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 1, 'published_revision_id' => 0, 'publication_state' => 'draft', 'sync_state' => 'idle' );
// Seven units of test course C, in outline order.
$unit_titles = array( 1 => 'Foundations', 2 => 'Reading the sources', 3 => 'Ritual', 4 => 'Practice', 5 => 'Chant', 6 => 'Recap', 7 => 'Question hour' );
foreach ( $unit_titles as $id => $title ) {
	$db->syllabus[ 10 + $id ] = array( 'id' => 10 + $id, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => $id - 1, 'title' => $title, 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
}
$db->syllabus[90] = array( 'id' => 90, 'course_id' => 6, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'Foreign', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
$units = array( 11, 12, 13, 14, 15, 16, 17 );
$db->languages[5] = array( 'de', 'fr' );
$service = new IARF_LMS_Section_Service();
as_user( 7 );

// --- Nothing yet: today's shape, and reads stay exact -------------------------------
$course = (object) $db->courses[5];
section_check( array( 'sections' => array(), 'no_meeting' => array(), 'available_at' => array(), 'empty_sections' => array() ) === $service->working_block( $course, true ), 'an empty course does not read as three empty lists' );
section_check( array( 'pages' => array(), 'sections' => array(), 'no_meeting' => array(), 'available_at' => array() ) === ( new IARF_LMS_Page_Service() )->structure_for_read( $course, null, true, false ), 'a non-manager read gained empty_sections' );
$db->set_section_tables( false );
IARF_LMS_Course_Structure_Schema::reset_cache();
section_check( array( 'pages' => array(), 'detached_pages' => array() ) === ( new IARF_LMS_Page_Service() )->structure_for_read( $course, null, true, true ) && array() === $service->working_block( $course, true ), 'a version-2 site does not read exactly as before' );
$db->set_section_tables( true );

// --- A structure save creates two sections, membership and a no-meeting unit --------
$before = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$saved = $service->save_structure( 5, array(
	'sections' => array(
		array( 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => 3,
), 7 );
section_check( is_array( $saved ) && 4 === $saved['content_revision'] && false === $saved['dry_run'], 'a structure save did not advance the revision once' );
$module_one = $saved['structure']['sections'][0]['id'];
$module_two = $saved['structure']['sections'][1]['id'];
section_check( array( 'Module 1', 'Module 2' ) === array_column( $saved['structure']['sections'], 'title' ), 'the saved sections differ' );
section_check( array( 11, 12, 13, 14 ) === $saved['structure']['sections'][0]['unit_ids'] && array( 15, 16, 17 ) === $saved['structure']['sections'][1]['unit_ids'], 'membership differs' );
section_check( array( 17 ) === $saved['structure']['no_meeting'] && array() === $saved['checks'], 'no_meeting or checks differ' );
section_check( array( array( 'iarf_lms_course_revision_advanced', array( 5, 4 ), false ) ) === section_actions(), 'the revision action did not fire once, after commit' );
section_check( 0 === $db->outside_writes && 0 === $db->unlocked_reads, 'a write or locking read ran outside the transaction' );
section_check( array( 0, 1, 2, 3, 4, 5, 6 ) === array_map( static fn( $unit ) => $db->syllabus[ $unit ]['sort_order'], $units ), 'a structure save changed unit order' );
section_check( 1 === (int) $db->settings[17]['no_meeting'] && $module_two === (int) $db->settings[17]['section_id'], 'the no-meeting unit was not stored with its section' );

// --- A save with no change writes nothing and keeps the revision --------------------
$before = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$noop = $service->save_structure( 5, array(
	'sections' => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => 4,
), 7 );
section_check( is_array( $noop ) && 4 === $noop['content_revision'] && false === $noop['dry_run'] && $before === $db->fingerprint() && array() === section_actions() && 4 === (int) $db->courses[5]['content_revision'], 'an unchanged structure save moved the revision, wrote or fired the action' );

// The server stores the mark and never alters or drops a unit that has a date;
// "cannot hide a meeting" is the reading side's rule.
$db->syllabus[16]['start_date'] = '2026-12-12 18:00:00';
$dated = $service->save_structure( 5, array(
	'sections'   => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting' => array( 16, 17 ),
	'expected_revision' => 4,
), 7 );
section_check( is_array( $dated ) && array( 16, 17 ) === $dated['structure']['no_meeting'] && '2026-12-12 18:00:00' === $db->syllabus[16]['start_date'], 'a dated unit on the no-meeting list was dropped, altered or not stored' );
$kept_marks = $service->save_structure( 5, array(
	'sections'   => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
), 7 );
// An absent no_meeting list leaves the marks as they are; the marks written above
// were [16, 17], so both survive a save that does not mention them.
section_check( is_array( $kept_marks ) && array( 16, 17 ) === $kept_marks['structure']['no_meeting'], 'an absent no_meeting list cleared the marks' );
$service->save_structure( 5, array(
	'sections'   => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting' => array( 17 ),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
), 7 );
$db->syllabus[16]['start_date'] = null;

// --- A dry run writes nothing, even during a publication ---------------------------
$db->revisions[] = array( 'id' => 60, 'course_id' => 5, 'revision_state' => 'candidate', 'created_at' => '2026-12-06 10:15:00' );
$before = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$dry = $service->save_structure( 5, array(
	'sections' => array(
		array( 'id' => $module_one, 'title' => 'Module 1 (revised)', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
	'dry_run'           => true,
), 7 );
section_check( is_array( $dry ) && true === $dry['dry_run'] && (int) $db->courses[5]['content_revision'] === $dry['content_revision'] && 'Module 1 (revised)' === $dry['structure']['sections'][0]['title'], 'the dry run shape differs' );
section_check( $before === $db->fingerprint() && array() === section_actions(), 'a dry run wrote or fired the action' );

// --- Errors ------------------------------------------------------------------------
$blocked = $service->save_structure( 5, array( 'sections' => array(), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( section_error( $blocked, 'publication_candidate_active', 409 ) && '2026-12-06T10:15:00Z' === $blocked->get_error_data()['since'] && 60 === $blocked->get_error_data()['revision_id'], 'a save during a publication is not 409 with since and revision_id' );
$supersede_from = (int) $db->courses[5]['content_revision'];
$superseding = $service->save_structure( 5, array( 'sections' => array(), 'expected_revision' => $supersede_from, 'supersede_candidate' => true ), 7 );
section_check( is_array( $superseding ) && $supersede_from + 1 === $superseding['content_revision'] && array() === $superseding['structure']['sections'] && array() === $superseding['structure']['empty_sections'] && array() === $db->sections, 'supersede_candidate did not remove every section' );
$db->revisions = array();

section_check( section_error( $service->save_structure( 5, array( 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_sections_required', 422 ), 'a save without sections is not 422' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array(), 'expected_revision' => (int) $db->courses[5]['content_revision'] - 1 ), 7 ), 'course_revision_conflict', 409 ), 'a stale revision is not 409' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array() ), 7 ), 'expected_revision_required', 428 ), 'a save without expected_revision is not 428' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array( array( 'title' => '  ', 'unit_ids' => array() ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_title_required', 422 ), 'a blank title is not 422' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array( array( 'title' => str_repeat( 'x', 201 ), 'unit_ids' => array() ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_field_too_long', 422 ), 'a 201-character title is not 422 structure_field_too_long' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'description' => str_repeat( 'd', 1001 ), 'unit_ids' => array() ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_field_too_long', 422 ) && 'description' === $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'description' => str_repeat( 'd', 1001 ), 'unit_ids' => array() ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 )->get_error_data()['field'], 'a 1001-character description is not 422 with the field' );
$unknown_unit = $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'unit_ids' => array( 11, 990 ) ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( section_error( $unknown_unit, 'structure_unit_unknown', 422 ) && 990 === $unknown_unit->get_error_data()['unit_id'], 'an unknown unit is not 422 with unit_id' );
$slot = $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'unit_ids' => array( 11 ) ) ), 'no_meeting' => array( 90 ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( section_error( $slot, 'structure_unit_unknown', 422 ) && 90 === $slot->get_error_data()['unit_id'], 'another course\'s unit is not 422' );
$repeated = $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'unit_ids' => array( 11, 12 ) ), array( 'title' => 'B', 'unit_ids' => array( 12 ) ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( section_error( $repeated, 'structure_unit_repeated', 422 ) && 12 === $repeated->get_error_data()['unit_id'], 'a unit in two sections is not 422 structure_unit_repeated' );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array( array( 'title' => 'A', 'unit_ids' => array( 11, 11 ) ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_unit_repeated', 422 ), 'a unit listed twice is not 422' );
$unknown_section = $service->save_structure( 5, array( 'sections' => array( array( 'id' => 999, 'title' => 'A', 'unit_ids' => array() ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( section_error( $unknown_section, 'structure_section_unknown', 422 ) && 999 === $unknown_section->get_error_data()['id'], 'an unknown section id is not 422 structure_section_unknown' );
$too_many = array();
for ( $index = 0; $index < 201; $index++ ) $too_many[] = array( 'title' => 'S' . $index, 'unit_ids' => array() );
section_check( section_error( $service->save_structure( 5, array( 'sections' => $too_many, 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_too_many_sections', 422 ), '201 sections are not 422' );
// Plain text: tags stripped, ends trimmed, inner spacing kept.
$plain = $service->save_structure( 5, array(
	'sections' => array( array( 'title' => '  <b>Module  1</b> ', 'description' => '<p>Foundations</p>', 'unit_ids' => array( 11 ) ), array( 'title' => 'Module 2', 'unit_ids' => array( 12, 13, 14, 15, 16, 17 ) ) ),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
	'dry_run'           => true,
), 7 );
section_check( 'Module  1' === $plain['structure']['sections'][0]['title'] && 'Foundations' === $plain['structure']['sections'][0]['description'], 'titles are not plain text with inner spacing kept' );

// --- The old reorder endpoint splits a section, reported never refused --------------
$GLOBALS['test_actions'] = array();
$service->save_structure( 5, array(
	'sections' => array(
		array( 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
), 7 );
$module_one = (int) array_key_first( array_filter( $db->sections, static fn( $section ) => 'Module 1' === $section['title'] ) );
$module_two = (int) array_key_first( array_filter( $db->sections, static fn( $section ) => 'Module 2' === $section['title'] ) );
$GLOBALS['test_actions'] = array();
$reordered = old_reorder( $db, 5, array( 11, 12, 13, 15, 14, 16, 17 ) );
section_check( $reordered instanceof WP_REST_Response && 'reorder' === $reordered->data['mode'], 'the old reorder endpoint did not run' );
$split_block = $service->working_block( (object) $db->courses[5], true );
$split_section = null;
foreach ( $split_block['sections'] as $entry ) if ( 'Module 1' === $entry['title'] ) $split_section = $entry;
section_check( is_array( $split_section ) && true === $split_section['split'] && array( 11, 12, 13, 14 ) === $split_section['unit_ids'], 'the split section is not reported with its unit_ids in unit order' );
// The heading resolves twice: its units are not one contiguous run of the outline.
$outline = array();
foreach ( $db->syllabus as $row ) if ( (int) $row['course_id'] === 5 && 0 === (int) $row['parent_id'] ) $outline[ (int) $row['id'] ] = (int) $row['sort_order'];
asort( $outline );
$order = array_keys( $outline );
$gaps  = array();
foreach ( $split_section['unit_ids'] as $unit_id ) $gaps[] = (int) array_search( $unit_id, $order, true );
sort( $gaps, SORT_NUMERIC );
section_check( end( $gaps ) - $gaps[0] + 1 !== count( $gaps ), 'the split section units are still one contiguous run' );
section_check( ! array_key_exists( 'checks', $reordered->data ) && 'saved' === $reordered->data['save_state'], 'the old reorder response changed shape (it must gain no checks)' );
// A structure save of that state reports the split check.
$resaved = $service->save_structure( 5, array(
	'sections' => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
), 7 );
section_check( is_array( $resaved ) && array( array( 'code' => 'section_split', 'section_id' => $module_one ), array( 'code' => 'section_split', 'section_id' => $module_two ) ) === $resaved['checks'], 'a structure save of a split state does not report section_split for both runs' );

// --- The old path: a new unit takes the section of the unit before it --------------
// The old writers never touch the section tables: a created unit only inherits.
$draft_writer = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
section_check( false === strpos( $draft_writer, 'iarf_lms_sections' ) && false === strpos( $draft_writer, 'iarf_lms_unit_settings' ) && false === strpos( $draft_writer, 'iarf_lms_section_translations' ), 'the syllabus writer touches the section tables' );
$db->syllabus[18] = array( 'id' => 18, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 7, 'title' => 'New lesson', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
$with_new = $service->working_block( (object) $db->courses[5], true );
$last = null;
foreach ( $with_new['sections'] as $entry ) if ( in_array( 18, $entry['unit_ids'], true ) ) $last = $entry;
section_check( is_array( $last ) && 'Module 2' === $last['title'] && array( 16, 17, 18 ) === array_slice( $last['unit_ids'], -3 ), 'a unit created after a heading did not inherit its section' );
unset( $db->syllabus[18] );
// A unit before the first heading belongs to none.
$lead = array( 'id' => 19, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => -1, 'title' => 'Introduction', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
$db->syllabus[19] = $lead;
$leading = $service->working_block( (object) $db->courses[5], true );
section_check( ! in_array( 19, array_merge( ...array_column( $leading['sections'], 'unit_ids' ) ), true ), 'a unit before the first heading was given a section' );
unset( $db->syllabus[19] );

// --- Deleting a section's first unit through the old path leaves the rest in it -----
unset( $db->syllabus[11] );
$after_delete = $service->working_block( (object) $db->courses[5], true );
$module_one_after = null;
foreach ( $after_delete['sections'] as $entry ) if ( 'Module 1' === $entry['title'] ) $module_one_after = $entry;
section_check( is_array( $module_one_after ) && array( 12, 13, 14 ) === $module_one_after['unit_ids'], 'the section lost its other units when its first unit was deleted' );
$db->syllabus[11] = array( 'id' => 11, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'Foundations', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
foreach ( $units as $index => $unit_id ) $db->syllabus[ $unit_id ]['sort_order'] = $index;

// A save that sweeps the settings row of a deleted unit.
$db->settings[99] = array( 'syllabus_id' => 99, 'course_id' => 5, 'section_id' => $module_one, 'no_meeting' => 0 );
$service->save_structure( 5, array(
	'sections' => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => (int) $db->courses[5]['content_revision'],
), 7 );
section_check( ! isset( $db->settings[99] ), 'a settings row of a unit that is gone was not deleted' );

// --- Switch, missing tables, rollback ------------------------------------------------
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array();
section_check( section_error( $service->save_structure( 5, array( 'sections' => array(), 'expected_revision' => 1 ), 7 ), 'course_structure_disabled', 403 ), 'a write with the switch off is not 403' );
section_check( section_error( $service->list_translations( 5, 'de' ), 'course_structure_disabled', 403 ), 'a translation read with the switch off is not 403' );
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array( 5 );
$db->set_section_tables( false );
section_check( section_error( $service->save_structure( 5, array( 'sections' => array(), 'expected_revision' => 1 ), 7 ), 'course_structure_schema_unavailable', 503 ), 'a write without the tables is not 503' );
section_check( section_error( $service->list_translations( 5, 'de' ), 'course_structure_schema_unavailable', 503 ), 'a translation read without the tables is not 503' );
$db->set_section_tables( true );
$faults = array(
	'insert'  => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
		array( 'title' => 'Rolled back', 'unit_ids' => array() ),
	),
	'update'  => array(
		array( 'id' => $module_one, 'title' => 'Rolled back', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'advance' => array(
		array( 'id' => $module_one, 'title' => 'Rolled back', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
);
foreach ( $faults as $fault => $sections ) {
	$GLOBALS['test_actions'] = array();
	$db->fail = $fault;
	$before   = $db->fingerprint();
	$failed   = $service->save_structure( 5, array( 'sections' => $sections, 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
	section_check( is_wp_error( $failed ) && $before === $db->fingerprint() && array() === section_actions() && false === $db->transaction_open, "a {$fault} failure was not rolled back" );
}
$db->fail = '';

// --- Heading translations ------------------------------------------------------------
$listing = $service->list_translations( 5, 'de' );
section_check( is_array( $listing ) && 5 === $listing['course_id'] && 'de' === $listing['language'] && 2 === count( $listing['sections'] ), 'the translation list shape differs' );
section_check( array( 'id', 'source', 'title', 'description', 'status', 'updated_at' ) === array_keys( $listing['sections'][0] ) && null === $listing['sections'][0]['title'] && null === $listing['sections'][0]['status'], 'an untranslated section does not read as nulls' );
section_check( array( 'title', 'description' ) === array_keys( $listing['sections'][0]['source'] ), 'the source heading is not beside the translation' );
$before = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$revision = (int) $db->courses[5]['content_revision'];
$saved_de = $service->save_translations( 5, 'de', array(
	'sections'          => array(
		array( 'id' => $module_one, 'title' => 'Modul 1', 'description' => 'Grundlagen' ),
		array( 'id' => $module_two, 'title' => 'Modul 2' ),
	),
	'expected_revision' => $revision,
), 7 );
section_check( is_array( $saved_de ) && $revision + 1 === $saved_de['content_revision'] && false === $saved_de['dry_run'], 'a heading save did not advance the revision once' );
section_check( 0 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'draft headings did not store a zero completion figure' );
section_check( 'Modul 1' === $saved_de['sections'][0]['title'] && 'Grundlagen' === $saved_de['sections'][0]['description'] && 'draft' === $saved_de['sections'][0]['status'] && 'Modul 2' === $saved_de['sections'][1]['title'], 'the saved headings differ' );
section_check( array( array( 'iarf_lms_course_revision_advanced', array( 5, $revision + 1 ), false ) ) === section_actions(), 'the heading save did not fire one revision action after commit' );
section_check( is_string( $saved_de['sections'][0]['updated_at'] ) && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $saved_de['sections'][0]['updated_at'] ), 'updated_at is not RFC 3339 UTC' );
$noop = $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => 'Modul 2' ) ), 'expected_revision' => $revision + 1 ), 7 );
section_check( is_array( $noop ) && $revision + 1 === $noop['content_revision'] && $revision + 1 === (int) $db->courses[5]['content_revision'], 'an unchanged heading save advanced the revision' );
$ready = $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_one, 'title' => 'Modul 1', 'status' => 'ready' ) ), 'expected_revision' => $revision + 1 ), 7 );
section_check( is_array( $ready ) && 'ready' === $ready['sections'][0]['status'] && 'Grundlagen' === $ready['sections'][0]['description'], 'a status change lost the description or the status' );
section_check( 10 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'marking a heading ready did not recalculate the stored completion figure' );
// A failed completion read keeps the previously stored figure and rolls back.
$db->fail_completion_read = true;
$blocked_read = $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => 'Modul 2', 'status' => 'ready' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
$db->fail_completion_read = false;
section_check( is_wp_error( $blocked_read ) && 'draft' === ( $db->headings[ $module_two . ':de' ]['status'] ?? null ) && 10 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'a failed completion read stored a partial figure or kept the write' );
section_check( section_error( $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_one, 'title' => 'x', 'status' => 'published' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_translation_status_invalid', 400 ), 'an unknown status is not 400' );
section_check( section_error( $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => 999, 'title' => 'x' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_section_unknown', 422 ), 'an unknown section in a heading save is not 422' );
section_check( section_error( $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => '' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_title_required', 422 ), 'an empty translated title is not 422' );
section_check( section_error( $service->save_translations( 5, 'en', array( 'sections' => array( array( 'id' => $module_one, 'title' => 'x' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'structure_translation_source_language', 400 ), 'the source language is not refused with the section code' );
section_check( section_error( $service->save_translations( 5, 'nl', array( 'sections' => array( array( 'id' => $module_one, 'title' => 'x' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 ), 'course_target_language_required', 409 ), 'an undeclared target language is not 409' );
// A translator of another language is refused by the service boundary too.
$db->language_table = true;
$db->translator_languages = array( 12 => array( 'fr' ) );
section_check( section_error( $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => 'x' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 12, array( 'fr' ) ), 'forbidden', 403 ), 'a translator of another language was not refused' );
section_check( is_array( $service->save_translations( 5, 'fr', array( 'sections' => array( array( 'id' => $module_two, 'title' => 'Modul Zwei' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 12, array( 'fr' ) ) ), 'a translator could not save their own language' );
$db->language_table = false;
$db->translator_languages = array();
// A dry run writes nothing, and a null title deletes one.
$before = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$dry = $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => null ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'], 'dry_run' => true ), 7 );
section_check( is_array( $dry ) && true === $dry['dry_run'] && 'Modul 2' === $dry['sections'][1]['title'] && $before === $db->fingerprint() && array() === section_actions(), 'a heading dry run wrote or reported wrongly' );
$deleted = $service->save_translations( 5, 'de', array( 'sections' => array( array( 'id' => $module_two, 'title' => null ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 7 );
section_check( is_array( $deleted ) && null === $deleted['sections'][1]['title'] && ! isset( $db->headings[ $module_two . ':de' ] ), 'title null did not delete the heading translation' );

// --- Published read: German headings for a German reader ----------------------------
IARF_LMS_Publication_Service::$snapshots[5] = array(
	'course'    => array( 'id' => 5, 'title' => 'Course C', 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'manager_user_id' => 7, 'instructor_id' => 7 ),
	'structure' => array(
		'pages'      => array(),
		'sections'   => array(
			array( 'id' => $module_one, 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ), 'translations' => array( array( 'language' => 'de', 'title' => 'Modul 1', 'description' => 'Grundlagen' ), array( 'language' => 'fr', 'title' => 'Module 1 (fr)', 'description' => '' ) ) ),
			array( 'id' => $module_two, 'title' => 'Module 2', 'description' => '', 'unit_ids' => array( 15, 16, 17 ), 'translations' => array() ),
		),
		'no_meeting' => array( 17 ),
	),
);
$published_de = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'de' );
section_check( is_array( $published_de ) && 'Modul 1' === $published_de['sections'][0]['title'] && 'Grundlagen' === $published_de['sections'][0]['description'] && 'Module 2' === $published_de['sections'][1]['title'], 'a German reader did not get the German headings' );
section_check( array( 11, 12, 13, 14 ) === $published_de['sections'][0]['unit_ids'] && array( 17 ) === $published_de['no_meeting'], 'the published read lost unit_ids or no_meeting' );
section_check( ! array_key_exists( 'split', $published_de['sections'][0] ) && ! array_key_exists( 'empty_sections', $published_de ), 'the published read leaked working-only keys' );
$published_fr = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'fr' );
section_check( 'Module 1 (fr)' === $published_fr['sections'][0]['title'] && 'Foundations' === $published_fr['sections'][0]['description'], 'a title-only heading translation blanked the source description: ' . json_encode( $published_fr['sections'][0] ) );
$published_nl = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'nl' );
section_check( 'Module 1' === $published_nl['sections'][0]['title'] && 'Foundations' === $published_nl['sections'][0]['description'], 'a language without a heading translation did not get the source' );
$published_none = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, '' );
section_check( 'Module 1' === $published_none['sections'][0]['title'], 'a reader with no language did not get the source' );
// A snapshot without sections still reads as empty lists.
unset( IARF_LMS_Publication_Service::$snapshots[5]['structure']['sections'], IARF_LMS_Publication_Service::$snapshots[5]['structure']['no_meeting'] );
$published_plain = $service->structure_for_read( (object) $db->courses[5], IARF_LMS_Publication_Service::$snapshots[5], false, false, 'de' );
section_check( array( 'sections' => array(), 'no_meeting' => array(), 'available_at' => array() ) === $published_plain, 'a snapshot without sections is not two empty lists' );

// --- The loss guard's heading twin --------------------------------------------------
$guard_published = array( 'structure' => array( 'sections' => array(
	array( 'id' => 3, 'title' => 'Module 1', 'unit_ids' => array( 11 ), 'translations' => array( array( 'language' => 'de', 'title' => 'Modul 1' ) ) ),
	array( 'id' => 4, 'title' => 'Module 2', 'unit_ids' => array( 12 ), 'translations' => array( array( 'language' => 'de', 'title' => 'Modul 2' ) ) ),
) ) );
$guard_candidate = $guard_published;
$guard_candidate['structure']['sections'] = array( $guard_published['structure']['sections'][0] );
$guard_candidate['structure']['sections'][0]['translations'] = array();
$losses = IARF_LMS_Publication_Translation_Loss_Guard::detect_sections( $guard_published, $guard_candidate );
section_check( 2 === count( $losses ) && array( 'section:3:de', 'section:4:de' ) === array_map( static fn( $row ) => 'section:' . $row['section_id'] . ':' . $row['language'], $losses ), 'detect_sections did not find both dropped headings' );
section_check( 'section' === $losses[0]['entity_type'] && 3 === $losses[0]['entity_id'] && 3 === $losses[0]['section_id'] && 'Modul 1' === $losses[0]['title'], 'the loss row shape differs' );
section_check( array() === IARF_LMS_Publication_Translation_Loss_Guard::detect_sections( $guard_published, $guard_published ), 'an unchanged snapshot reported heading losses' );
section_check( array() === IARF_LMS_Publication_Translation_Loss_Guard::detect_sections( array(), $guard_candidate ), 'a first publication reported heading losses' );

// --- Review pass: membership is stored resolved, sections are ordered by their
// first unit, and a dropped language can still be cleaned up -------------------------
$db->courses[7] = array( 'id' => 7, 'title' => 'Review course', 'status' => 'draft', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 1, 'published_revision_id' => 0, 'publication_state' => 'draft', 'sync_state' => 'idle' );
$review_units = array( 21, 22, 23, 24, 25, 26, 27 );
foreach ( $review_units as $index => $unit_id ) {
	$db->syllabus[ $unit_id ] = array( 'id' => $unit_id, 'course_id' => 7, 'parent_id' => 0, 'sort_order' => $index, 'title' => 'Unit ' . $unit_id, 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
}
$db->languages[7] = array( 'de', 'fr' );
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array( 5, 7 );
$review_course = static function () use ( $db ) { return (object) $db->courses[7]; };
$review_block = static function () use ( $service, $review_course ) { return $service->working_block( $review_course(), true ); };
$review_section = static function ( array $block, string $title ) {
	foreach ( $block['sections'] as $entry ) if ( $title === $entry['title'] ) return $entry;
	return null;
};

// 1a. A section with one explicit unit keeps every inherited unit when that unit
// is deleted through the old path.
$saved = $service->save_structure( 7, array( 'sections' => array( array( 'title' => 'Whole', 'unit_ids' => array( 21 ) ) ), 'expected_revision' => 1 ), 7 );
$whole = $saved['structure']['sections'][0]['id'];
section_check( is_array( $saved ) && $review_units === $saved['structure']['sections'][0]['unit_ids'], 'the save did not resolve the whole section' );
$stored_sections = array();
foreach ( $review_units as $unit_id ) $stored_sections[] = (int) ( $db->settings[ $unit_id ]['section_id'] ?? 0 );
$course_settings = array_filter( $db->settings, static fn( $row ) => 7 === (int) $row['course_id'] );
section_check( array_fill( 0, 7, $whole ) === $stored_sections && 7 === count( $course_settings ), 'the save did not store every inherited unit explicitly: ' . json_encode( $stored_sections ) );
old_delete_unit( $db, 7, 21 );
$after_unit_delete = $review_block();
section_check( array( 22, 23, 24, 25, 26, 27 ) === $review_section( $after_unit_delete, 'Whole' )['unit_ids'], 'the section lost its units when its one explicit unit was deleted' );
$db->syllabus[21] = array( 'id' => 21, 'course_id' => 7, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'Unit 21', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
foreach ( $review_units as $index => $unit_id ) $db->syllabus[ $unit_id ]['sort_order'] = $index;

// 1b. Deleting the named unit of the second section leaves the inherited ones in it.
$saved = $service->save_structure( 7, array( 'sections' => array( array( 'title' => 'Intro', 'unit_ids' => array( 22 ) ), array( 'title' => 'Body', 'unit_ids' => array( 23 ) ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 );
$intro = $saved['structure']['sections'][0]['id'];
$body  = $saved['structure']['sections'][1]['id'];
section_check( array( 22 ) === $saved['structure']['sections'][0]['unit_ids'] && array( 23, 24, 25, 26, 27 ) === $saved['structure']['sections'][1]['unit_ids'], 'the two saved sections differ' );
old_delete_unit( $db, 7, 23 );
$after_body_delete = $review_block();
section_check( array( 24, 25, 26, 27 ) === $review_section( $after_body_delete, 'Body' )['unit_ids'], 'the second section lost its inherited units' );
$db->syllabus[23] = array( 'id' => 23, 'course_id' => 7, 'parent_id' => 0, 'sort_order' => 2, 'title' => 'Unit 23', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
foreach ( $review_units as $index => $unit_id ) $db->syllabus[ $unit_id ]['sort_order'] = $index;
$db->courses[7]['content_revision'] = (int) $db->courses[7]['content_revision'];
$service->save_structure( 7, array( 'sections' => array( array( 'id' => $intro, 'title' => 'Intro', 'unit_ids' => array( 22 ) ), array( 'id' => $body, 'title' => 'Body', 'unit_ids' => array( 23 ) ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 );

// 1c. Moving the named unit behind the rest through the old reorder endpoint
// regroups nothing: the section keeps every unit it had.
$moved = old_reorder( $db, 7, array( 21, 22, 24, 25, 26, 23, 27 ) );
section_check( $moved instanceof WP_REST_Response, 'the old reorder endpoint failed on the review course' );
$after_move = $review_block();
$body_after = $review_section( $after_move, 'Body' );
section_check( array( 24, 25, 26, 23, 27 ) === $body_after['unit_ids'] && false === $body_after['split'], 'moving the named unit silently regrouped the section: ' . json_encode( $body_after['unit_ids'] ) );
section_check( array( 22 ) === $review_section( $after_move, 'Intro' )['unit_ids'], 'the first section changed when the second unit moved' );

// 1d. Saving exactly what a read returned is a no-op.
$read_back = $review_block();
$round_trip = array( 'sections' => array(), 'no_meeting' => $read_back['no_meeting'], 'expected_revision' => (int) $db->courses[7]['content_revision'] );
foreach ( $read_back['sections'] as $entry ) {
	$round_trip['sections'][] = array( 'id' => $entry['id'], 'title' => $entry['title'], 'description' => $entry['description'], 'unit_ids' => $entry['unit_ids'] );
}
$before_round_trip = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$noop_round_trip = $service->save_structure( 7, $round_trip, 7 );
section_check( is_array( $noop_round_trip ) && $before_round_trip === $db->fingerprint() && array() === section_actions(), 'saving what was read wrote something' );

// 2. Sections come out in the order of their first unit, not by section id, and
// a dry run reports the same order as the save. Section ids here collide with
// unit ids on purpose.
foreach ( $db->sections as $section_id => $row ) if ( 7 === (int) $row['course_id'] ) unset( $db->sections[ $section_id ] );
foreach ( $db->settings as $unit_id => $row ) if ( 7 === (int) $row['course_id'] ) unset( $db->settings[ $unit_id ] );
foreach ( $review_units as $index => $unit_id ) $db->syllabus[ $unit_id ]['sort_order'] = $index;
$db->courses[7]['content_revision'] = (int) $db->courses[7]['content_revision'] + 1;
$db->next_section = 24;
$ordering_request = array(
	'sections'          => array(
		array( 'title' => 'Later', 'unit_ids' => array( 25, 26, 27 ) ),
		array( 'title' => 'Earlier', 'unit_ids' => array( 21, 22 ) ),
	),
	'expected_revision' => (int) $db->courses[7]['content_revision'],
);
$dry_order = $service->save_structure( 7, $ordering_request + array( 'dry_run' => true ), 7 );
section_check( array( 'Earlier', 'Later' ) === array_column( $dry_order['structure']['sections'], 'title' ), 'the dry run ordered sections by id: ' . json_encode( array_column( $dry_order['structure']['sections'], 'title' ) ) );
$saved_order = $service->save_structure( 7, $ordering_request, 7 );
section_check( array( 'Earlier', 'Later' ) === array_column( $saved_order['structure']['sections'], 'title' ), 'the save ordered sections by id: ' . json_encode( array_column( $saved_order['structure']['sections'], 'title' ) ) );
section_check( array_column( $dry_order['structure']['sections'], 'unit_ids' ) === array_column( $saved_order['structure']['sections'], 'unit_ids' ), 'the dry run resolved different membership than the save' );
$read_order = array_column( $review_block()['sections'], 'title' );
section_check( array( 'Earlier', 'Later' ) === $read_order, 'the read ordered sections by id: ' . json_encode( $read_order ) );
$earlier = $saved_order['structure']['sections'][0]['id'];
$later   = $saved_order['structure']['sections'][1]['id'];
section_check( in_array( $earlier, $review_units, true ) && in_array( $later, $review_units, true ), 'the ordering case did not collide section ids with unit ids' );

// 3. A language dropped from the course can still be listed, demoted and deleted;
// a content edit still needs it declared.
$ready = $service->save_translations( 7, 'de', array( 'sections' => array( array( 'id' => $earlier, 'title' => 'Früh', 'status' => 'ready' ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 );
if ( is_wp_error( $ready ) ) fwrite( STDERR, 'READY ERR ' . $ready->get_error_code() . ' ' . $ready->get_error_message() . ' ' . json_encode( $ready->get_error_data() ) . "\n" );
section_check( is_array( $ready ) && 'ready' === $ready['sections'][0]['status'], 'the German heading was not saved ready' );
$db->languages[7] = array( 'fr' );
$listed_dropped = $service->list_translations( 7, 'de' );
section_check( is_array( $listed_dropped ) && 'Früh' === $listed_dropped['sections'][0]['title'], 'a dropped language cannot be listed any more' );
$demoted = $service->save_translations( 7, 'de', array( 'sections' => array( array( 'id' => $earlier, 'status' => 'draft' ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 );
section_check( is_array( $demoted ) && 'draft' === $demoted['sections'][0]['status'] && 'Früh' === $demoted['sections'][0]['title'], 'a dropped language cannot be set back to draft' );
$deleted_dropped = $service->save_translations( 7, 'de', array( 'sections' => array( array( 'id' => $earlier, 'title' => null ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 );
section_check( is_array( $deleted_dropped ) && null === $deleted_dropped['sections'][0]['title'], 'a dropped language cannot be deleted' );
section_check( section_error( $service->save_translations( 7, 'de', array( 'sections' => array( array( 'id' => $earlier, 'title' => 'Neu' ) ), 'expected_revision' => (int) $db->courses[7]['content_revision'] ), 7 ), 'course_target_language_required', 409 ), 'a content edit in an undeclared language is not 409' );
$db->languages[7] = array( 'de', 'fr' );

// --- Release dates (P10): whole-list saves, omit keeps, 503 before the column -------
$sections7 = static function () use ( $review_block ) {
	$payload = array();
	foreach ( $review_block()['sections'] as $entry ) $payload[] = array( 'id' => $entry['id'], 'title' => $entry['title'], 'description' => $entry['description'], 'unit_ids' => $entry['unit_ids'] );
	return $payload;
};
$revision7 = static fn() => (int) $db->courses[7]['content_revision'];
$before_dates = $db->fingerprint();
$refused = $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 21, 'at' => '2027-01-05T09:00:00Z' ) ), 'expected_revision' => $revision7() ), 7 );
section_check( section_error( $refused, 'lms_progression_schema_unavailable', 503 ) && str_contains( $refused->get_error_message(), 'wp iarf-lms course-structure apply --yes' ) && $before_dates === $db->fingerprint(), 'release dates before the column exists are not the fail-closed 503' );
$db->available_column = true;
IARF_LMS_Course_Structure_Schema::reset_cache();
$dated = $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 21, 'at' => '2027-01-05T09:00:00Z' ), array( 'syllabus_id' => 24, 'at' => null ) ), 'expected_revision' => $revision7() ), 7 );
section_check( is_array( $dated ) && array( array( 'syllabus_id' => 21, 'at' => '2027-01-05T09:00:00Z' ) ) === $dated['structure']['available_at'] && '2027-01-05 09:00:00' === $db->settings[21]['available_at'], 'the release date was not stored UTC and read back: ' . json_encode( $dated['structure']['available_at'] ?? null ) );
$kept_dates = $service->save_structure( 7, array( 'sections' => $sections7(), 'expected_revision' => $revision7(), 'dry_run' => true ), 7 );
section_check( is_array( $kept_dates ) && array( array( 'syllabus_id' => 21, 'at' => '2027-01-05T09:00:00Z' ) ) === $kept_dates['structure']['available_at'], 'an omitted available_at list did not keep the stored dates' );
$cleared = $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array(), 'expected_revision' => $revision7() ), 7 );
section_check( is_array( $cleared ) && array() === $cleared['structure']['available_at'] && null === $db->settings[21]['available_at'], 'an empty available_at list did not clear the dates' );
section_check( section_error( $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 999, 'at' => null ) ), 'expected_revision' => $revision7() ), 7 ), 'structure_unit_unknown', 422 ), 'a release date for an unknown unit is not 422' );
section_check( section_error( $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 21, 'at' => 'not-a-date' ) ), 'expected_revision' => $revision7() ), 7 ), 'structure_available_at_invalid', 422 ), 'an unparseable release date is not 422' );
section_check( section_error( $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 21, 'at' => null ), array( 'syllabus_id' => 21, 'at' => '2027-01-05T09:00:00Z' ) ), 'expected_revision' => $revision7() ), 7 ), 'structure_available_at_repeated', 422 ), 'a repeated release date unit is not 422' );
// A unit before the first heading keeps a settings row for its date alone.
$db->syllabus[20] = array( 'id' => 20, 'course_id' => 7, 'parent_id' => 0, 'sort_order' => -1, 'title' => 'Prologue', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
$lead_dated = $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array( array( 'syllabus_id' => 20, 'at' => '2027-02-01T09:00:00Z' ) ), 'expected_revision' => $revision7() ), 7 );
section_check( is_array( $lead_dated ) && isset( $db->settings[20] ) && null === $db->settings[20]['section_id'] && '2027-02-01 09:00:00' === $db->settings[20]['available_at'], 'a date-only unit did not keep its settings row' );
$lead_cleared = $service->save_structure( 7, array( 'sections' => $sections7(), 'available_at' => array(), 'expected_revision' => $revision7() ), 7 );
section_check( is_array( $lead_cleared ) && ! isset( $db->settings[20] ), 'clearing the only fact a settings row recorded did not delete the row' );
unset( $db->syllabus[20] );
$db->available_column = false;
IARF_LMS_Course_Structure_Schema::reset_cache();

// --- Controller: statuses and the request shapes ------------------------------------as_user( 7 );
$controller = new IARF_LMS_Structure_Controller( $service );
$revision   = (int) $db->courses[5]['content_revision'];
$response   = $controller->save_structure( new WP_REST_Request( array( 'id' => 5 ), array(), array(
	'sections'          => array(
		array( 'id' => $module_one, 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'id' => $module_two, 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'expected_revision' => $revision,
	'dry_run'           => true,
) ) );
if ( is_wp_error( $response ) ) fwrite( STDERR, 'CTRL ERR ' . $response->get_error_code() . ' ' . $response->get_error_message() . ' ' . json_encode( $response->get_error_data() ) . "\n" );
section_check( $response instanceof WP_REST_Response && 200 === $response->status && true === $response->data['dry_run'], 'a dry-run structure save is not 200' );
$read = $controller->get_structure( new WP_REST_Request( array( 'id' => 5 ) ) );
section_check( $read instanceof WP_REST_Response && 5 === $read->data['course_id'] && array_key_exists( 'empty_sections', $read->data['structure'] ), 'the working structure read shape differs' );
$read_de = $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'de' ) ) );
section_check( $read_de instanceof WP_REST_Response && 'de' === $read_de->data['language'], 'the heading translation read did not take the query language' );
$written = $controller->save_translations( new WP_REST_Request( array( 'id' => 5, 'language' => 'de' ), array(), array( 'sections' => array( array( 'id' => $module_two, 'title' => 'Modul 2', 'status' => 'ready' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ) ) );
section_check( $written instanceof WP_REST_Response && 'Modul 2' === $written->data['sections'][1]['title'] && 'ready' === $written->data['sections'][1]['status'], 'the heading save through the controller failed' );

echo "LMS course section service: {$checks} checks passed.\n";
