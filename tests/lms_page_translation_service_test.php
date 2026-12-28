<?php
/**
 * Text translations (P5): the `mutate_page_translation` write transaction, the
 * source-hash and body-hash guards, the status transitions, staleness, heading
 * ids taken from the source, the publication-candidate refusal, dry runs and
 * the version-1 refusal. The read helpers are covered by the publication test.
 *
 * An in-memory $wpdb built on the SQL-aware lifecycle adapter; the real
 * normaliser, vocabulary, lifecycle transaction, revision store and gate.
 * Needs pinned WordPress core for the normaliser; skips without it.
 *
 *   php ../tests/lms_page_translation_service_test.php     (from frontend/)
 */

declare(strict_types=1);

require __DIR__ . '/lms_page_wp_core.php';
if ( '' === iarf_lms_page_wp_core() ) {
	fwrite( STDERR, "FAIL LMS page translation service: no WordPress core found (set WP_CORE_PATH).\n" );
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
if ( ! function_exists( 'get_user_meta' ) ) { function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['test_meta'][(int) $user_id][ $key ] ?? ''; } }
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return (int) $GLOBALS['test_user']; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); } }
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return (int) $GLOBALS['test_user'] > 0; } }
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['test_actions'][] = array( $hook, $args, (bool) $GLOBALS['wpdb']->transaction_open );
	}
}

class IARF_LMS_Course_Staff_Repository {
	public function get( $course_id, $user_id, $fresh = false, $lock = false ) { return null; }
}
class IARF_LMS_Localization_Service {
	private static $enabled = array( 'en', 'de', 'pt-BR', 'ja', 'fr' );
	public static function normalize_language( $code ) {
		$code = str_replace( '_', '-', trim( (string) $code ) );
		if ( '' === $code ) return 'und';
		$parts = explode( '-', $code );
		$parts[0] = strtolower( $parts[0] );
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index ) continue;
			$parts[ $index ] = 2 === strlen( $part ) ? strtoupper( $part ) : $part;
		}
		$normalized = implode( '-', $parts );
		return (bool) preg_match( '/^[a-z]{2,8}(-[A-Za-z0-9]{1,8})*$/D', $normalized ) ? $normalized : '';
	}
	public function language_exists( $language, $enabled_only = true ) { return in_array( (string) $language, self::$enabled, true ); }
}

/** Figure media doubles for the read transform. */
final class IARF_Media_Registry {
	public static $objects = array();
	public static function get_object_by_attachment_id( $attachment_id ) {
		return self::$objects[ (int) $attachment_id ] ?? null;
	}
}
final class IARF_Media_Delivery_Service {
	public static function url_for( $object, $profile = 'original', $user_id = null ) {
		if ( ! in_array( (int) $user_id, (array) ( $object['viewers'] ?? array() ), true ) ) return '';
		return 'https://media.test/' . (int) $object['id'] . '/' . sanitize_key( (string) $profile );
	}
}
if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( $attachment_id ) {
		return (int) $attachment_id === 12 ? array( 'width' => 1024, 'height' => 683 ) : array();
	}
}

