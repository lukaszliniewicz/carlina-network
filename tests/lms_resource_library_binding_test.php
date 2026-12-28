<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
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
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $value ): string { return (string) $value; }
function get_current_user_id(): int { return 55; }
function user_can( $user_id, $capability ): bool { return 55 === (int) $user_id && 'manage_options' === $capability; }

final class Free_Library_Document_Resource_Service {
	public static array $calls = array();
	public static $result = null;
	public static function describe_linkable_resource( $item_id, array $version_ids = array() ) {
		self::$calls[] = array( $item_id, $version_ids );
		if ( null !== self::$result ) return self::$result;
		return array(
			'item_id' => $item_id,
			'content_access' => 'members_only',
			'versions' => array_map( static function( $version_id ) { return array( 'id' => $version_id ); }, $version_ids ),
		);
	}
}

final class Free_Library_Policy_Service {
	public static bool $allowed = true;
	public static function decide_item_content_read( $item ) {
		return array(
			'schema_version' => 1,
			'operation' => 'content.read',
			'subject' => array( 'kind' => 'item', 'id' => (int) $item->id ),
			'principal' => array( 'kind' => 'wp_user', 'id' => get_current_user_id() ),
			'authority' => 'canonical_policy_service.item_access',
			'allowed' => self::$allowed,
		);
	}
}

