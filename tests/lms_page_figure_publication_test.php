<?php
/**
 * Publication sync of text-figure media references (P6): publication sets the
 * course's published figures to exactly the attachments named by the versions
 * the snapshot serves (source and translations), adds and removes, bumps the
 * object policy generation on every change, and never touches the working
 * references or the course-image references. Course deletion removes both text
 * figure roles only.
 *
 * Real media registry and figure media service on a small in-memory $wpdb.
 *
 *   php ../tests/lms_page_figure_publication_test.php
 */

declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

final class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function sanitize_mime_type( $value ) { return strtolower( (string) $value ); }
function sanitize_file_name( $value ) { return (string) $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-000000000000'; }
function as_schedule_single_action( $when, $hook, $args = array(), $group = '' ) {
	$GLOBALS['retries'][] = array( $when, $hook, $args, $group );
	return count( $GLOBALS['retries'] );
}
final class IARF_LMS_Publication_Service {
	public static $snapshot = null;
	public static $fail_with_last_error = false;
	public function get_published_snapshot( $course_id ) {
		if ( self::$fail_with_last_error ) {
			global $wpdb;
			$wpdb->last_error = 'snapshot read failure';
		}
		return self::$snapshot;
	}
}
final class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) {
		$parts = explode( '-', str_replace( '_', '-', trim( (string) $code ) ) );
		if ( '' === $parts[0] ) return '';
		$parts[0] = strtolower( $parts[0] );
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index ) continue;
			$parts[ $index ] = 2 === strlen( $part ) ? strtoupper( $part ) : $part;
		}
		$normalized = implode( '-', $parts );
		return preg_match( '/^[a-z]{2,8}(-[A-Za-z0-9]{1,8})*$/D', $normalized ) ? $normalized : '';
	}
}
function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }

final class Figure_Sync_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $objects = array();
	public $references = array();
	public $versions = array();
	public $insert_id = 0;
	public $fail_read = false;
	public $fail_versions = false;
	private $next_reference = 1;

	public function prepare( $query, ...$arguments ) {
		$bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
		$index    = 0;
		$prepared = preg_replace_callback(
			'/%([sid])/',
			static function ( $match ) use ( $bindings, &$index ) {
				$value = $bindings[ $index++ ];
				if ( 'd' === $match[1] ) return (string) (int) $value;
				if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
		return $prepared;
	}

	private function objects_rows( $sql ) {
		if ( preg_match( '/legacy_attachment_id = (\d+)/', $sql, $match ) ) {
			foreach ( $this->objects as $object ) if ( (int) $object['legacy_attachment_id'] === (int) $match[1] ) return $object;
			return null;
		}
		if ( preg_match( '/WHERE id = (\d+)/', $sql, $match ) ) return $this->objects[ (int) $match[1] ] ?? null;
		return null;
	}

	public function get_row( $sql, $output = null ) {
		if ( str_contains( $sql, 'iarf_media_references' ) ) {
			if ( preg_match( "/object_id = (\d+) AND reference_type = '([^']*)' AND reference_id = (\d+) AND reference_sub_id = (\d+) AND role = '([^']*)'/", $sql, $match ) ) {
				foreach ( $this->references as $reference ) {
					if ( (int) $reference['object_id'] === (int) $match[1] && $reference['reference_type'] === $match[2]
						&& (int) $reference['reference_id'] === (int) $match[3] && (int) $reference['reference_sub_id'] === (int) $match[4]
						&& $reference['role'] === $match[5] ) return $reference;
				}
			}
			return null;
		}
		$row = $this->objects_rows( $sql );
		return null === $row ? null : ( ARRAY_A === $output ? $row : (object) $row );
	}

	public function get_results( $sql, $output = null ) {
		$rows = array();
		if ( $this->fail_read && str_contains( $sql, 'iarf_media_references' ) ) {
			$this->last_error = 'read failure';
			return array();
		}
		if ( str_contains( $sql, 'iarf_media_references' ) ) {
			foreach ( $this->references as $reference ) {
				if ( preg_match( '/object_id = (\d+)/', $sql, $match ) && (int) $reference['object_id'] !== (int) $match[1] ) continue;
				if ( preg_match( "/reference_type = '([^']*)' AND reference_id = (\d+) AND role = '([^']*)'/", $sql, $match ) ) {
					if ( $reference['reference_type'] !== $match[1] || (int) $reference['reference_id'] !== (int) $match[2] || $reference['role'] !== $match[3] ) continue;
					$rows[] = array( 'id' => (int) $reference['id'], 'object_id' => (int) $reference['object_id'] );
					continue;
				}
				$rows[] = $reference;
			}
		}
		return $rows;
	}

	public function get_var( $sql ) {
		if ( $this->fail_versions && str_contains( $sql, 'iarf_lms_page_versions' ) ) {
			$this->last_error = 'read failure';
			return null;
		}
		if ( preg_match( '/SELECT object_id FROM wp_iarf_media_references WHERE id = (\d+)/', $sql, $match ) ) {
			foreach ( $this->references as $reference ) if ( (int) $reference['id'] === (int) $match[1] ) return (string) $reference['object_id'];
			return null;
		}
		if ( str_contains( $sql, 'iarf_lms_page_versions' ) ) {
			foreach ( $this->versions as $version ) {
				if ( (int) $version['course_id'] === (int) $this->bind( $sql, 1 )
					&& (int) $version['page_id'] === (int) $this->bind( $sql, 2 )
					&& $version['language_code'] === $this->bind_string( $sql, 1 )
					&& $version['body_hash'] === $this->bind_string( $sql, 2 ) ) return $version['body'];
			}
			return null;
		}
		return null;
	}

	private function bind( $sql, $position ) {
		preg_match_all( '/(?:course_id|page_id) = (\d+)/', $sql, $matches );
		return $matches[1][ $position - 1 ] ?? 0;
	}
	private function bind_string( $sql, $position ) {
		preg_match_all( "/language_code = '([^']*)'|body_hash = '([^']*)'/", $sql, $matches );
		$values = array();
		foreach ( $matches[0] as $index => $match ) {
			$values[] = '' !== $matches[1][ $index ] ? $matches[1][ $index ] : $matches[2][ $index ];
		}
		return $values[ $position - 1 ] ?? '';
	}

	public function query( $sql ) {
		if ( preg_match( '/UPDATE wp_iarf_media_objects SET policy_generation = policy_generation \+ 1, updated_at = \'([^\']+)\' WHERE id = (\d+)/', $sql, $match ) ) {
			$id = (int) $match[2];
			if ( ! isset( $this->objects[ $id ] ) ) return 0;
			++$this->objects[ $id ]['policy_generation'];
			$this->objects[ $id ]['updated_at'] = $match[1];
			return 1;
		}
		if ( preg_match( '/DELETE FROM wp_iarf_media_references WHERE id = (\d+)/', $sql, $match ) ) {
			foreach ( $this->references as $key => $reference ) if ( (int) $reference['id'] === (int) $match[1] ) { unset( $this->references[ $key ] ); return 1; }
			return 0;
		}
		throw new RuntimeException( 'Unexpected query: ' . $sql );
	}

	public function insert( $table, $data ) {
		$reference = array(
			'id'                => $this->next_reference++,
			'object_id'         => (int) $data['object_id'],
			'reference_type'    => (string) $data['reference_type'],
			'reference_id'      => (int) $data['reference_id'],
			'reference_sub_id'  => (int) $data['reference_sub_id'],
			'role'              => (string) $data['role'],
			'visibility'        => (string) $data['visibility'],
			'owner_user_id'     => (int) $data['owner_user_id'],
			'group_id'          => (int) $data['group_id'],
		);
		$this->references[] = $reference;
		$this->insert_id = $reference['id'];
		return 1;
	}

	public function update( $table, $data, $where ) {
		foreach ( $this->references as $key => $reference ) {
			if ( (int) $reference['id'] !== (int) $where['id'] ) continue;
			$this->references[ $key ] = array_merge( $reference, $data );
			return 1;
		}
		return 0;
	}

	public function delete( $table, $where ) {
		if ( isset( $where['id'] ) ) {
			foreach ( $this->references as $key => $reference ) if ( (int) $reference['id'] === (int) $where['id'] ) { unset( $this->references[ $key ] ); return 1; }
			return 0;
		}
		return 0;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-figures.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-figure-media-service.php';

$checks = 0;
function figure_publication_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
	++$checks;
}

$db = new Figure_Sync_DB();
$GLOBALS['wpdb'] = $db;
$object = static function ( $id, $attachment_id, $generation = 1 ) {
	return array(
		'id' => $id, 'uuid' => sprintf( '00000000-0000-4000-8000-%012d', $id ), 'legacy_attachment_id' => $attachment_id,
		'owner_user_id' => 7, 'kind' => 'app_media', 'original_name' => 'figure.png', 'mime_type' => 'image/png',
		'bytes' => 100, 'checksum_sha256' => str_repeat( 'a', 64 ), 'storage_driver' => 'local', 'storage_key' => 'figures/' . $id,
		'encryption_key_id' => '', 'state' => 'ready', 'source_generation' => 1, 'policy_generation' => $generation,
		'metadata' => '[]',
	);
};
$db->objects[80] = $object( 80, 12 );
$db->objects[81] = $object( 81, 13 );
$db->objects[82] = $object( 82, 14 );
$db->references[] = array( 'id' => 100, 'object_id' => 80, 'reference_type' => 'lms_course', 'reference_id' => 5, 'reference_sub_id' => 0, 'role' => 'text_figure_working', 'visibility' => 'course_working', 'owner_user_id' => 7, 'group_id' => 0 );
$db->references[] = array( 'id' => 101, 'object_id' => 81, 'reference_type' => 'lms_course', 'reference_id' => 5, 'reference_sub_id' => 0, 'role' => 'image_published', 'visibility' => 'public', 'owner_user_id' => 7, 'group_id' => 0 );
$db->versions[] = array( 'course_id' => 5, 'page_id' => 100, 'language_code' => 'en-GB', 'body_hash' => hash( 'sha256', 'source' ), 'body' => '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"></figure><figure class="iarf-figure"><img data-iarf-attachment-id="13" alt="B"></figure>' );
$db->versions[] = array( 'course_id' => 5, 'page_id' => 100, 'language_code' => 'de', 'body_hash' => hash( 'sha256', 'de' ), 'body' => '<figure class="iarf-figure"><img data-iarf-attachment-id="14" alt="C"></figure>' );
$snapshot = array(
	'course'    => array( 'id' => 5, 'source_language' => 'en_GB' ),
	'structure' => array( 'pages' => array( array(
		'id' => 100, 'body_hash' => hash( 'sha256', 'source' ),
		'translations' => array( array( 'language' => 'de', 'body_hash' => hash( 'sha256', 'de' ) ) ),
	) ) ),
);

$first = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 50, $snapshot );
figure_publication_check( is_array( $first ) && 3 === $first['desired'] && 3 === $first['added'] && 0 === $first['removed'], 'the first publication sync differs: ' . json_encode( $first ) );
$roles = array();
foreach ( $db->references as $reference ) $roles[ $reference['object_id'] . ':' . $reference['role'] ] = $reference;
figure_publication_check( isset( $roles['80:text_figure_published'], $roles['81:text_figure_published'], $roles['82:text_figure_published'] ), 'the published references were not added' );
figure_publication_check( 'course_content' === $roles['80:text_figure_published']['visibility'], 'a published figure reference is not course_content' );
figure_publication_check( 2 === $db->objects[80]['policy_generation'] && 2 === $db->objects[81]['policy_generation'] && 2 === $db->objects[82]['policy_generation'], 'adding a published reference did not bump the policy generation' );
figure_publication_check( isset( $roles['80:text_figure_working'] ) && isset( $roles['81:image_published'] ), 'publication touched a working or course-image reference' );

// A figure dropped from the source stops being published; a new one appears.
$db->versions[0]['body'] = '<figure class="iarf-figure"><img data-iarf-attachment-id="12" alt="A"></figure>';
$snapshot['structure']['pages'][0]['body_hash'] = hash( 'sha256', 'source' );
$second = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 51, $snapshot );
figure_publication_check( is_array( $second ) && 0 === $second['added'] && 1 === $second['removed'], 'the second publication sync differs: ' . json_encode( $second ) );
$published = array();
foreach ( $db->references as $reference ) if ( 'text_figure_published' === $reference['role'] ) $published[] = (int) $reference['object_id'];
sort( $published );
figure_publication_check( array( 80, 82 ) === $published, 'the published set is not exactly the published bodies: ' . json_encode( $published ) );
figure_publication_check( 3 === $db->objects[81]['policy_generation'], 'removing a published reference did not bump the policy generation' );
figure_publication_check( 2 === $db->objects[80]['policy_generation'], 'an unchanged published reference bumped its generation' );