class Page_Translation_Test_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
	public $courses      = array();
	public $syllabus     = array();
	public $pages        = array();
	public $translations = array();
	public $versions     = array();
	public $revisions    = array();
	public $attachments  = array();
	public $figure_attachments = array();
	public $tracks       = array();
	public $localizations = array();
	public $fail_completion_read = false;
	public $course_languages = array();
	public $language_assignments = array();
	public $enrollment   = array();
	public $page_tables  = true;
	public $translation_tables = true;
	public $assignment_translator_user_id = 0;
	public $assignment_reviewer_user_id = 0;
	public $fail         = '';
	public $outside_writes = 0;
	public $unlocked_reads = 0;
	private $preimage    = null;

	public function __construct() {
		parent::__construct();
		foreach ( array( 'iarf_lms_pages', 'iarf_lms_page_versions', 'iarf_lms_page_translations' ) as $suffix ) {
			$this->engines[ $this->prefix . $suffix ] = 'InnoDB';
		}
	}
	public function set_tables( bool $pages, bool $translations ): void {
		$this->page_tables        = $pages;
		$this->translation_tables = $translations;
		foreach ( array( 'iarf_lms_pages', 'iarf_lms_page_versions', 'iarf_lms_page_translations' ) as $suffix ) {
			unset( $this->engines[ $this->prefix . $suffix ] );
		}
		if ( $pages ) {
			$this->engines['wp_iarf_lms_pages']         = 'InnoDB';
			$this->engines['wp_iarf_lms_page_versions'] = 'InnoDB';
		}
		if ( $translations ) $this->engines['wp_iarf_lms_page_translations'] = 'InnoDB';
		IARF_LMS_Course_Structure_Schema::reset_cache();
	}
	private function state(): array { return array( $this->courses, $this->pages, $this->translations, $this->revisions ); }
	public function fingerprint(): string { return (string) json_encode( $this->state() ); }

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
			list( $this->courses, $this->pages, $this->translations, $this->revisions ) = $this->preimage;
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
			if ( str_ends_with( $table, 'iarf_lms_page_translations' ) && ! $this->translation_tables ) return null;
			if ( ! $this->page_tables && ( str_ends_with( $table, 'iarf_lms_pages' ) || str_ends_with( $table, 'iarf_lms_page_versions' ) ) ) return null;
			return $table;
		}
		if ( str_starts_with( $t, 'SELECT content_revision FROM wp_iarf_lms_courses' ) ) return (string) $this->courses[ (int) $b[0] ]['content_revision'];
		if ( str_starts_with( $t, 'SELECT status FROM wp_iarf_lms_enrollment' ) ) return $this->enrollment[ (int) $b[1] ] ?? null;
		if ( str_starts_with( $t, 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND language_code = %s' ) ) {
			$count = 0;
			foreach ( $this->courses[ (int) $b[1] ]['target_languages'] ?? array() as $language ) {
				if ( $language === $b[2] ) ++$count;
			}
			return (string) $count;
		}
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
		if ( str_contains( $t, 'FOR UPDATE' ) && ! $this->transaction_open ) ++$this->unlocked_reads;
		$row = null;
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
			$assignment_key = (int) $b[0] . ':' . (string) $b[1];
			$row = $this->language_assignments[ $assignment_key ] ?? array( 'translator_user_id' => $this->assignment_translator_user_id, 'reviewer_user_id' => $this->assignment_reviewer_user_id );
		} elseif ( str_starts_with( $t, 'SELECT * FROM %i WHERE id = %d AND course_id = %d' ) ) {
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
		if ( str_starts_with( $t, 'SELECT id,parent_id FROM' ) ) {
			$rows = array();
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $b[0] ) $rows[] = array( 'id' => (int) $unit['id'], 'parent_id' => (int) $unit['parent_id'] );
			usort( $rows, static fn( $l, $r ) => $l['id'] <=> $r['id'] );
			return $rows;
		}
		if ( str_starts_with( $t, 'SELECT id,syllabus_id FROM' ) ) {
			$rows = array();
			foreach ( $this->attachments as $attachment ) if ( (int) $attachment['course_id'] === (int) $b[0] ) $rows[] = array( 'id' => (int) $attachment['id'], 'syllabus_id' => (int) $attachment['syllabus_id'] );
			return $rows;
		}
		if ( str_starts_with( $t, 'SELECT id, course_id, parent_id, sort_order, title, description' ) ) {
			$rows = array();
			foreach ( $this->syllabus as $unit ) {
				if ( (int) $unit['course_id'] !== (int) $b[0] ) continue;
				$rows[] = array(
					'id' => (int) $unit['id'], 'course_id' => (int) $unit['course_id'],
					'parent_id' => (int) ( $unit['parent_id'] ?? 0 ), 'sort_order' => (int) ( $unit['sort_order'] ?? 0 ),
					'title' => (string) ( $unit['title'] ?? '' ), 'description' => (string) ( $unit['description'] ?? '' ),
				);
			}
			return $rows;
		}
		if ( str_starts_with( $t, 'SELECT id, course_id, syllabus_id, sort_order, custom_title' ) ) {
			return array();
		}
		if ( str_contains( $t, 'iarf_lms_localizations' ) ) {
			return array_values( array_filter( $this->localizations, static fn( $row ) => (int) $row['course_id'] === (int) $b[0] && (string) $row['language_code'] === (string) $b[1] ) );
		}
		if ( str_contains( $t, 'iarf_lms_pages p' ) ) {
			if ( $this->fail_completion_read ) { $this->last_error = 'read failure'; return null; }
			$rows = array();
			foreach ( $this->pages as $page ) {
				if ( (int) $page['course_id'] !== (int) $b[1] ) continue;
				$translation = $this->translations[ (int) $page['id'] . ':' . $b[0] ] ?? null;
				$rows[] = array(
					'title' => (string) ( $page['title'] ?? '' ), 'body' => (string) ( $page['body'] ?? '' ),
					'body_hash' => (string) ( $page['body_hash'] ?? ''),
					'translation_status' => $translation['status'] ?? null,
					'source_body_hash' => $translation['source_body_hash'] ?? null,
				);
			}
			return $rows;
		}
		if ( str_contains( $t, 'iarf_lms_sections s' ) ) {
			return array();
		}
		if ( ! str_starts_with( $t, 'SELECT * FROM %i WHERE course_id = %d AND page_id = %d ORDER BY language_code ASC' ) ) {
			throw new RuntimeException( 'Unexpected get_results: ' . $t );
		}
		$rows = array();
		foreach ( $this->translations as $row ) {
			if ( (int) $row['course_id'] === (int) $b[1] && (int) $row['page_id'] === (int) $b[2] ) $rows[] = (object) $row;
		}
		usort( $rows, static fn( $left, $right ) => strcmp( (string) $left->language_code, (string) $right->language_code ) );
		return $rows;
	}

	public function get_col( string $sql ) {
		$p = $this->consume( $sql );
		$this->last_error = '';
		if ( str_starts_with( $p['sql'], 'SELECT language_code FROM' ) && ! str_contains( $p['sql'], 'translator_user_id' ) ) {
			return array_values( (array) ( $this->courses[ (int) $p['bindings'][0] ]['target_languages'] ?? array() ) );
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
		if ( ! str_ends_with( $table, 'iarf_lms_page_translations' ) ) throw new RuntimeException( 'Unexpected insert into ' . $table );
		if ( 'insert' === $this->fail ) return false;
		$key = (int) $data['page_id'] . ':' . $data['language_code'];
		if ( isset( $this->translations[ $key ] ) ) return 0;
		$this->translations[ $key ] = array( 'page_id' => (int) $data['page_id'] ) + $data;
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
		if ( ! str_ends_with( $table, 'iarf_lms_page_translations' ) ) throw new RuntimeException( 'Unexpected update of ' . $table );
		if ( 'update' === $this->fail ) return false;
		$key = (int) $where['page_id'] . ':' . $where['language_code'];
		if ( ! isset( $this->translations[ $key ] ) ) return 0;
		$this->translations[ $key ] = array_merge( $this->translations[ $key ], $data );
		return 1;
	}

	public function delete( $table, $where, $format = null ) {
		$this->last_error = '';
		if ( ! $this->transaction_open ) ++$this->outside_writes;
		if ( ! str_ends_with( $table, 'iarf_lms_page_translations' ) ) throw new RuntimeException( 'Unexpected delete from ' . $table );
		$key = (int) $where['page_id'] . ':' . $where['language_code'];
		if ( ! isset( $this->translations[ $key ] ) ) return 0;
		unset( $this->translations[ $key ] );
		return 1;
	}
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $root . '/services/class-course-structure-schema.php';
require_once $root . '/services/class-access-policy.php';
require_once $root . '/services/class-translation-access.php';
require_once $root . '/services/class-page-translation-service.php';

$checks = 0;
function translation_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function translation_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}
function as_translator( int $user ): void { $GLOBALS['test_user'] = $user; }
function revision_actions(): array {
	return array_values( array_filter( $GLOBALS['test_actions'], static fn( $action ) => 'iarf_lms_course_revision_advanced' === $action[0] ) );
}