final class Library_Binding_Memory_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $num_rows = 0;
	public int $insert_id = 0;
	public bool $transaction_open = true;
	public bool $fail_track_insert = false;
	public bool $fail_track_update = false;
	public bool $fail_source_insert = false;
	public bool $fail_readback = false;
	public int $writes = 0;
	public array $lock_order = array();
	public array $attachments = array();
	public array $items = array();
	public array $versions = array();
	public array $tracks = array();
	public array $sources = array();
	private bool $errors_suppressed = false;

	public function __construct() {
		$this->items[701] = array(
			'id' => 701,
			'author_id' => 88,
			'visibility' => 'public',
			'access_level' => 'members',
			'extra_data' => '{}',
			'lms_mode' => 'standalone',
		);
		$this->versions[950] = array(
			'id' => 950,
			'item_id' => 701,
			'author_id' => 88,
			'version_role' => 'main',
			'language_code' => 'en',
			'timeline_group' => 'original',
			'readiness_status' => 'ready',
			'source_type' => 'local_file',
			'source_value' => 'library-file-950',
			'file_type' => 'application/pdf',
			'playback_compatible' => 0,
			'provider_managed' => 0,
			'source_hash' => str_repeat( 'a', 64 ),
		);
		$this->attachments[200] = array(
			'id' => 200,
			'course_id' => 5,
			'library_item_id' => 701,
			'library_sync_mode' => 'linked',
		);
	}

	public function suppress_errors( $value = true ): bool {
		$previous = $this->errors_suppressed;
		$this->errors_suppressed = (bool) $value;
		return $previous;
	}

	public function prepare( $query, ...$arguments ): string {
		$bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
		$index = 0;
		return preg_replace_callback( '/%([sdi])/', static function( $match ) use ( $bindings, &$index ) {
			$value = $bindings[ $index++ ];
			if ( 'd' === $match[1] ) return (string) (int) $value;
			if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}

	public function get_var( $query ) {
		$this->last_error = '';
		if ( 'SELECT @@session.autocommit' === $query ) return 1;
		return null;
	}

	public function get_row( $query, $output = null ) {
		$this->last_error = '';
		$this->num_rows = 0;
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->num_rows = 1;
			return array( 'Code' => 1305 );
		}
		if ( preg_match( '/SELECT id,item_id FROM `?wp_free_library_item_versions`? WHERE id\s*=\s*(\d+)/', $query, $matches ) ) {
			$version = $this->versions[ (int) $matches[1] ] ?? null;
			if ( $version ) {
				$this->num_rows = 1;
				return array( 'id' => $version['id'], 'item_id' => $version['item_id'] );
			}
			return null;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_free_library_items`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$item = $this->items[ (int) $matches[1] ] ?? null;
			if ( $item ) {
				$this->lock_order[] = 'library_item';
				$this->num_rows = 1;
			}
			return $item;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_free_library_item_versions`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$version = $this->versions[ (int) $matches[1] ] ?? null;
			if ( $version ) {
				$this->lock_order[] = 'library_version';
				$this->num_rows = 1;
			}
			return $version;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_iarf_lms_courses`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$this->num_rows = 1;
			return array( 'id' => (int) $matches[1], 'manager_user_id' => 55 );
		}
		if ( preg_match( '/SELECT id,course_id,library_item_id,library_sync_mode FROM `?wp_iarf_lms_attachments`? WHERE id=(\d+) AND course_id=(\d+) FOR UPDATE/', $query, $matches ) ) {
			$row = $this->attachments[ (int) $matches[1] ] ?? null;
			if ( ! $row || (int) $row['course_id'] !== (int) $matches[2] ) return null;
			$this->num_rows = 1;
			return array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'library_item_id', 'library_sync_mode' ) ) );
		}
		throw new RuntimeException( 'Unexpected binding fixture row query: ' . $query );
	}

	public function get_results( $query, $output = null ) {
		$this->last_error = '';
		$this->num_rows = 0;
		if ( false !== strpos( $query, 'INNER JOIN `wp_iarf_lms_media_sources`' ) ) {
			if ( $this->fail_readback ) return array();
			if ( ! preg_match( '/t\.id=(\d+).*t\.course_id=(\d+).*t\.entity_type=\'([^\']+)\'.*t\.entity_id=(\d+).*t\.role=\'([^\']+)\'/s', $query, $matches ) ) {
				throw new RuntimeException( 'Unexpected binding fixture readback query: ' . $query );
			}
			$track_id = (int) $matches[1];
			$track = $this->tracks[ $track_id ] ?? null;
			$sources = array_values( array_filter( $this->sources, static function( $source ) use ( $track_id ) {
				return (int) ( $source['track_id'] ?? 0 ) === $track_id;
			} ) );
			if ( ! $track || 1 !== count( $sources ) ) return array();
			$source = $sources[0];
			$this->num_rows = 1;
			return array( array(
				'id' => $track['id'],
				'course_id' => $track['course_id'],
				'entity_type' => $track['entity_type'],
				'entity_id' => $track['entity_id'],
				'role' => $track['role'],
				'language_code' => $track['language_code'],
				'timeline_group' => $track['timeline_group'],
				'readiness_status' => $track['readiness_status'],
				'is_default' => $track['is_default'],
				'library_version_id' => $source['library_version_id'],
				'source_readiness_status' => $source['readiness_status'],
				'source_is_default' => $source['is_default'],
			) );
		}
		if ( preg_match( '/SELECT \* FROM `?wp_iarf_lms_media_tracks`? WHERE course_id=(\d+) AND entity_type=\'([^\']+)\' AND entity_id=(\d+) AND role=\'([^\']+)\' FOR UPDATE/', $query, $matches ) ) {
			$rows = array_values( array_filter( $this->tracks, static function( $track ) use ( $matches ) {
				return (int) ( $track['course_id'] ?? 0 ) === (int) $matches[1]
					&& ( $track['entity_type'] ?? '' ) === $matches[2]
					&& (int) ( $track['entity_id'] ?? 0 ) === (int) $matches[3]
					&& ( $track['role'] ?? '' ) === $matches[4];
			} ) );
			$this->num_rows = count( $rows );
			return $rows;
		}
		throw new RuntimeException( 'Unexpected binding fixture results query: ' . $query );
	}

	public function query( $query ) {
		$this->last_error = '';
		if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) return 0;
		if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) {
			if ( $this->transaction_open ) return 0;
			$this->last_error = 'No active transaction.';
			return false;
		}
		throw new RuntimeException( 'Unexpected binding fixture query: ' . $query );
	}

	public function insert( $table, $data ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			if ( $this->fail_track_insert ) return false;
			$this->insert_id = $this->tracks ? max( array_keys( $this->tracks ) ) + 1 : 1;
			$this->tracks[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
			$this->writes++;
			return 1;
		}
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			if ( $this->fail_source_insert ) return false;
			$this->insert_id = $this->sources ? max( array_keys( $this->sources ) ) + 1 : 1;
			$this->sources[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
			$this->writes++;
			return 1;
		}
		throw new RuntimeException( 'Unexpected binding fixture insert table.' );
	}

	public function update( $table, $data, $where ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_media_tracks' !== $table ) throw new RuntimeException( 'Unexpected binding fixture update table.' );
		if ( $this->fail_track_update ) return false;
		$id = (int) $where['id'];
		if ( ! isset( $this->tracks[ $id ] ) || (int) $this->tracks[ $id ]['course_id'] !== (int) $where['course_id'] ) return 0;
		$this->tracks[ $id ] = array_merge( $this->tracks[ $id ], $data );
		$this->writes++;
		return 1;
	}

	public function delete( $table, $where ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_media_sources' !== $table ) throw new RuntimeException( 'Unexpected binding fixture delete table.' );
		$track_id = (int) $where['track_id'];
		$removed = 0;
		foreach ( $this->sources as $id => $source ) {
			if ( (int) ( $source['track_id'] ?? 0 ) === $track_id ) {
				unset( $this->sources[ $id ] );
				$removed++;
			}
		}
		$this->writes++;
		return $removed;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-resource-library-binding.php';

function binding_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS resource library binding test failed: {$message}\n" );
		exit( 1 );
	}
}

function binding_database(): Library_Binding_Memory_DB {
	$database = new Library_Binding_Memory_DB();
	$GLOBALS['wpdb'] = $database;
	Free_Library_Document_Resource_Service::$calls = array();
	Free_Library_Document_Resource_Service::$result = null;
	Free_Library_Policy_Service::$allowed = true;
	return $database;
}

$db = binding_database();
$db->transaction_open = false;
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
binding_check( is_wp_error( $held ) && 'library_media_adoption_unavailable' === $held->get_error_code(), 'version lock did not require the active caller transaction' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$db->transaction_open = false;
$inactive_authorization = IARF_LMS_Resource_Library_Binding::authorize( 5, 701, 950, $held );
$inactive_binding = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $inactive_authorization ) && is_wp_error( $inactive_binding ) && 'resource_library_binding_transaction_required' === $inactive_authorization->get_error_code() && 'resource_library_binding_transaction_required' === $inactive_binding->get_error_code() && 0 === $db->writes, 'authorization or binding ran without the caller-owned transaction' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
binding_check( is_array( $held ) && isset( $held[950] ), 'exact ready version was not locked' );
binding_check( array_slice( $db->lock_order, 0, 2 ) === array( 'library_item', 'library_version' ), 'Library item lock did not precede the version lock' );
$authorized = IARF_LMS_Resource_Library_Binding::authorize( 5, 701, 950, $held );
binding_check( true === $authorized && array( 701, array( 950 ) ) === end( Free_Library_Document_Resource_Service::$calls ), 'authorization did not refresh the exact item and selected version through Library authority' );
$bound = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( true === $bound, 'exact ready version was not bound to the main track' );
$main_tracks = array_values( array_filter( $db->tracks, static function( $track ) {
	return 200 === (int) ( $track['entity_id'] ?? 0 ) && 'main' === ( $track['role'] ?? '' );
} ) );
$main_sources = array_values( array_filter( $db->sources, static function( $source ) use ( $main_tracks ) {
	return $main_tracks && (int) $source['track_id'] === (int) $main_tracks[0]['id'];
} ) );
binding_check( 1 === count( $main_tracks ) && 1 === count( $main_sources ) && 950 === (int) $main_sources[0]['library_version_id'], 'binding did not persist one exact source for the main track' );
binding_check( 'ready' === $main_tracks[0]['readiness_status'] && 1 === (int) $main_tracks[0]['is_default'] && 'en' === $main_tracks[0]['language_code'] && 'original' === $main_tracks[0]['timeline_group'], 'binding did not derive the ready/default language and timeline from the version' );
binding_check( $db->transaction_open && 0 === count( $GLOBALS['resource_writer_actions'] ?? array() ), 'binding took transaction ownership or triggered course hooks' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
Free_Library_Policy_Service::$allowed = false;
$result = IARF_LMS_Resource_Library_Binding::authorize( 5, 701, 950, $held );
binding_check( is_wp_error( $result ) && 'library_media_adoption_forbidden' === $result->get_error_code() && 403 === $result->get_error_data()['status'], 'current member-only content denial was not enforced as 403' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$wrong_item = IARF_LMS_Resource_Library_Binding::authorize( 5, 702, 950, $held );
binding_check( is_wp_error( $wrong_item ) && 'resource_library_version_mismatch' === $wrong_item->get_error_code(), 'item/version mismatch was accepted' );
$wrong_attachment = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 702, 950, $held );
binding_check( is_wp_error( $wrong_attachment ) && 'resource_library_version_mismatch' === $wrong_attachment->get_error_code(), 'a held version was bound against a different Library item' );
$db->attachments[200]['course_id'] = 6;
$wrong_course = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $wrong_course ) && 'resource_library_attachment_mismatch' === $wrong_course->get_error_code(), 'a foreign-course attachment was bound' );
$db->versions[950]['readiness_status'] = 'processing';
$unready = IARF_LMS_Resource_Library_Binding::lock( 950 );
$unready_bind = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, is_array( $unready ) ? $unready : array() );
binding_check( is_wp_error( $unready_bind ) && 'resource_library_version_not_ready' === $unready_bind->get_error_code(), 'an unready selected version was bound' );

$db = binding_database();
$db->versions[950]['version_role'] = 'subtitle';
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$wrong_role = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $wrong_role ) && 'resource_library_version_role_invalid' === $wrong_role->get_error_code(), 'a subtitle version was bound as the main document' );

$db = binding_database();
$db->versions[950]['version_role'] = 'translated_document';
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$translated_document = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( true === $translated_document, 'a nonvideo translated document was not accepted as the attachment main source' );
$db = binding_database();
$db->versions[950]['version_role'] = 'translated_document';
$db->versions[950]['file_type'] = 'video/mp4';
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$video_document = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $video_document ) && 'resource_library_version_role_invalid' === $video_document->get_error_code(), 'a video was accepted as a translated document main source' );

$db = binding_database();
$db->attachments[201] = array( 'id' => 201, 'course_id' => 5, 'library_item_id' => 701, 'library_sync_mode' => 'linked' );
$db->tracks = array(
	10 => array( 'id' => 10, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 200, 'role' => 'main' ),
	11 => array( 'id' => 11, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 200, 'role' => 'main' ),
	12 => array( 'id' => 12, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 201, 'role' => 'subtitle' ),
);
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$before_tracks = $db->tracks;
$ambiguous = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $ambiguous ) && 'resource_library_track_ambiguous' === $ambiguous->get_error_code() && $before_tracks === $db->tracks, 'duplicate main tracks were not rejected without modifying neighboring tracks' );

$db = binding_database();
$db->attachments[201] = array( 'id' => 201, 'course_id' => 5, 'library_item_id' => 701, 'library_sync_mode' => 'linked' );
$db->tracks = array(
	10 => array( 'id' => 10, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 200, 'role' => 'main', 'language_code' => 'fr', 'timeline_group' => 'old', 'readiness_status' => 'draft', 'is_default' => 0 ),
	11 => array( 'id' => 11, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 200, 'role' => 'subtitle', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'is_default' => 0 ),
	12 => array( 'id' => 12, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 201, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'is_default' => 1 ),
);
$db->sources = array(
	1 => array( 'id' => 1, 'track_id' => 10, 'library_version_id' => 949, 'readiness_status' => 'draft', 'is_default' => 0 ),
	2 => array( 'id' => 2, 'track_id' => 11, 'library_version_id' => 948, 'readiness_status' => 'ready', 'is_default' => 0 ),
	3 => array( 'id' => 3, 'track_id' => 12, 'library_version_id' => 947, 'readiness_status' => 'ready', 'is_default' => 1 ),
);
$other_role = $db->tracks[11];
$neighbor_track = $db->tracks[12];
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$updated = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
$main_track_sources = array_values( array_filter( $db->sources, static function( $source ) { return 10 === (int) $source['track_id']; } ) );
binding_check( true === $updated && 3 === count( $db->tracks ) && isset( $db->tracks[10] ) && 1 === count( $main_track_sources ) && 950 === (int) $main_track_sources[0]['library_version_id'], 'existing logical main was not updated in place with one new selected source' );
binding_check( $other_role === $db->tracks[11] && $neighbor_track === $db->tracks[12] && 3 === count( $db->sources ), 'binding modified another role or another attachment source' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$db->fail_track_insert = true;
$track_write = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $track_write ) && 'resource_library_track_save_failed' === $track_write->get_error_code(), 'track insertion failure was acknowledged' );

$db = binding_database();
$db->tracks[10] = array( 'id' => 10, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 200, 'role' => 'main' );
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$db->fail_track_update = true;
$track_update = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $track_update ) && 'resource_library_track_save_failed' === $track_update->get_error_code(), 'track update failure was acknowledged' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$db->fail_source_insert = true;
$source_write = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $source_write ) && 'media_source_save_failed' === $source_write->get_error_code(), 'media source insertion failure was acknowledged' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 950 );
$db->fail_readback = true;
$readback = IARF_LMS_Resource_Library_Binding::bind( 5, 200, 701, 950, $held );
binding_check( is_wp_error( $readback ) && 'resource_library_binding_readback_failed' === $readback->get_error_code(), 'source readback failure was acknowledged' );

$db = binding_database();
$held = IARF_LMS_Resource_Library_Binding::lock( 951 );
binding_check( is_wp_error( $held ) && 'library_version_not_found' === $held->get_error_code(), 'missing selected version did not fail closed' );

echo "LMS resource library binding test passed.\n";