// Re-running the same snapshot changes nothing.
$third = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 51, $snapshot );
figure_publication_check( is_array( $third ) && 0 === $third['added'] && 0 === $third['removed'], 'an unchanged publication changed references' );

// A failed publication sync schedules one bounded retry.
IARF_LMS_Publication_Service::$snapshot = $snapshot;
$GLOBALS['retries'] = array();
$db->fail_read = true;
IARF_LMS_Page_Figure_Media_Service::handle_published( 5, 52, 0 );
figure_publication_check( 1 === count( $GLOBALS['retries'] ) && 'iarf_lms_page_figure_sync_retry' === $GLOBALS['retries'][0][1] && array( 5, 52, 1 ) === $GLOBALS['retries'][0][2], 'a failed publication sync did not schedule one retry' );
$db->fail_read = false;
IARF_LMS_Page_Figure_Media_Service::handle_published( 5, 52, 3 );
figure_publication_check( 1 === count( $GLOBALS['retries'] ), 'the retry kept rescheduling past its limit' );

// A read failure touches nothing; a missing version does too. No published
// revision is not a failure: it removes the published references.
$before_failure = array();
foreach ( $db->references as $reference ) $before_failure[] = $reference['id'] . ':' . $reference['role'];
IARF_LMS_Publication_Service::$snapshot = $snapshot;
$db->fail_read = true;
$failed_read = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 52 );
figure_publication_check( is_wp_error( $failed_read ) && 'lms_course_figure_read_failed' === $failed_read->get_error_code(), 'a failed reference read reported success' );
figure_publication_check( $before_failure === array_values( array_map( static fn( $r ) => $r['id'] . ':' . $r['role'], $db->references ) ), 'a failed reference read revoked published figures' );
$db->fail_read = false;