$db = new Page_Translation_Test_DB();
$GLOBALS['wpdb'] = $db;
$db->courses[5] = array( 'id' => 5, 'title' => 'Course', 'status' => 'published', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 50, 'publication_state' => 'published', 'sync_state' => 'idle', 'target_languages' => array( 'de', 'pt-BR', 'ja' ) );
$db->syllabus = array( 10 => array( 'id' => 10, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 0 ) );
$db->attachments = array( array( 'id' => 137, 'course_id' => 5, 'syllabus_id' => 10 ) );
$db->enrollment  = array( 9 => 'active' );
$source_body = '<h2>Reading the sources</h2><p>One two three four.</p><h3>Later</h3><p>Five six.</p>';
$db->pages[100] = array(
	'id' => 100, 'course_id' => 5, 'syllabus_id' => 10, 'title' => 'Reader', 'sort_order' => 0,
	'body' => $source_body, 'body_hash' => hash( 'sha256', $source_body ),
	'word_count' => 12, 'outline' => json_encode( array( array( 'id' => 'h-reading-the-sources', 'level' => 2, 'text' => 'Reading the sources' ), array( 'id' => 'h-later', 'level' => 3, 'text' => 'Later' ) ) ),
	'updated_by' => 7, 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
);
$source_hash = $db->pages[100]['body_hash'];
$service = new IARF_LMS_Page_Translation_Service();
as_translator( 12 );
// The write guard fails closed without the access service, so the actor
// needs a real assignment in this fixture (any language the stub is
// asked about) rather than the class being absent.
$db->assignment_translator_user_id = 12;

// --- Reads before a row exists --------------------------------------------------
$listed = $service->list_translations( 5, 100 );
translation_check( is_array( $listed ) && 100 === $listed['page_id'] && array( 'title' => 'Reader', 'body_hash' => $source_hash ) === $listed['source'] && array() === $listed['translations'], 'the empty translation list shape differs' );
$missing = $service->get_translation( 5, 100, 'de' );
translation_check( translation_error( $missing, 'page_translation_not_found', 404 ) && $source_hash === $missing->get_error_data()['source']['body_hash'] && $source_body === $missing->get_error_data()['source']['body'], 'a missing translation does not return the source under source' );
translation_check( translation_error( $service->get_translation( 5, 999, 'de' ), 'page_not_found', 404 ), 'an unknown text is not 404 page_not_found' );
translation_check( translation_error( $service->get_translation( 5, 100, '??' ), 'invalid_content_language', 400 ), 'an unreadable language is not 400' );

// --- Create --------------------------------------------------------------------
$before = $db->fingerprint();
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'body' => '<p>x</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => str_repeat( 'a', 64 ), 'expected_revision' => 3 ), 12 ), 'page_translation_changed', 409 ), 'a hash sent for a new translation is not 409' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'body' => '<p>x</p>', 'expected_body_hash' => null, 'expected_revision' => 3 ), 12 ), 'source_body_hash_required', 428 ), 'a create without the source hash is not 428' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'body' => '<p>x</p>', 'source_body_hash' => 'nope', 'expected_body_hash' => null, 'expected_revision' => 3 ), 12 ), 'source_body_hash_invalid', 422 ), 'a malformed source hash is not 422' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'body' => '<p>x</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => 3 ), 12 ), 'page_title_required', 422 ), 'a create without a title is not 422' );
translation_check( translation_error( $service->save_translation( 5, 100, 'en', array( 'title' => 'Reader', 'source_body_hash' => $source_hash, 'expected_revision' => 3 ), 12 ), 'page_translation_source_language', 400 ), 'the source language is not refused' );
translation_check( translation_error( $service->save_translation( 5, 100, 'fr', array( 'title' => 'Lecteur', 'source_body_hash' => $source_hash, 'expected_revision' => 3 ), 12 ), 'course_target_language_required', 409 ), 'a language that is not a course target is not refused' );
translation_check( translation_error( $service->save_translation( 5, 100, 'xx', array( 'title' => 'X', 'source_body_hash' => $source_hash, 'expected_revision' => 3 ), 12 ), 'invalid_content_language', 400 ), 'a language outside the registry is not refused' );
translation_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a refused create wrote or notified' );

$dry = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'body' => '<h2>Die Quellen lesen</h2><p>Eins zwei drei vier.</p><h3>Später</h3><p>Fünf sechs.</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => 3, 'dry_run' => true ), 12 );
translation_check( is_array( $dry ) && true === $dry['dry_run'] && 3 === $dry['content_revision'] && 'draft' === $dry['status'] && '' !== (string) $dry['body_hash'], 'the create dry run shape differs' );
translation_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a create dry run wrote or notified' );

$created = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'body' => '<h2>Die Quellen lesen</h2><p>Eins zwei drei vier.</p><h3>Später</h3><p>Fünf sechs.</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => 3 ), 12 );
translation_check( is_array( $created ) && 4 === $created['content_revision'] && 'de' === $created['language'] && 'Leser' === $created['title'] && 'draft' === $created['status'] && false === $created['stale'], 'the created translation shape differs' );
translation_check( array( 'h-reading-the-sources', 'h-later' ) === array_column( $created['outline'], 'id' ) && false !== strpos( $created['body'], 'id="h-reading-the-sources"' ) && false !== strpos( $created['body'], 'id="h-later"' ), 'heading ids were not copied from the source by position' );
translation_check( array() === $created['checks'] && array() === $created['removed'] && false === $created['dry_run'], 'a matching translation reports checks or dry_run' );
translation_check( 10 === $created['word_count'] && 1 === $created['reading_minutes'], 'the German word count or reading time differs' );
translation_check( 12 === (int) $db->translations['100:de']['updated_by'] && 'draft' === $db->translations['100:de']['status'], 'the row does not record its actor or starts non-draft' );
translation_check( array( array( 'iarf_lms_course_revision_advanced', array( 5, 4 ), false ) ) === $GLOBALS['test_actions'], 'the revision action did not fire once, after commit' );
translation_check( 0 === $db->outside_writes && 0 === $db->unlocked_reads, 'a write or locking read ran outside the transaction' );

// A Japanese translation counts characters, not words.
$ja = $service->save_translation( 5, 100, 'ja', array( 'title' => '読者', 'body' => '<p>こんにちは世界</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => 4 ), 12 );
translation_check( is_array( $ja ) && 7 === $ja['word_count'], 'a Japanese translation did not count characters' );

// --- The list is limited to the caller's allowed languages ----------------------
$all_languages = $service->list_translations( 5, 100 );
translation_check( array( 'de', 'ja' ) === array_column( $all_languages['translations'], 'language' ), 'the unfiltered list does not carry every row' );
$only_ja = $service->list_translations( 5, 100, array( 'ja' ) );
translation_check( array( 'ja' ) === array_column( $only_ja['translations'], 'language' ) && 'Reader' === $only_ja['source']['title'], 'the list ignores the caller\'s languages' );
translation_check( array() === $service->list_translations( 5, 100, array( 'fr' ) )['translations'], 'a language the caller is not assigned to was listed' );

// --- A declared reviewer lists their language but may not save ----------------------
// User 13 reviews German only (not a manager); user 12 stays the translator everywhere.
$db->language_assignments = array(
	'5:de'    => array( 'translator_user_id' => 12, 'reviewer_user_id' => 13 ),
	'5:ja'    => array( 'translator_user_id' => 12, 'reviewer_user_id' => 0 ),
	'5:pt-BR' => array( 'translator_user_id' => 12, 'reviewer_user_id' => 0 ),
);
IARF_LMS_Translation_Access::reset_cache();
as_translator( 13 );
translation_check( array( 'de' ) === $service->readable_translation_languages( 5, 13 ), 'a declared reviewer does not read only their reviewed language' );
translation_check( array() === $service->allowed_translation_languages( 5, 13 ), 'a declared reviewer gained save languages' );
$reviewer_listed = $service->list_translations( 5, 100, $service->readable_translation_languages( 5, 13 ), 13 );
translation_check( array( 'de' ) === array_column( $reviewer_listed['translations'], 'language' ), 'a declared reviewer does not list their language\'s page translations' );
translation_check( true === ( $reviewer_listed['translations'][0]['can_approve'] ?? null ) && false === ( $reviewer_listed['translations'][0]['can_submit'] ?? null ), 'a declared reviewer\'s listed rights are not approve without submit' );
$translator_read = $service->get_translation( 5, 100, 'de', 12 );
translation_check( is_array( $translator_read ) && true === ( $translator_read['can_submit'] ?? null ) && false === ( $translator_read['can_approve'] ?? null ), 'a translator\'s read does not carry submit without approve' );
$reviewer_read = $service->get_translation( 5, 100, 'de', 13 );
translation_check( is_array( $reviewer_read ) && false === ( $reviewer_read['can_submit'] ?? null ) && true === ( $reviewer_read['can_approve'] ?? null ), 'a declared reviewer\'s read does not carry approve without submit' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser vom Rezensenten', 'source_body_hash' => $source_hash, 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 13 ), 'translation_access_denied', 403 ), 'a declared reviewer saved a page translation' );
translation_check( translation_error( $service->set_status( 5, 100, 'ja', 'ready', array( 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 13 ), 'page_translation_approval_required', 403 ), 'a declared reviewer of another language marked a page translation ready' );
$reviewer_ready = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 13 );
translation_check( is_array( $reviewer_ready ) && 'ready' === $reviewer_ready['status'] && true === ( $reviewer_ready['can_approve'] ?? null ), 'a declared reviewer could not mark their language\'s page translation ready' );
$reviewer_draft = $service->set_status( 5, 100, 'de', 'draft', array( 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 13 );
translation_check( is_array( $reviewer_draft ) && 'draft' === $reviewer_draft['status'], 'an approver could not return a ready text to draft' );
// A member with no role on the course reads nothing.
as_translator( 99 );
translation_check( array() === $service->readable_translation_languages( 5, 99 ), 'a member with no course role reads a translation language' );
translation_check( array() === $service->list_translations( 5, 100, $service->readable_translation_languages( 5, 99 ), 99 )['translations'], 'a member with no course role listed page translations' );
// Managers and administrators keep the unfiltered shortcut.
as_translator( 7 );
translation_check( null === $service->readable_translation_languages( 5, 7 ), 'a course manager does not keep the unfiltered readable shortcut' );
as_translator( 1 );
translation_check( null === $service->readable_translation_languages( 5, 1 ), 'an administrator does not keep the unfiltered readable shortcut' );
$db->language_assignments = array();
IARF_LMS_Translation_Access::reset_cache();
as_translator( 12 );

// --- Update --------------------------------------------------------------------
$rev = static function (): int { global $db; return (int) $db->courses[5]['content_revision']; };
// A title-only translation has no body yet: null matches, and ready needs a body.
$empty_created = $service->save_translation( 5, 100, 'pt-BR', array( 'title' => 'Leitor', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $empty_created ) && 'pt-BR' === $empty_created['language'] && '' === $empty_created['body'] && hash( 'sha256', '' ) === $empty_created['body_hash'] && 0 === $empty_created['word_count'] && 'draft' === $empty_created['status'], 'a title-only translation did not start empty' );
translation_check( translation_error( $service->set_status( 5, 100, 'pt-BR', 'ready', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator without approve marked an empty translation ready' );
translation_check( translation_error( $service->set_status( 5, 100, 'pt-BR', 'ready', array( 'expected_revision' => $rev() ), 7 ), 'page_translation_empty', 422 ), 'an empty translation was marked ready by an approver' );
$filled = $service->save_translation( 5, 100, 'pt-BR', array( 'body' => '<p>Olá</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $filled ) && '<p>Olá</p>' === $filled['body'] && 'draft' === $filled['status'], 'a null expected_body_hash did not match a title-only translation' );
$filled_ready = $service->set_status( 5, 100, 'pt-BR', 'ready', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $filled_ready ) && 'ready' === $filled_ready['status'], 'a filled translation could not be marked ready' );
$GLOBALS['test_actions'] = array();
$de = $db->translations['100:de'];
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'body' => '<p>Neu</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev() ), 12 ), 'page_translation_changed', 409 ) && $de['body_hash'] === $service->get_translation( 5, 100, 'de' )['body_hash'], 'null expected_body_hash matched an existing translation' );
$stale = $service->save_translation( 5, 100, 'de', array( 'body' => '<p>Neu</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => str_repeat( 'a', 64 ), 'expected_revision' => $rev() ), 12 );
translation_check( translation_error( $stale, 'page_translation_changed', 409 ) && $de['body_hash'] === $stale->get_error_data()['body_hash'], 'a stale translation hash is not 409 with body_hash' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'body' => '<p>Neu</p>', 'expected_body_hash' => $de['body_hash'], 'expected_revision' => $rev() ), 12 ), 'source_body_hash_required', 428 ), 'an update with a body lost the source hash requirement' );
translation_check( translation_error( $service->save_translation( 5, 100, 'de', array( 'body' => '<p>Neu</p>', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 12 ), 'expected_body_hash_required', 428 ), 'an update with a body and no translation hash key is not 428' );
$before_save = $rev();
$saved = $service->save_translation( 5, 100, 'de', array( 'body' => '<h2>Quellen</h2><p>Neu</p>', 'title' => 'Leser (neu)', 'source_body_hash' => $source_hash, 'expected_body_hash' => $de['body_hash'], 'expected_revision' => $before_save ), 12 );
translation_check( is_array( $saved ) && $before_save + 1 === $saved['content_revision'] && 'Leser (neu)' === $saved['title'] && 'draft' === $saved['status'], 'a save did not write title and body' );
translation_check( array( 'h-reading-the-sources' ) === array_column( $saved['outline'], 'id' ) && array( 'translation_headings_differ' ) === array_column( $saved['checks'], 'code' ), 'a heading-count difference is not a check with the copied id' );
$unchanged = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser (neu)', 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $unchanged ) && $rev() === $unchanged['content_revision'], 'a no-op save advanced the revision' );
$renamed = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $renamed ) && 'Leser' === $renamed['title'] && false !== strpos( $renamed['body'], 'Neu' ), 'a title-only save touched the body' );
translation_check( 2 === count( revision_actions() ), 'the body save and the title save did not each advance the revision once' );

// Staleness follows the source hash the translator worked from.
$db->pages[100]['body'] = '<p>Changed source.</p>';
$db->pages[100]['body_hash'] = hash( 'sha256', '<p>Changed source.</p>' );
$stale_row = $service->get_translation( 5, 100, 'de' );
translation_check( is_array( $stale_row ) && true === $stale_row['stale'] && $source_hash === $stale_row['source_body_hash'], 'a moved source is not reported as stale' );
$db->pages[100]['body'] = $source_body;
$db->pages[100]['body_hash'] = $source_hash;

// --- Status -------------------------------------------------------------------
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'published', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_status_invalid', 400 ), 'an unknown status is not 400' );
translation_check( translation_error( $service->set_status( 5, 100, 'fr', 'ready', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_not_found', 404 ), 'a status change on a missing row is not 404' );
// A translator without approve sends for review and withdraws that request,
// but only an approver marks ready: staff (1) and the course manager (7) may.
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator without approve marked a draft ready' );
$in_review = $service->set_status( 5, 100, 'de', 'in_review', array( 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $in_review ) && 'in_review' === $in_review['status'] && 'in_review' === $db->translations['100:de']['status'], 'a translator could not send a draft for review' );
translation_check( 0 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'a text in review counted towards completion' );
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator without approve marked a text in review ready' );
$withdrawn = $service->set_status( 5, 100, 'de', 'draft', array( 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $withdrawn ) && 'draft' === $withdrawn['status'], 'a submitter could not withdraw a text from review to draft' );
$before_ready = $rev();
$ready = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $before_ready ), 1 );
translation_check( is_array( $ready ) && 'ready' === $ready['status'] && $before_ready + 1 === $ready['content_revision'] && 'ready' === $db->translations['100:de']['status'] && true === ( $ready['can_approve'] ?? null ) && true === ( $ready['can_submit'] ?? null ), 'a status change to ready by staff differs' );
translation_check( 50 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'marking a text ready did not recalculate the stored completion figure' );
$revision_after_ready = $rev();
$noop = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $revision_after_ready ), 1 );
translation_check( is_array( $noop ) && $revision_after_ready === $noop['content_revision'] && $revision_after_ready === $rev(), 'a no-op status change advanced the revision' );
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'draft', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator returned a ready text to draft without approve' );
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'in_review', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator sent a ready text for review without approve' );
$draft_again = $service->set_status( 5, 100, 'de', 'draft', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $draft_again ) && 'draft' === $draft_again['status'] && $revision_after_ready + 1 === $draft_again['content_revision'], 'a status change back to draft by the course manager differs' );
translation_check( 0 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'returning a text to draft did not recalculate the stored completion figure' );
// A failed completion read keeps the previously stored figure and rolls back.
$db->fail_completion_read = true;
$blocked_read = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 7 );
$db->fail_completion_read = false;
translation_check( is_wp_error( $blocked_read ) && 'draft' === $db->translations['100:de']['status'] && 0 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'a failed completion read stored a partial figure or kept the write' );

// --- A save by a non-approver sends a ready text back for review ----------------
$ready_again = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $ready_again ) && 'ready' === $ready_again['status'], 'the course manager could not mark the text ready again' );
$rev_before_dry = $rev();
$dry_demoted = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser (Entwurf)', 'source_body_hash' => $source_hash, 'expected_revision' => $rev_before_dry, 'dry_run' => true ), 12 );
translation_check( is_array( $dry_demoted ) && true === $dry_demoted['dry_run'] && 'in_review' === $dry_demoted['status'] && in_array( 'translation_sent_for_review', array_column( $dry_demoted['checks'], 'code' ), true ), 'a dry-run save by a non-approver did not preview the demotion of a ready text' );
translation_check( 'ready' === $db->translations['100:de']['status'] && $rev_before_dry === $rev(), 'a dry-run demotion wrote or advanced the revision' );
$demoted = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser (Entwurf)', 'source_body_hash' => $source_hash, 'expected_revision' => $rev_before_dry ), 12 );
translation_check( is_array( $demoted ) && 'in_review' === $demoted['status'] && $rev_before_dry + 1 === $demoted['content_revision'] && in_array( 'translation_sent_for_review', array_column( $demoted['checks'], 'code' ), true ), 'a save by a non-approver did not send a ready text for review in its response' );
translation_check( 'in_review' === $db->translations['100:de']['status'] && 0 === ( $db->course_languages['5:de']['completion_percent'] ?? null ), 'the demoted text was not stored in review or still counted complete' );
$ready_third = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $ready_third ) && 'ready' === $ready_third['status'], 'the course manager could not re-mark the edited text ready' );
$kept = $service->save_translation( 5, 100, 'de', array( 'title' => 'Leser (freigegeben)', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $kept ) && 'ready' === $kept['status'] && 'ready' === $db->translations['100:de']['status'] && ! in_array( 'translation_sent_for_review', array_column( $kept['checks'], 'code' ), true ), 'a save by an approver did not keep a ready text ready' );
$restored_draft = $service->set_status( 5, 100, 'de', 'draft', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $restored_draft ) && 'draft' === $restored_draft['status'], 'the course manager could not restore the draft after the demotion checks' );