$missing_snapshot = $snapshot;
$missing_snapshot['structure']['pages'][0]['body_hash'] = hash( 'sha256', 'never-stored' );
$missing = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 52, $missing_snapshot );
figure_publication_check( is_wp_error( $missing ) && 'lms_course_figure_version_missing' === $missing->get_error_code(), 'a missing published version reported success' );
figure_publication_check( $before_failure === array_values( array_map( static fn( $r ) => $r['id'] . ':' . $r['role'], $db->references ) ), 'a missing published version revoked published figures' );

$db->fail_versions = true;
$failed_versions = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 52, $snapshot );
figure_publication_check( is_wp_error( $failed_versions ) && 'lms_course_figure_read_failed' === $failed_versions->get_error_code(), 'a failed version read reported success' );
figure_publication_check( $before_failure === array_values( array_map( static fn( $r ) => $r['id'] . ':' . $r['role'], $db->references ) ), 'a failed version read revoked published figures' );
$db->fail_versions = false;

// The shared snapshot reader answers null for both "no revision" and a failed
// query; a database error there must not look like "no revision".
IARF_LMS_Publication_Service::$snapshot = $snapshot;
IARF_LMS_Publication_Service::$fail_with_last_error = true;
$db->last_error = '';
$failed_snapshot = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 52 );
figure_publication_check( is_wp_error( $failed_snapshot ) && 'lms_course_figure_publication_read_failed' === $failed_snapshot->get_error_code(), 'a failed snapshot read looked like a course without a published revision' );
figure_publication_check( $before_failure === array_values( array_map( static fn( $r ) => $r['id'] . ':' . $r['role'], $db->references ) ), 'a failed snapshot read revoked published figures' );
IARF_LMS_Publication_Service::$fail_with_last_error = false;

IARF_LMS_Publication_Service::$snapshot = null;
$no_revision = IARF_LMS_Page_Figure_Media_Service::sync_published( 5, 53 );
$published_after = array_values( array_filter( $db->references, static fn( $r ) => 'text_figure_published' === $r['role'] ) );
figure_publication_check( is_array( $no_revision ) && array() === $published_after, 'a course without a published revision kept published figures' );

// Course deletion removes both text figure roles and keeps course images.
IARF_LMS_Page_Figure_Media_Service::remove_course_references( 5 );
$remaining = array();
foreach ( $db->references as $reference ) $remaining[] = $reference['role'];
figure_publication_check( array( 'image_published' ) === array_values( array_unique( $remaining ) ), 'course deletion did not remove exactly the text figure references: ' . json_encode( $remaining ) );

echo "LMS page figure publication: {$checks} checks passed.\n";