// --- Publication candidate -----------------------------------------------------
$db->revisions[] = array( 'id' => 60, 'course_id' => 5, 'revision_state' => 'candidate', 'created_at' => '2026-12-06 10:15:00' );
$GLOBALS['test_actions'] = array();
$before = $db->fingerprint();
$blocked = $service->save_translation( 5, 100, 'de', array( 'title' => 'Während', 'expected_revision' => $rev() ), 12 );
translation_check( translation_error( $blocked, 'publication_candidate_active', 409 ) && '2026-12-06T10:15:00Z' === $blocked->get_error_data()['since'], 'a save during a publication is not 409 with since' );
translation_check( translation_error( $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 7 ), 'publication_candidate_active', 409 ), 'a status change during a publication was not refused' );
translation_check( translation_error( $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $rev() ), 12 ), 'publication_candidate_active', 409 ), 'a delete during a publication was not refused' );
translation_check( $before === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a refused write wrote or notified' );
$dry_during = $service->save_translation( 5, 100, 'de', array( 'title' => 'Während', 'expected_revision' => $rev(), 'dry_run' => true ), 12 );
translation_check( is_array( $dry_during ) && true === $dry_during['dry_run'] && $before === $db->fingerprint(), 'a dry run was refused for a publication or wrote' );
$before_supersede = $rev();
$superseding = $service->save_translation( 5, 100, 'de', array( 'title' => 'Während', 'expected_revision' => $before_supersede, 'supersede_candidate' => true ), 12 );
translation_check( is_array( $superseding ) && $before_supersede + 1 === $superseding['content_revision'] && array( array( 'iarf_lms_course_revision_advanced', array( 5, $before_supersede + 1 ), false ) ) === $GLOBALS['test_actions'], 'supersede_candidate did not save and fire the action after commit' );
$db->revisions = array();

// --- Rollback -----------------------------------------------------------------
foreach ( array( 'update', 'advance' ) as $fault ) {
	$GLOBALS['test_actions'] = array();
	$db->fail = $fault;
	$before   = $db->fingerprint();
	$failed   = $service->save_translation( 5, 100, 'de', array( 'title' => 'Rolled back', 'expected_revision' => $rev() ), 12 );
	translation_check( is_wp_error( $failed ) && $before === $db->fingerprint() && array() === $GLOBALS['test_actions'] && false === $db->transaction_open, "a {$fault} failure was not rolled back silently" );
}
$db->fail = '';

// --- Delete -------------------------------------------------------------------
$before_dry = $db->fingerprint();
$GLOBALS['test_actions'] = array();
$dry_revision = $rev();
$dry_delete = $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $dry_revision, 'dry_run' => true ), 12 );
translation_check( array( 'deleted' => false, 'dry_run' => true, 'page_id' => 100, 'language' => 'de', 'content_revision' => $dry_revision ) === $dry_delete && $before_dry === $db->fingerprint() && array() === $GLOBALS['test_actions'], 'a delete dry run deleted, wrote or notified' );
translation_check( translation_error( $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $dry_revision - 1, 'dry_run' => true ), 12 ), 'course_revision_conflict', 409 ), 'a delete dry run skipped the revision check' );
$before_delete = $rev();
$deleted = $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $before_delete ), 12 );
translation_check( array( 'deleted' => true, 'page_id' => 100, 'language' => 'de', 'content_revision' => $before_delete + 1 ) === $deleted && ! isset( $db->translations['100:de'] ), 'the delete shape or effect differs' );
translation_check( translation_error( $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_not_found', 404 ), 'deleting a deleted translation is not 404' );
$recreated = $service->save_translation( 5, 100, 'de', array( 'title' => 'Wieder da', 'body' => '<p>Ein Text.</p>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $recreated ) && isset( $db->translations['100:de'] ), 'the translator could not recreate the German text for the delete check: ' . ( is_wp_error( $recreated ) ? $recreated->get_error_code() : 'no error' ) );
$ready_for_delete = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $ready_for_delete ) && 'ready' === $ready_for_delete['status'], 'the course manager could not mark a text ready before the delete check' );
$ready_before_refused_delete = $db->fingerprint();
translation_check( translation_error( $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $rev() ), 12 ), 'page_translation_approval_required', 403 ), 'a translator deleted a text an approver had marked ready' );
translation_check( $ready_before_refused_delete === $db->fingerprint() && isset( $db->translations['100:de'] ), 'a refused delete of a ready text removed or wrote the row' );
$approved_delete = $service->delete_translation( 5, 100, 'de', array( 'expected_revision' => $rev() ), 7 );
translation_check( is_array( $approved_delete ) && true === $approved_delete['deleted'] && ! isset( $db->translations['100:de'] ), 'an approver could not delete a ready text' );

// --- Without version 2 --------------------------------------------------------
$db->set_tables( true, false );
translation_check( translation_error( $service->list_translations( 5, 100 ), 'page_translations_unavailable', 503 ), 'a read without the translation table is not 503' );
translation_check( translation_error( $service->get_translation( 5, 100, 'ja' ), 'page_translations_unavailable', 503 ), 'a single read without the translation table is not 503' );
translation_check( translation_error( $service->save_translation( 5, 100, 'ja', array( 'title' => '読者', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 12 ), 'page_translations_unavailable', 503 ), 'a write without the translation table is not 503' );
translation_check( true === IARF_LMS_Course_Structure_Schema::pages_ready() && false === IARF_LMS_Course_Structure_Schema::translations_ready(), 'a version-1 site no longer serves texts' );
$db->set_tables( true, true );

// --- The switch off ------------------------------------------------------------
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array();
translation_check( translation_error( $service->save_translation( 5, 100, 'ja', array( 'title' => '読者', 'source_body_hash' => $source_hash, 'expected_revision' => $rev() ), 12 ), 'course_structure_disabled', 403 ), 'a write with the switch off is not 403' );
translation_check( translation_error( $service->list_translations( 5, 100 ), 'page_not_found', 404 ), 'a read with the switch off is not 404' );
$GLOBALS['iarf_test_options']['iarf_lms_course_structure_canary_course_ids'] = array( 5 );

// --- Published-entry matching (the read side) ----------------------------------
$entry = array( 'id' => 100, 'translations' => array(
	array( 'language' => 'de', 'title' => 'Leser', 'body_hash' => str_repeat( 'a', 64 ), 'word_count' => 6 ),
	array( 'language' => 'pt-BR', 'title' => 'Leitor', 'body_hash' => str_repeat( 'b', 64 ), 'word_count' => 5 ),
	array( 'language' => 'pt-PT', 'title' => 'Leitor (PT)', 'body_hash' => str_repeat( 'c', 64 ), 'word_count' => 4 ),
) );
translation_check( 'pt-BR' === IARF_LMS_Page_Translation_Service::published_entry( $entry, 'pt-br', 'en' )['language'], 'a translation is not matched exactly and case-insensitively' );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry, 'pt', 'en' ), 'a bare primary subtag picked one region translation' );
translation_check( 'pt-BR' === IARF_LMS_Page_Translation_Service::published_entry( $entry, 'pt-BR', 'en' )['language'] && 'pt-PT' === IARF_LMS_Page_Translation_Service::published_entry( $entry, 'pt-PT', 'en' )['language'], 'the exact regional translations are not followed' );
$entry_with_bare = $entry;
$entry_with_bare['translations'][] = array( 'language' => 'pt', 'title' => 'Leitor (geral)', 'body_hash' => str_repeat( 'd', 64 ), 'word_count' => 3 );
translation_check( 'pt' === IARF_LMS_Page_Translation_Service::published_entry( $entry_with_bare, 'pt', 'en' )['language'], 'an exact bare-language row was not used' );
$entry_zh = array( 'id' => 100, 'translations' => array( array( 'language' => 'zh-Hans', 'title' => '读者', 'body_hash' => str_repeat( 'e', 64 ), 'word_count' => 2 ) ) );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry_zh, 'zh-Hant', 'en' ), 'a different script matched across scripts' );
$entry_en = array( 'id' => 100, 'translations' => array( array( 'language' => 'en-GB', 'title' => 'Reader (UK)', 'body_hash' => str_repeat( 'f', 64 ), 'word_count' => 2 ) ) );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry_en, 'en', 'en' ), 'a source-language reader got a regional source-language translation' );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry_en, 'en-AU', 'en' ), 'another regional source-language fallback crossed to a translation' );
translation_check( 'en-GB' === IARF_LMS_Page_Translation_Service::published_entry( $entry_en, 'en-GB', 'en' )['language'], 'the exact regional translation was not used' );
$entry_en_plain = array( 'id' => 100, 'translations' => array( array( 'language' => 'en', 'title' => 'Reader', 'body_hash' => str_repeat( 'g', 64 ), 'word_count' => 2 ) ) );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry_en_plain, 'en-GB', 'en-GB' ), 'a source variant request picked a primary-only translation' );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry_en_plain, 'en', 'en-GB' ), 'a primary-only request picked a translation over a regional source' );
translation_check( null === IARF_LMS_Page_Translation_Service::published_entry( $entry, 'fr', 'en' ) && null === IARF_LMS_Page_Translation_Service::published_entry( $entry, '', 'en' ), 'a missing or unreadable language matched a translation' );
$page = array( 'pages' => array( array( 'id' => 100, 'syllabus_id' => 10, 'title' => 'Reader', 'sort_order' => 0, 'reading_minutes' => 2, 'word_count' => 12 ) ) );
$structure = IARF_LMS_Page_Translation_Service::localise_published_structure( $page, 'pt-BR', array( $entry ), 'en' );
translation_check( 'Leitor' === $structure['pages'][0]['title'] && 5 === $structure['pages'][0]['word_count'] && 1 === $structure['pages'][0]['reading_minutes'], 'structure titles did not follow the published translation' );
$structure_bare = IARF_LMS_Page_Translation_Service::localise_published_structure( $page, 'pt', array( $entry ), 'en' );
translation_check( 'Reader' === $structure_bare['pages'][0]['title'] && 12 === $structure_bare['pages'][0]['word_count'], 'a bare primary subtag picked a structure translation' );
$structure_zh = IARF_LMS_Page_Translation_Service::localise_published_structure( $page, 'zh-Hant', array( $entry_zh ), 'en' );
translation_check( 'Reader' === $structure_zh['pages'][0]['title'], 'the structure crossed to another script' );
$structure_en = IARF_LMS_Page_Translation_Service::localise_published_structure( $page, 'en', array( $entry_en ), 'en' );
translation_check( 'Reader' === $structure_en['pages'][0]['title'] && 12 === $structure_en['pages'][0]['word_count'], 'the structure served a regional source-language translation to a source reader' );

// --- Figures in translations (P6) ----------------------------------------------------
IARF_Media_Registry::$objects[12] = array( 'id' => 80, 'state' => 'ready', 'mime_type' => 'image/jpeg', 'viewers' => array( 12 ) );
$db->figure_attachments = array( 12 );
$db->courses[5]['target_languages'][] = 'fr';
$figure_body = '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="Fluss"></figure>';
$unknown     = $service->save_translation( 5, 100, 'fr', array( 'title' => 'Lecteur', 'body' => '<figure class="iarf-figure"><img data-iarf-attachment-id="99" alt="x"></figure>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev() ), 12 );
translation_check( translation_error( $unknown, 'page_figure_unknown', 422 ) && 'body > figure[1] > img[1]' === $unknown->get_error_data()['path'], 'an unknown figure in a translation was not refused at its path' );
$no_alt = $service->save_translation( 5, 100, 'fr', array( 'title' => 'Lecteur', 'body' => '<figure class="iarf-figure"><img data-iarf-attachment-id="12"></figure>', 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev(), 'dry_run' => true ), 12 );
translation_check( is_array( $no_alt ) && 'image_without_alt' === ( $no_alt['checks'][0]['code'] ?? '' ) && 'body > figure[1] > img[1]' === $no_alt['checks'][0]['anchor'], 'a translation save did not report image_without_alt at the image path' );
$with_figure = $service->save_translation( 5, 100, 'fr', array( 'title' => 'Lecteur', 'body' => $figure_body, 'source_body_hash' => $source_hash, 'expected_body_hash' => null, 'expected_revision' => $rev() ), 12 );
translation_check( is_array( $with_figure ) && hash( 'sha256', $figure_body ) === $with_figure['body_hash'] && false !== strpos( $with_figure['body'], 'src="https://media.test/80/large"' ), 'a saved translation figure was not signed on the write receipt' );
$figure_read = $service->get_translation( 5, 100, 'fr' );
translation_check( is_array( $figure_read ) && false !== strpos( $figure_read['body'], 'src="https://media.test/80/large"' ) && false !== strpos( $figure_read['body'], 'width="1024"' ) && hash( 'sha256', $figure_body ) === $figure_read['body_hash'], 'a translation figure was not signed on read or its hash moved' );
$db->translations['100:fr']['body'] = '<figure class="iarf-figure"><img data-iarf-attachment-id="14" alt="Weg"></figure>';
$db->translations['100:fr']['body_hash'] = hash( 'sha256', $db->translations['100:fr']['body'] );
$gone = $service->get_translation( 5, 100, 'fr' );
translation_check( is_array( $gone ) && false !== strpos( $gone['body'], 'data-iarf-missing="1"' ) && false === strpos( $gone['body'], 'src=' ), 'a missing translation figure was not marked missing' );
$db->figure_attachments = array();

// --- Session-scoped read of one text (R2) ------------------------------------
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
require_once $root . '/helpers/lms-db-installer.php';
require_once $root . '/services/class-access-policy.php';
require_once $root . '/services/class-translation-access.php';
$db->syllabus[20] = array( 'id' => 20, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 1 );
$db->pages[101] = array(
	'id' => 101, 'course_id' => 5, 'syllabus_id' => 20, 'title' => 'Other reader', 'sort_order' => 1,
	'body' => $source_body, 'body_hash' => $source_hash, 'word_count' => 12, 'outline' => '[]',
	'updated_by' => 7, 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
);
$db->translations['101:de'] = array(
	'page_id' => 101, 'course_id' => 5, 'language_code' => 'de', 'title' => 'Anderer Leser',
	'body' => '<p>Anderer Text.</p>', 'body_hash' => hash( 'sha256', '<p>Anderer Text.</p>' ), 'word_count' => 2,
	'outline' => '[]', 'source_body_hash' => $source_hash, 'status' => 'draft', 'updated_by' => 12, 'updated_at' => '2026-12-08 10:00:00',
);
$db->translations['100:de'] = array(
	'page_id' => 100, 'course_id' => 5, 'language_code' => 'de', 'title' => 'Leser',
	'body' => '<p>Leser Text.</p>', 'body_hash' => hash( 'sha256', '<p>Leser Text.</p>' ), 'word_count' => 2,
	'outline' => '[]', 'source_body_hash' => $source_hash, 'status' => 'draft', 'updated_by' => 12, 'updated_at' => '2026-12-08 10:00:00',
);
$db->assignment_translator_user_id = 0;
$db->assignment_reviewer_user_id = 0;
$GLOBALS['test_meta'][12]['iarf_translation_review_grants'] = json_encode( array( 'v' => 1, 'grants' => array( array(
	'id' => 'g000000000012', 'language' => 'de', 'role' => 'editor',
	'scope' => array( 'owner' => 'network', 'refs' => array( 'session.10' ) ),
	'expires_at' => null, 'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z',
	'granted_via' => 'person', 'assignment' => null, 'note' => '',
) ) ) );
IARF_LMS_Translation_Access::reset_cache();
IARF_Translation_Review_V1::reset_request_cache();
try {
	translation_check( is_array( $service->get_translation( 5, 100, 'de', 12 ) ), 'a session-scoped reader cannot read their own session text' );
	translation_check( array( 'de' ) === $service->readable_translation_languages( 5, 12 ), 'a session-scoped reader does not read only their session language' );
	translation_check( array( 'de' ) === array_column( $service->list_translations( 5, 100, $service->readable_translation_languages( 5, 12 ), 12 )['translations'], 'language' ), 'a session-scoped reader does not list their session text' );
	translation_check( array() === $service->list_translations( 5, 101, $service->readable_translation_languages( 5, 12 ), 12 )['translations'], 'a session-scoped reader listed another session text' );
	translation_check( translation_error( $service->get_translation( 5, 101, 'de', 12 ), 'page_not_found', 404 ), 'a session-scoped reader read another session text' );
	translation_check( is_array( $service->get_translation( 5, 101, 'de', 7 ) ), 'the manager cannot read the other session text' );
} catch ( Throwable $error ) {
	translation_check( false, 'session-scoped text read threw: ' . $error->getMessage() );
}

// The write guard fails closed for an anonymous actor.
$anonymous_save = $service->save_translation( 5, 100, 'de', array( 'title' => 'Anon', 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 0 );
translation_check( translation_error( $anonymous_save, 'translation_access_denied', 403 ), 'an anonymous actor save was not refused with translation_access_denied' );
$anonymous_status = $service->set_status( 5, 100, 'de', 'ready', array( 'expected_revision' => (int) $db->courses[5]['content_revision'] ), 0 );
translation_check( translation_error( $anonymous_status, 'translation_access_denied', 403 ), 'an anonymous actor status change was not refused with translation_access_denied' );

// The outline's one read: each named text's status in one language, the rule the text review uses.
as_translator( 12 );
$readable = $service->readable_translation_languages( 5, 12 );
$statuses = $service->list_text_statuses( 5, 'de', array( 100, 100, 999, 0 ), $readable, 12 );
$de_row   = $db->translations['100:de'];
translation_check( 1 === count( $statuses ) && 100 === $statuses[0]['page_id'], 'a text is listed once, and an unknown id is skipped' );
translation_check( $de_row['status'] === $statuses[0]['status'] && ( $de_row['source_body_hash'] !== $db->pages[100]['body_hash'] ) === $statuses[0]['stale'], 'the status and staleness match the text review' );
$db->pages[100]['body_hash'] = str_repeat( 'b', 64 );
translation_check( true === $service->list_text_statuses( 5, 'de', array( 100 ), $readable, 12 )[0]['stale'], 'a changed source makes the translation stale' );
$db->pages[100]['body_hash'] = $source_hash;
translation_check( array() === $service->list_text_statuses( 5, 'it', array( 100 ), $readable, 12 ), 'a language with no row lists nothing' );
translation_check( array() === $service->list_text_statuses( 5, 'de', array(), $readable, 12 ), 'no ids list nothing' );
translation_check( array() === $service->list_text_statuses( 5, 'de', array( 100 ), array( 'fr' ), 12 ), 'a language the caller may not read lists nothing' );
// The outline names every text it shows: a translated text after 200 other ids is still listed.
$many   = range( 1000, 1199 );
$many[] = 100;
translation_check( 1 === count( $service->list_text_statuses( 5, 'de', $many, $readable, 12 ) ), 'a translated text after 200 other ids is still listed' );

echo "LMS page translation service: {$checks} checks passed.\n";
