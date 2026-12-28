<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT_K', 'OBJECT_K' );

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
	public function add_data( $data, $code = '' ): void {
		if ( '' === $code || $this->code === $code ) $this->data = $data;
	}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return (string) $value; }
function esc_url_raw( $value ): string { return (string) $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function rest_url( $path = '' ): string { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function get_current_user_id(): int { return 55; }
function user_can( $user_id, $capability ): bool { return ( $GLOBALS['resource_writer_manage'] ?? true ) && 55 === (int) $user_id && 'manage_options' === $capability; }
function do_action( ...$args ): void {
	$database = $GLOBALS['wpdb'] ?? null;
	$GLOBALS['resource_writer_actions'][] = [ 'args' => $args, 'transaction_open' => is_object( $database ) && $database->transaction_open ];
}

final class Free_Library_Transaction_State {
	public static function is_active( $database ): bool { return true; }
}

final class Free_Library_Document_Resource_Service {
	public static array $describe_calls = array();
	public static function describe( $item_id, $user_id, $pins, $purpose ) {
		self::$describe_calls[] = (int) $item_id;
		$version_id = 701 === (int) $item_id ? 901 : ( 702 === (int) $item_id ? 902 : 0 );
		return array( 'item_id' => (int) $item_id, 'versions' => $version_id ? array( array( 'id' => $version_id, 'file_type' => 'pdf' ) ) : array() );
	}
	public static function describe_linkable_resource( $item_id, array $version_ids = array() ) {
		if ( 701 !== $item_id || array( 950 ) !== $version_ids ) {
			return new WP_Error( 'library_resource_not_found', 'The selected resource is unavailable.', array( 'status' => 404 ) );
		}
		return array(
			'item_id' => 701,
			'content_access' => 'members_only',
			'versions' => array( array( 'id' => 950 ) ),
		);
	}
}

final class Free_Library_Policy_Service {
	public static function decide_item_content_read( $item ) {
		return array(
			'schema_version' => 1,
			'operation' => 'content.read',
			'subject' => array( 'kind' => 'item', 'id' => (int) $item->id ),
			'principal' => array( 'kind' => 'wp_user', 'id' => get_current_user_id() ),
			'authority' => 'canonical_policy_service.item_access',
			'allowed' => true,
		);
	}
}

final class IARF_LMS_Localization_Service {
	public function assert_expected_revision( $course_id, $expected_revision, $lock_for_update = false ) {
		global $wpdb;
		$wpdb->revision_lock_calls[] = [ (int) $course_id, $expected_revision, (bool) $lock_for_update ];
		if ( $lock_for_update ) $wpdb->binding_lock_order[] = 'course_revision';
		if ( null === $expected_revision || '' === $expected_revision ) {
			return new WP_Error( 'expected_revision_required', 'expected_revision is required.', [ 'status' => 428 ] );
		}
		if ( (int) $expected_revision !== $wpdb->content_revision ) {
			return new WP_Error( 'course_revision_conflict', 'The course changed after it was read.', [ 'status' => 409 ] );
		}
		return true;
	}
	public function mark_stale_translations( $course_id ) {
		global $wpdb;
		$wpdb->stale_translations++;
		return true;
	}
	public function advance_course_revision( $course_id, $sync_state ) {
		global $wpdb;
		$wpdb->content_revision++;
		return $wpdb->content_revision;
	}
}

final class Resource_Draft_Memory_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public int $num_rows = 0;
	public int $content_revision = 8;
	public int $stale_translations = 0;
	public bool $transaction_open = false;
	public bool $fail_start = false;
	public bool $start_opens_before_error = false;
	public bool $rollback_stays_active = false;
	public bool $fail_scoped_read = false;
	public ?int $fail_scoped_read_on = null;
	public bool $fail_sort_read = false;
	public bool $fail_target_read = false;
	public bool $fail_track_read = false;
	public bool $fail_insert = false;
	public bool $fail_readback = false;
	public ?int $fail_readback_on = null;
	public bool $fail_binding_track_insert = false;
	public bool $fail_binding_track_update = false;
	public bool $fail_binding_source_insert = false;
	public bool $fail_binding_source_readback = false;
	public ?int $missing_library_item_id = null;
	public bool $uncertain_commit = false;
	public int $writes = 0;
	public int $scoped_read_count = 0;
	public int $sort_read_count = 0;
	public int $target_read_count = 0;
	public int $readback_count = 0;
	public array $revision_lock_calls = [];
	public array $binding_lock_order = [];
	public array $attachment_writes = [];
	public array $attachment_read_queries = [];
	public array $sort_read_queries = [];
	public array $attachments = [];
	public array $syllabus = [];
	public array $tracks = [];
	public array $media_sources = [];
	public array $library_items = [];
	public array $library_versions = [];
	public array $receipts = [];
	public array $admitted_tables = [];
	private ?array $before_transaction = null;
	private int $next_attachment_id = 200;
	private bool $errors_suppressed = false;

	public function __construct() {
		$this->syllabus = [
			10 => [ 'id' => 10, 'course_id' => 5, 'parent_id' => 0 ],
			11 => [ 'id' => 11, 'course_id' => 5, 'parent_id' => 10 ],
			90 => [ 'id' => 90, 'course_id' => 6, 'parent_id' => 0 ],
		];
		$option = [
			'library_item_id' => 701,
			'version_ids' => [],
			'preferred_languages' => [ 'en' ],
			'label' => 'Second edition',
			'suitability' => 'supplementary',
			'scope_note' => 'Optional reference',
		];
		$this->attachments = [
			100 => [ 'id' => 100, 'course_id' => 5, 'syllabus_id' => 0, 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => 'https://example.org/course', 'context' => 'link', 'custom_title' => 'Course neighbor', 'description' => 'Course description', 'document_options' => null ],
			101 => [ 'id' => 101, 'course_id' => 5, 'syllabus_id' => 10, 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => '', 'context' => 'resource', 'custom_title' => 'Session material', 'description' => 'Keep this description', 'document_options' => json_encode( [ $option ] ) ],
			102 => [ 'id' => 102, 'course_id' => 5, 'syllabus_id' => 10, 'sort_order' => 1, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => 'https://example.org/neighbor', 'context' => 'link', 'custom_title' => 'Session neighbor', 'description' => 'Neighbor description', 'document_options' => null ],
			103 => [ 'id' => 103, 'course_id' => 5, 'syllabus_id' => 11, 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => 'https://example.org/occurrence', 'context' => 'link', 'custom_title' => 'Occurrence material', 'description' => 'Occurrence description', 'document_options' => null ],
			190 => [ 'id' => 190, 'course_id' => 6, 'syllabus_id' => 90, 'sort_order' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => '', 'context' => 'resource', 'custom_title' => 'Other course', 'description' => '', 'document_options' => null ],
		];
		$this->tracks = [
			1 => [ 'id' => 1, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 100 ],
			2 => [ 'id' => 2, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 101 ],
			3 => [ 'id' => 3, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 102 ],
			4 => [ 'id' => 4, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 103 ],
		];
		$this->media_sources = [
			1 => [ 'id' => 1, 'track_id' => 1 ], 2 => [ 'id' => 2, 'track_id' => 2 ],
			3 => [ 'id' => 3, 'track_id' => 3 ], 4 => [ 'id' => 4, 'track_id' => 4 ],
		];
		$this->library_items = [
			701 => array(
				'id' => 701,
				'author_id' => 77,
				'visibility' => 'public',
				'access_level' => 'members',
				'extra_data' => '{}',
				'lms_mode' => 'standalone',
			),
		];
		$this->library_versions = [
			950 => array(
				'id' => 950,
				'item_id' => 701,
				'author_id' => 77,
				'version_role' => 'main',
				'language_code' => 'en',
				'timeline_group' => 'original',
				'readiness_status' => 'ready',
				'source_type' => 'local_file',
				'source_value' => 'library-source-950',
				'file_type' => 'application/pdf',
				'playback_compatible' => 0,
				'provider_managed' => 0,
				'source_hash' => str_repeat( 'a', 64 ),
			),
		];
		$this->next_attachment_id = 200;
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
		// The shared write-snapshot read asks whether the course exists; this
		// fixture's only course is 5.
		if ( preg_match( '/SELECT id FROM `?wp_iarf_lms_courses`? WHERE id = (\d+)/', $query, $matches ) ) {
			return 5 === (int) $matches[1] ? '5' : null;
		}
		if ( false !== strpos( $query, 'SELECT ENGINE FROM information_schema.TABLES' ) ) return 'InnoDB';
		if ( preg_match( '/SELECT COALESCE\(MAX\(sort_order\), -1\) \+ 1 FROM `?wp_iarf_lms_attachments`?/', $query ) ) {
			$this->sort_read_count++;
			$this->sort_read_queries[] = $query;
			if ( $this->fail_sort_read ) {
				$this->last_error = 'Synthetic next-position read failure.';
				return null;
			}
			if ( ! preg_match( '/WHERE course_id = (\d+) AND syllabus_id = (\d+)/', $query, $matches ) ) throw new RuntimeException( 'Unexpected attachment position read.' );
			$positions = [];
			foreach ( $this->attachments as $row ) {
				if ( (int) $row['course_id'] === (int) $matches[1] && (int) $row['syllabus_id'] === (int) $matches[2] ) $positions[] = (int) $row['sort_order'];
			}
			return $positions ? max( $positions ) + 1 : 0;
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		$this->last_error = '';
		$this->num_rows = 0;
		if ( false !== strpos( $query, 'SELECT DISTINCT s.library_version_id' ) ) {
			preg_match( '/t.course_id = ([0-9]+).*t.entity_id = ([0-9]+)/s', $query, $matches );
			$rows = array();
			foreach ( $this->media_sources as $source ) {
				$track = $this->tracks[ $source['track_id'] ] ?? array();
				if ( (int) ( $track['course_id'] ?? 0 ) === (int) $matches[1] && (int) ( $track['entity_id'] ?? 0 ) === (int) $matches[2] && 'main' === ( $track['role'] ?? null ) ) $rows[] = array( 'library_version_id' => $source['library_version_id'] );
			}
			return $rows;
		}

		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			preg_match_all( "/'([^']+)'/", $query, $matches );
			$this->admitted_tables = $matches[1];
			return array_map( static function( $table ) { return (object) [ 'table_name' => $table, 'table_engine' => 'InnoDB' ]; }, $matches[1] );
		}
		// The writer's syllabus-token snapshot reads whole tables for one course.
		// They are not scoped reads, so they must not move the scoped counters.
		if ( false !== strpos( $query, 'iarf_lms_syllabus_contributors' ) ) {
			return array();
		}
		if ( preg_match( '/FROM `?wp_iarf_lms_syllabus`? WHERE course_id = (\d+) ORDER BY id ASC/', $query, $matches ) ) {
			$course_id = (int) $matches[1];
			$rows = array_values( array_filter( $this->syllabus, static function( $row ) use ( $course_id ) {
				return (int) $row['course_id'] === $course_id;
			} ) );
			usort( $rows, static function( $a, $b ) { return (int) $a['id'] <=> (int) $b['id']; } );
			return $rows;
		}
		if ( preg_match( '/FROM `?wp_iarf_lms_attachments`? WHERE course_id = (\d+) ORDER BY syllabus_id ASC/', $query, $matches ) ) {
			$course_id = (int) $matches[1];
			$rows = array_values( array_filter( $this->attachments, static function( $row ) use ( $course_id ) {
				return (int) $row['course_id'] === $course_id;
			} ) );
			usort( $rows, static function( $a, $b ) {
				$scope = (int) $a['syllabus_id'] <=> (int) $b['syllabus_id'];
				if ( 0 !== $scope ) return $scope;
				$order = (int) ( $a['sort_order'] ?? 0 ) <=> (int) ( $b['sort_order'] ?? 0 );
				return 0 !== $order ? $order : (int) $a['id'] <=> (int) $b['id'];
			} );
			return $rows;
		}
		if ( false !== strpos( $query, 'FROM wp_iarf_lms_attachments' ) ) {
			$this->scoped_read_count++;
			$this->attachment_read_queries[] = $query;
			if ( $this->fail_scoped_read || $this->scoped_read_count === $this->fail_scoped_read_on ) {
				$this->last_error = 'Synthetic attachment read failure.';
				return null;
			}
			if ( ! preg_match( '/WHERE course_id = (\d+) AND syllabus_id = (\d+)/', $query, $matches ) ) throw new RuntimeException( 'Unexpected attachment read.' );
			$course_id = (int) $matches[1];
			$syllabus_id = (int) $matches[2];
			$rows = [];
			foreach ( $this->attachments as $id => $row ) {
				if ( $row['course_id'] === $course_id && $row['syllabus_id'] === $syllabus_id ) $rows[ $id ] = (object) $row;
			}
			return OBJECT_K === $output ? $rows : array_values( $rows );
		}
		if ( false !== strpos( $query, 'FROM `wp_iarf_lms_media_tracks`' )
			&& false === strpos( $query, 'INNER JOIN' ) ) {
			if ( ! preg_match( '/course_id=(\d+).*entity_type=\'([^\']+)\'.*entity_id=(\d+).*role=\'([^\']+)\'/s', $query, $matches ) ) {
				throw new RuntimeException( 'Unexpected resource binding track query.' );
			}
			$rows = array_values( array_filter( $this->tracks, static function( $track ) use ( $matches ) {
				return (int) ( $track['course_id'] ?? 0 ) === (int) $matches[1]
					&& ( $track['entity_type'] ?? '' ) === $matches[2]
					&& (int) ( $track['entity_id'] ?? 0 ) === (int) $matches[3]
					&& ( $track['role'] ?? '' ) === $matches[4];
			} ) );
			$this->num_rows = count( $rows );
			return $rows;
		}
		if ( false !== strpos( $query, 'INNER JOIN `wp_iarf_lms_media_sources`' ) ) {
			if ( $this->fail_binding_source_readback ) return array();
			if ( ! preg_match( '/t\.id=(\d+).*t\.course_id=(\d+).*t\.entity_type=\'([^\']+)\'.*t\.entity_id=(\d+).*t\.role=\'([^\']+)\'/s', $query, $matches ) ) {
				throw new RuntimeException( 'Unexpected resource binding source readback.' );
			}
			$track_id = (int) $matches[1];
			$track = $this->tracks[ $track_id ] ?? null;
			$sources = array_values( array_filter( $this->media_sources, static function( $source ) use ( $track_id ) {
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
		throw new RuntimeException( 'Unexpected results query.' );
	}

	public function get_row( $query, $output = null ) {
		$this->last_error = '';
		$this->num_rows = 0;
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->num_rows = 1;
			return [ 'Code' => 1305 ];
		}
		if ( preg_match( '/SELECT (?:id|id, course_id) FROM `?wp_iarf_lms_syllabus`? WHERE id = (\d+) AND course_id = (\d+) FOR UPDATE/', $query, $matches ) ) {
			$id = (int) $matches[1];
			$row = $this->syllabus[ $id ] ?? null;
			if ( $row && $row['course_id'] === (int) $matches[2] ) {
				$this->num_rows = 1;
				return (object) [ 'id' => $id, 'course_id' => $row['course_id'] ];
			}
			return null;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_iarf_lms_attachments`? WHERE id = (\d+) AND course_id = (\d+) AND syllabus_id = (\d+)/', $query, $matches ) ) {
			$this->attachment_read_queries[] = $query;
			$is_locking_read = false !== strpos( $query, 'FOR UPDATE' );
			if ( $is_locking_read ) {
				$this->target_read_count++;
				if ( $this->fail_target_read ) {
					$this->last_error = 'Synthetic target row read failure.';
					return null;
				}
			} else {
				$this->readback_count++;
				if ( $this->fail_readback || $this->readback_count === $this->fail_readback_on ) {
					$this->last_error = 'Synthetic readback failure.';
					return null;
				}
			}
			$row = $this->attachments[ (int) $matches[1] ] ?? null;
			if ( ! $row || $row['course_id'] !== (int) $matches[2] || $row['syllabus_id'] !== (int) $matches[3] ) return null;
			$this->num_rows = 1;
			return ARRAY_A === $output ? $row : (object) $row;
		}
		if ( preg_match( '/SELECT id,item_id FROM `?wp_free_library_item_versions`? WHERE id\s*=\s*(\d+)/', $query, $matches ) ) {
			$version = $this->library_versions[ (int) $matches[1] ] ?? null;
			if ( ! $version ) return null;
			if ( false !== strpos( $query, 'LOCK IN SHARE MODE' ) ) $this->binding_lock_order[] = 'library_version';
			$this->num_rows = 1;
			return array( 'id' => $version['id'], 'item_id' => $version['item_id'] );
		}
		if ( preg_match( '/SELECT id FROM `?wp_free_library_items`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$item = (int) $matches[1] === $this->missing_library_item_id ? null : ( $this->library_items[ (int) $matches[1] ] ?? null );
			if ( $item ) {
				$this->binding_lock_order[] = 'library_item';
				$this->num_rows = 1;
				return array( 'id' => $item['id'] );
			}
			return null;
		}
		if ( preg_match( '/SELECT id,item_id FROM `?wp_free_library_item_versions`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$version = $this->library_versions[ (int) $matches[1] ] ?? null;
			if ( $version ) {
				$this->binding_lock_order[] = 'library_version';
				$this->num_rows = 1;
				return array( 'id' => $version['id'], 'item_id' => $version['item_id'] );
			}
			return null;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_free_library_items`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$item_id = (int) $matches[1];
			$item = $item_id === $this->missing_library_item_id ? null : ( $this->library_items[ $item_id ] ?? null );
			if ( $item ) {
				$this->binding_lock_order[] = 'library_item';
				$this->num_rows = 1;
			}
			return $item;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_free_library_item_versions`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$version = $this->library_versions[ (int) $matches[1] ] ?? null;
			if ( $version ) {
				$this->binding_lock_order[] = 'library_version';
				$this->num_rows = 1;
			}
			return $version;
		}
		if ( preg_match( '/SELECT \* FROM `?wp_iarf_lms_courses`? WHERE id\s*=\s*(\d+) LOCK IN SHARE MODE/', $query, $matches ) ) {
			$this->num_rows = 1;
			return array( 'id' => (int) $matches[1], 'manager_user_id' => ( $GLOBALS['resource_writer_manage'] ?? true ) ? 55 : 99, 'instructor_id' => 99 );
		}
		if ( preg_match( '/SELECT id,course_id,library_item_id,library_sync_mode FROM `?wp_iarf_lms_attachments`? WHERE id=(\d+) AND course_id=(\d+) FOR UPDATE/', $query, $matches ) ) {
			$row = $this->attachments[ (int) $matches[1] ] ?? null;
			if ( ! $row || (int) $row['course_id'] !== (int) $matches[2] ) return null;
			$this->num_rows = 1;
			return array_intersect_key( $row, array_flip( array( 'id', 'course_id', 'library_item_id', 'library_sync_mode' ) ) );
		}
		if ( false !== strpos( $query, 'FROM `wp_iarf_lms_media_tracks`' ) && false !== strpos( $query, 'role=' ) ) {
			if ( preg_match( '/course_id=(\d+).*entity_type=\'([^\']+)\'.*entity_id=(\d+).*role=\'([^\']+)\'/s', $query, $matches ) ) {
				$rows = array_values( array_filter( $this->tracks, static function( $track ) use ( $matches ) {
					return (int) ( $track['course_id'] ?? 0 ) === (int) $matches[1]
						&& ( $track['entity_type'] ?? '' ) === $matches[2]
						&& (int) ( $track['entity_id'] ?? 0 ) === (int) $matches[3]
						&& ( $track['role'] ?? '' ) === $matches[4];
				} ) );
				$this->num_rows = count( $rows );
				return ARRAY_A === $output ? $rows[0] ?? null : ( $rows ? (object) $rows[0] : null );
			}
		}
		throw new RuntimeException( 'Unexpected row query.' );
	}

	public function get_col( $query, $column = 0 ): array {
		$this->last_error = '';
		if ( false !== strpos( $query, 'SHOW COLUMNS FROM' ) ) return [ 'document_options', 'reading_starts' ];
		if ( preg_match( "/SELECT id FROM wp_iarf_lms_media_tracks WHERE course_id = (\d+) AND entity_type = '([^']+)' AND entity_id IN \(([^)]+)\)/", $query, $matches ) ) {
			if ( $this->fail_track_read ) {
				$this->last_error = 'Synthetic media-track read failure.';
				return [];
			}
			$course_id = (int) $matches[1];
			$entity_type = $matches[2];
			$entity_ids = array_map( 'intval', explode( ',', $matches[3] ) );
			$ids = [];
			foreach ( $this->tracks as $id => $track ) {
				if ( $track['course_id'] === $course_id && $track['entity_type'] === $entity_type && in_array( $track['entity_id'], $entity_ids, true ) ) $ids[] = $id;
			}
			return $ids;
		}
		throw new RuntimeException( 'Unexpected column query.' );
	}

	public function insert( $table, $data ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_attachments' === $table ) {
			if ( $this->fail_insert ) return false;
			$this->insert_id = $this->next_attachment_id++;
			$this->attachments[ $this->insert_id ] = [ 'id' => $this->insert_id ] + $data;
			$this->attachment_writes[] = [ 'insert', $this->insert_id, $data ];
			$this->writes++;
			return 1;
		}
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			if ( $this->fail_binding_track_insert ) return false;
			$this->insert_id = $this->tracks ? max( array_keys( $this->tracks ) ) + 1 : 1;
			$this->tracks[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
			$this->writes++;
			return 1;
		}
		if ( 'wp_iarf_lms_media_sources' === $table ) {
			if ( $this->fail_binding_source_insert ) return false;
			$this->insert_id = $this->media_sources ? max( array_keys( $this->media_sources ) ) + 1 : 1;
			$this->media_sources[ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
			$this->writes++;
			return 1;
		}
		throw new RuntimeException( 'Unexpected insert table.' );
	}

	public function update( $table, $data, $where ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_attachments' === $table ) {
			if ( isset( $data['reading_starts'] ) && ( $GLOBALS['private_copy_fail_selection_save'] ?? false ) ) return false;
			$id = (int) $where['id'];
			if ( ! isset( $this->attachments[ $id ] ) || $this->attachments[ $id ]['course_id'] !== (int) $where['course_id'] || $this->attachments[ $id ]['syllabus_id'] !== (int) $where['syllabus_id'] ) return 0;
			$this->attachments[ $id ] = array_merge( $this->attachments[ $id ], $data );
			$this->attachment_writes[] = [ 'update', $id, $data ];
			$this->writes++;
			return 1;
		}
		if ( 'wp_iarf_lms_media_tracks' === $table ) {
			if ( $this->fail_binding_track_update ) return false;
			$id = (int) $where['id'];
			if ( ! isset( $this->tracks[ $id ] ) || (int) $this->tracks[ $id ]['course_id'] !== (int) $where['course_id'] ) return 0;
			$this->tracks[ $id ] = array_merge( $this->tracks[ $id ], $data );
			$this->writes++;
			return 1;
		}
		throw new RuntimeException( 'Unexpected update table.' );
	}

	public function delete( $table, $where ) {
		$this->last_error = '';
		if ( 'wp_iarf_lms_media_sources' !== $table ) throw new RuntimeException( 'Unexpected delete table.' );
		$track_id = (int) $where['track_id'];
		$removed = 0;
		foreach ( $this->media_sources as $id => $source ) {
			if ( (int) $source['track_id'] === $track_id ) {
				unset( $this->media_sources[ $id ] );
				$removed++;
			}
		}
		$this->writes++;
		return $removed;
	}

	public function query( $query ) {
		$this->last_error = '';
		if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) return 0;
		if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) {
			if ( $this->transaction_open ) return 0;
			$this->last_error = 'No active transaction for fixture savepoint.';
			return false;
		}
		if ( 'START TRANSACTION' === $query ) {
			if ( $this->fail_start ) {
				$this->transaction_open = $this->start_opens_before_error;
				$this->last_error = 'Synthetic START error.';
				return false;
			}
			$this->before_transaction = $this->snapshot();
			$this->transaction_open = true;
			return 0;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ) {
			if ( $this->uncertain_commit ) {
				$this->transaction_open = false;
				$this->before_transaction = null;
				$this->last_error = 'Synthetic uncertain commit.';
				return false;
			}
			$this->before_transaction = null;
			$this->transaction_open = false;
			return 0;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $query ) {
			if ( $this->rollback_stays_active ) {
				$this->last_error = 'Synthetic rollback uncertainty.';
				return false;
			}
			if ( ! $this->transaction_open ) {
				$this->last_error = 'No active transaction for rollback.';
				return false;
			}
			$this->restore( $this->before_transaction );
			$this->before_transaction = null;
			$this->transaction_open = false;
			return 0;
		}
		if ( preg_match( '/^DELETE FROM wp_iarf_lms_media_sources WHERE track_id IN \(([^)]+)\)$/', $query, $matches ) ) {
			$ids = array_map( 'intval', explode( ',', $matches[1] ) );
			foreach ( $this->media_sources as $id => $source ) if ( in_array( $source['track_id'], $ids, true ) ) unset( $this->media_sources[ $id ] );
			$this->writes++;
			return 1;
		}
		if ( preg_match( '/^DELETE FROM wp_iarf_lms_media_tracks WHERE id IN \(([^)]+)\)$/', $query, $matches ) ) {
			$ids = array_map( 'intval', explode( ',', $matches[1] ) );
			foreach ( $ids as $id ) unset( $this->tracks[ $id ] );
			$this->writes++;
			return 1;
		}
		if ( preg_match( '/^DELETE FROM wp_iarf_lms_attachments WHERE id = (\d+) AND course_id = (\d+) AND syllabus_id = (\d+)$/', $query, $matches ) ) {
			$id = (int) $matches[1];
			if ( isset( $this->attachments[ $id ] ) && $this->attachments[ $id ]['course_id'] === (int) $matches[2] && $this->attachments[ $id ]['syllabus_id'] === (int) $matches[3] ) {
				unset( $this->attachments[ $id ] );
				$this->attachment_writes[] = [ 'delete', $id ];
				$this->writes++;
				return 1;
			}
			return 0;
		}
		if ( preg_match( '/^DELETE FROM wp_iarf_lms_attachments WHERE course_id = (\d+) AND syllabus_id = (\d+) AND id IN \(([^)]+)\)$/', $query, $matches ) ) {
			$course_id = (int) $matches[1];
			$syllabus_id = (int) $matches[2];
			$ids = array_map( 'intval', explode( ',', $matches[3] ) );
			foreach ( $ids as $id ) {
				if ( isset( $this->attachments[ $id ] ) && $this->attachments[ $id ]['course_id'] === $course_id && $this->attachments[ $id ]['syllabus_id'] === $syllabus_id ) unset( $this->attachments[ $id ] );
			}
			$this->writes++;
			return 1;
		}
		throw new RuntimeException( 'Unexpected query.' );
	}

	private function snapshot(): array {
		return [
			'content_revision' => $this->content_revision,
			'stale_translations' => $this->stale_translations,
			'attachments' => $this->attachments,
			'tracks' => $this->tracks,
			'media_sources' => $this->media_sources,
			'receipts' => $this->receipts,
			'library_versions' => $this->library_versions,
		];
	}

	private function restore( ?array $snapshot ): void {
		if ( null === $snapshot ) return;
		$this->content_revision = $snapshot['content_revision'];
		$this->stale_translations = $snapshot['stale_translations'];
		$this->attachments = $snapshot['attachments'];
		$this->tracks = $snapshot['tracks'];
		$this->media_sources = $snapshot['media_sources'];
		$this->receipts = $snapshot['receipts'];
		$this->library_versions = $snapshot['library_versions'];
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';

function resource_writer_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS resource draft writer test failed: {$message}\n" );
		exit( 1 );
	}
}

function resource_writer_database(): Resource_Draft_Memory_DB {
	$database = new Resource_Draft_Memory_DB();
	$GLOBALS['wpdb'] = $database;
	$GLOBALS['resource_writer_actions'] = [];
	return $database;
}

$writer = new IARF_LMS_Course_Draft_Write_Service();

// Course, session, and occurrence resources all use the same scoped writer.
$db = resource_writer_database();
foreach ( [ 0, 10, 11 ] as $index => $scope_id ) {
	$result = $writer->mutate_resource( 5, 'create', 0, $scope_id, [
		'title' => 'Created scope ' . $scope_id,
		'url' => 'https://example.org/new-' . $scope_id,
	], 8 + $index );
	resource_writer_check( ! is_wp_error( $result ), 'resource create failed for scope ' . $scope_id . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() . ' ' . json_encode( $result->get_error_data() ) : '' ) );
	resource_writer_check( $result['resource_id'] > 0 && $result['resource']['id'] === $result['resource_id'] && $result['syllabus_id'] === $scope_id, 'create response did not identify the exact scoped resource' );
	resource_writer_check( $result['content_revision'] === 9 + $index, 'create did not return the advanced content revision' );
}
resource_writer_check( count( $db->attachments ) === 8, 'creates changed unrelated course, session, or occurrence resources' );
resource_writer_check( [ 5, 5, 5 ] === array_column( $db->revision_lock_calls, 0 ) && [ 8, 9, 10 ] === array_column( $db->revision_lock_calls, 1 ) && [ true, true, true ] === array_column( $db->revision_lock_calls, 2 ), 'creates did not lock the exact expected course revisions' );
resource_writer_check( 3 === $db->sort_read_count && 0 === $db->scoped_read_count && [] === array_column( array_filter( $db->attachment_writes, static function( $write ) { return 'update' === $write[0]; } ), 1 ), 'create scanned or rewrote existing resources instead of reading only the scoped next position and inserting' );
resource_writer_check( [ 1, 2, 1 ] === [ $db->attachments[200]['sort_order'], $db->attachments[201]['sort_order'], $db->attachments[202]['sort_order'] ], 'create did not append after the current maximum scoped sort order' );
resource_writer_check( 6 === count( $GLOBALS['resource_writer_actions'] ) && 0 === count( array_filter( $GLOBALS['resource_writer_actions'], static function( $action ) { return $action['transaction_open']; } ) ), 'successful mutation hooks did not wait for confirmed commits' );

// Updating one session resource preserves neighbors, stored options, context, and typed tracks.
$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 999;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['sort_order'] = 29;
$db->attachments[101]['context'] = 'legacy_context';
$db->attachments[101]['description'] = '<p class="legacy">Preserve target HTML</p>';
$db->attachments[101]['document_options'] = wp_json_encode( json_decode( $db->attachments[101]['document_options'], true ), JSON_PRETTY_PRINT );
$db->attachments[102]['library_item_id'] = 999;
$db->attachments[102]['library_sync_mode'] = 'linked';
$db->attachments[102]['sort_order'] = 37;
$db->attachments[102]['description'] = '<p class="neighbor">Preserve this raw HTML</p>';
$db->attachments[102]['document_options'] = '{malformed neighbor metadata';
$db->missing_library_item_id = 999;
$original_attachments = $db->attachments;
$original_options = $db->attachments[101]['document_options'];
$original_tracks = $db->tracks;
$original_sources = $db->media_sources;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'title' => 'Updated session title' ], 8 );
resource_writer_check( ! is_wp_error( $result ), 'focused resource update failed' . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() . ' ' . json_encode( $result->get_error_data() ) : '' ) );
resource_writer_check( 'Updated session title' === $db->attachments[101]['custom_title'], 'title alias was not stored in custom_title' );
resource_writer_check( '<p class="legacy">Preserve target HTML</p>' === $db->attachments[101]['description'] && 'legacy_context' === $db->attachments[101]['context'] && 29 === $db->attachments[101]['sort_order'], 'omitted target HTML, context, or sort order changed' );
resource_writer_check( $original_options === $db->attachments[101]['document_options'], 'omitted document_options bytes were normalized or rewritten' );
resource_writer_check( $db->attachments[100] === $original_attachments[100] && $db->attachments[102] === $original_attachments[102] && $db->attachments[103] === $original_attachments[103], 'update changed a neighbor or another scope' );
resource_writer_check( $db->tracks === $original_tracks && $db->media_sources === $original_sources, 'metadata update changed typed media tracks or sources' );
resource_writer_check( $result['resource']['custom_title'] === 'Updated session title' && ! array_key_exists( 'download_url', $result['resource'] ), 'response was not the exact stored row' );
resource_writer_check( 1 === $db->stale_translations && 9 === $db->content_revision, 'successful mutation did not stale and advance exactly once' );
resource_writer_check( $db->attachments[102] === $original_attachments[102] && 0 === $db->scoped_read_count && 1 === $db->target_read_count, 'focused update read or rewrote a malformed, sparse, or unlinked neighbor' );
resource_writer_check( [ [ 'update', 101 ] ] === array_map( static function( $write ) { return array_slice( $write, 0, 2 ); }, $db->attachment_writes ), 'focused update issued attachment DML outside its target relationship' );
resource_writer_check( [ 'custom_title' ] === array_keys( $db->attachment_writes[0][2] ), 'title-only update wrote omitted target metadata instead of using a one-field mask' );

$db = resource_writer_database();
$before_attachments = $db->attachments;
$result = $writer->mutate_resource( 5, 'detach', 101, 10, [], 8 );
resource_writer_check( ! is_wp_error( $result ), 'focused resource detach failed' );
resource_writer_check( null === $result['resource'] && 101 === $result['resource_id'] && 10 === $result['syllabus_id'], 'detach response did not identify the removed relationship' );
resource_writer_check( ! isset( $db->attachments[101] ) && $db->attachments[102] === $before_attachments[102] && $db->attachments[103] === $before_attachments[103], 'detach removed or changed neighbor metadata or another scope' );
resource_writer_check( ! isset( $db->tracks[2] ) && ! isset( $db->media_sources[2] ) && isset( $db->tracks[3], $db->tracks[4] ), 'detach did not clean only the removed resource tracks' );
resource_writer_check( 9 === $db->content_revision && 1 === $db->stale_translations, 'detach did not advance source revision exactly once' );
resource_writer_check( 0 === $db->scoped_read_count && [ [ 'delete', 101 ] ] === array_map( static function( $write ) { return array_slice( $write, 0, 2 ); }, $db->attachment_writes ), 'detach scanned or deleted an attachment other than the exact target' );

// Scoped IDs, foreign syllabi, revision conflicts, and field validation all refuse writes.
$refusals = [
	[ 'wrong-scope-id', 5, 'update', 103, 10, [ 'title' => 'Wrong scope' ], 8 ],
	[ 'wrong-course-id', 5, 'update', 190, 10, [ 'title' => 'Wrong course' ], 8 ],
	[ 'wrong-course-syllabus', 5, 'create', 0, 90, [ 'title' => 'Wrong syllabus', 'url' => 'https://example.org/x' ], 8 ],
	[ 'stale-revision', 5, 'create', 0, 10, [ 'title' => 'Stale', 'url' => 'https://example.org/x' ], 7 ],
	[ 'missing-revision', 5, 'create', 0, 10, [ 'title' => 'Missing', 'url' => 'https://example.org/x' ], null ],
	[ 'unknown-field', 5, 'update', 101, 10, [ 'surprise' => true ], 8 ],
	[ 'context-field', 5, 'update', 101, 10, [ 'context' => 'link' ], 8 ],
	[ 'empty-title', 5, 'create', 0, 10, [ 'title' => '   ', 'url' => 'https://example.org/empty-title' ], 8 ],
	[ 'invalid-url', 5, 'create', 0, 10, [ 'title' => 'Bad URL', 'url' => 'javascript:alert(1)' ], 8 ],
	[ 'invalid-type', 5, 'create', 0, 10, [ 'title' => 'Bad type', 'library_item_id' => '702' ], 8 ],
	[ 'invalid-document-options', 5, 'create', 0, 10, [ 'title' => 'Bad options', 'document_options' => 'not-an-array' ], 8 ],
	[ 'ownership-change', 5, 'update', 101, 10, [ 'library_sync_mode' => 'linked' ], 8 ],
];
foreach ( $refusals as [ $case, $course_id, $operation, $resource_id, $scope_id, $fields, $revision ] ) {
	$db = resource_writer_database();
	$before = $db->attachments;
	$result = $writer->mutate_resource( $course_id, $operation, $resource_id, $scope_id, $fields, $revision );
	resource_writer_check( is_wp_error( $result ), $case . ' was accepted' );
	$data = $result->get_error_data();
	resource_writer_check( is_array( $data ) && true === ( $data['resource_effects_absent'] ?? false ), $case . ' did not prove effects absent after refusal/rollback' );
	resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && 0 === $db->stale_translations, $case . ' changed business data or revision' );
}

$db = resource_writer_database();
$db->missing_library_item_id = 702;
$before = $db->attachments;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Missing Library item', 'library_item_id' => 702 ], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'stale Library references were not refused with verified rollback' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision, 'stale Library reference changed resource or course revision' );

// Checked focused reads and failed inserts stop or roll back before acknowledging a resource.
$db = resource_writer_database();
$db->fail_sort_read = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Read failure', 'url' => 'https://example.org/read' ], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed next-position read was not safely refused' );
resource_writer_check( 1 === $db->sort_read_count && 0 === $db->scoped_read_count && 0 === $db->writes && 8 === $db->content_revision, 'failed next-position read scanned neighbors or wrote before failing' );

$db = resource_writer_database();
$db->fail_target_read = true;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'title' => 'Target read failure' ], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed target-row read was not safely refused' );
resource_writer_check( 1 === $db->target_read_count && 0 === $db->scoped_read_count && 0 === $db->writes && 8 === $db->content_revision, 'failed target-row read scanned neighbors or wrote before failing' );

$db = resource_writer_database();
$before = $db->attachments;
$db->fail_track_read = true;
$result = $writer->mutate_resource( 5, 'detach', 101, 10, [], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed local-track read was not safely refused' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && 0 === $db->stale_translations, 'failed local-track read detached data or advanced the course revision' );

$db = resource_writer_database();
$before = $db->attachments;
$db->fail_insert = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Insert failure', 'url' => 'https://example.org/insert' ], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed insert did not return a verified rollback' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && 0 === $db->stale_translations, 'failed insert did not roll back resource and revision changes' );

$db = resource_writer_database();
$before = $db->attachments;
$db->fail_readback = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Readback failure', 'url' => 'https://example.org/readback' ], 8 );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed stored-row readback did not roll back' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && 0 === $db->stale_translations, 'failed readback left resource or revision effects behind' );

// A failed receipt callback rolls back its own receipt write with the business mutation.
$db = resource_writer_database();
$before = $db->attachments;
$callback_calls = 0;
$callback_in_transaction = false;
$callback_response = null;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Receipt failure', 'url' => 'https://example.org/receipt' ], 8, static function( $response ) use ( $db, &$callback_calls, &$callback_in_transaction, &$callback_response ) {
	$callback_calls++;
	$callback_in_transaction = $db->transaction_open;
	$callback_response = $response;
	$db->receipts[1] = $response;
	return false;
} );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'receipt callback failure did not report verified rollback' );
resource_writer_check( 1 === $callback_calls && $before === $db->attachments && [] === $db->receipts && 8 === $db->content_revision && 0 === $db->stale_translations, 'receipt callback failure left data or revision effects behind' );
resource_writer_check( $callback_in_transaction && is_array( $callback_response ) && $callback_response['resource_id'] > 0 && 9 === $callback_response['content_revision'] && 10 === $callback_response['syllabus_id'], 'receipt callback did not receive the exact response inside the business transaction' );
resource_writer_check( [] === $GLOBALS['resource_writer_actions'], 'rollback fired post-commit hooks' );

$db = resource_writer_database();
$db->rollback_stays_active = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Rollback uncertain', 'url' => 'https://example.org/rollback-uncertain' ], 8, static function( $response ) {
	return false;
} );
$data = is_wp_error( $result ) ? $result->get_error_data() : null;
resource_writer_check( is_wp_error( $result ) && is_array( $data ) && empty( $data['resource_effects_absent'] ) && true === ( $data['rollback_failed'] ?? false ) && true === ( $data['reconciliation_required'] ?? false ), 'uncertain rollback claimed that resource effects were absent' );

$db = resource_writer_database();
$db->fail_start = true;
$db->start_opens_before_error = true;
$db->rollback_stays_active = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Start uncertain', 'url' => 'https://example.org/start-uncertain' ], 8 );
$data = is_wp_error( $result ) ? $result->get_error_data() : null;
resource_writer_check( is_wp_error( $result ) && is_array( $data ) && empty( $data['resource_effects_absent'] ) && true === ( $data['rollback_failed'] ?? false ) && true === ( $data['reconciliation_required'] ?? false ), 'uncertain START cleanup claimed that resource effects were absent' );

$db = resource_writer_database();
$db->fail_start = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Start cleaned', 'url' => 'https://example.org/start-cleaned' ], 8 );
$data = is_wp_error( $result ) ? $result->get_error_data() : null;
resource_writer_check( is_wp_error( $result ) && is_array( $data ) && true === ( $data['resource_effects_absent'] ?? false ) && true === ( $data['retryable'] ?? false ), 'verified START cleanup did not report absent effects' );

$db = resource_writer_database();
$before = $db->attachments;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Receipt error', 'url' => 'https://example.org/receipt-error' ], 8, static function( $response ) {
	return new WP_Error( 'receipt_write_failed', 'Receipt could not be stored.', [ 'status' => 500 ] );
} );
resource_writer_check( is_wp_error( $result ) && 'receipt_write_failed' === $result->get_error_code() && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'WP_Error receipt callback did not roll back and preserve its error' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && 0 === $db->stale_translations, 'WP_Error receipt callback left effects behind' );

// Commit uncertainty never advertises absence or permits a retry.
$db = resource_writer_database();
$db->uncertain_commit = true;
$result = $writer->mutate_resource( 5, 'create', 0, 10, [ 'title' => 'Uncertain commit', 'url' => 'https://example.org/commit' ], 8, static function( $response ) use ( $db ) {
	$db->receipts[1] = $response;
	return true;
} );
resource_writer_check( is_wp_error( $result ), 'uncertain commit was reported as success' );
$data = $result->get_error_data();
resource_writer_check( is_array( $data ) && empty( $data['resource_effects_absent'] ) && false === ( $data['retryable'] ?? true ) && true === ( $data['reconciliation_required'] ?? false ), 'uncertain commit lost its no-retry reconciliation state or claimed absent effects' );
resource_writer_check( 9 === $db->content_revision && isset( $db->receipts[1] ) && count( $db->attachments ) === 6, 'uncertain commit fixture did not preserve its possibly committed effects for reconciliation' );
resource_writer_check( [] === $GLOBALS['resource_writer_actions'], 'uncertain commit fired post-commit hooks' );

// Admission includes every update_syllabus table plus the transactional receipt ledger.
$db = resource_writer_database();
$before_attachments = $db->attachments;
$before_tracks = $db->tracks;
$before_sources = $db->media_sources;
$result = $writer->mutate_resource( 5, 'create', 0, 0, [
	'title' => 'Linked Library resource',
	'library_item_id' => 701,
	'library_sync_mode' => 'linked',
], 8 );
resource_writer_check( is_wp_error( $result ) && 'library_version_binding_required' === $result->get_error_code(), 'a fresh linked resource without a selected version was accepted' );
resource_writer_check( $before_attachments === $db->attachments && $before_tracks === $db->tracks && $before_sources === $db->media_sources && 8 === $db->content_revision, 'a fresh linked resource without a pin left effects behind' );

$db = resource_writer_database();
$before_attachments = $db->attachments;
$before_tracks = $db->tracks;
$before_sources = $db->media_sources;
$result = $writer->mutate_resource( 5, 'create', 0, 0, [
	'title' => 'Linked Library resource',
	'library_item_id' => 701,
	'library_sync_mode' => 'linked',
	'library_version_id' => 950,
	'description' => 'Preserve canonical source bytes.',
], 8 );
resource_writer_check( ! is_wp_error( $result ), 'a fresh linked resource with a selected version failed' . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() . ' ' . json_encode( $result->get_error_data() ) : '' ) );
$linked_id = $result['resource_id'];
$main_tracks = array_values( array_filter( $db->tracks, static function( $track ) use ( $linked_id ) {
	return 'attachment' === ( $track['entity_type'] ?? '' ) && (int) ( $track['entity_id'] ?? 0 ) === $linked_id && 'main' === ( $track['role'] ?? '' );
} ) );
$main_sources = array_values( array_filter( $db->media_sources, static function( $source ) use ( $main_tracks ) {
	return $main_tracks && (int) ( $source['track_id'] ?? 0 ) === (int) $main_tracks[0]['id'];
} ) );
resource_writer_check( 1 === count( $main_tracks ) && 1 === count( $main_sources ), 'fresh linked create did not create exactly one main track and source' );
resource_writer_check( 950 === (int) $main_sources[0]['library_version_id'] && 'ready' === $main_sources[0]['readiness_status'] && 1 === (int) $main_sources[0]['is_default'], 'fresh linked create did not bind the exact selected ready/default version' );
resource_writer_check( ! array_key_exists( 'library_version_id', $db->attachments[ $linked_id ] ), 'the input-only version pin leaked into the attachment row' );
resource_writer_check( 'Linked Library resource' === $db->attachments[ $linked_id ]['custom_title'] && 'Preserve canonical source bytes.' === $db->attachments[ $linked_id ]['description'], 'fresh linked create did not preserve submitted resource metadata' );
resource_writer_check( 9 === $db->content_revision && 1 === $db->stale_translations, 'fresh linked create advanced the course revision more or less than once' );
resource_writer_check( $before_attachments[100] === $db->attachments[100] && $before_attachments[101] === $db->attachments[101] && $before_tracks === array_intersect_key( $db->tracks, $before_tracks ) && $before_sources === array_intersect_key( $db->media_sources, $before_sources ), 'fresh linked create changed neighboring resources or media sources' );
$first_item_lock = array_search( 'library_item', $db->binding_lock_order, true );
$first_version_lock = array_search( 'library_version', $db->binding_lock_order, true );
$course_lock = array_search( 'course_revision', $db->binding_lock_order, true );
resource_writer_check( false !== $first_item_lock && false !== $first_version_lock && false !== $course_lock && $first_item_lock < $first_version_lock && $first_version_lock < $course_lock, 'fresh linked create did not take Library item/version locks before the course revision lock' );

$db = resource_writer_database();
$before_attachments = $db->attachments;
$before_tracks = $db->tracks;
$before_sources = $db->media_sources;
$db->fail_binding_source_insert = true;
$receipt_calls = 0;
$result = $writer->mutate_resource( 5, 'create', 0, 0, [
	'title' => 'Binding source failure',
	'library_item_id' => 701,
	'library_sync_mode' => 'linked',
	'library_version_id' => 950,
], 8, static function( $response ) use ( &$receipt_calls ) {
	$receipt_calls++;
	return true;
} );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'failed binding source write did not report a verified rollback' );
resource_writer_check( $before_attachments === $db->attachments && $before_tracks === $db->tracks && $before_sources === $db->media_sources && [] === $db->receipts && 0 === $receipt_calls && 8 === $db->content_revision, 'failed binding source write left resource, track, source, revision, or receipt effects' );

$db = resource_writer_database();
$before_attachments = $db->attachments;
$before_tracks = $db->tracks;
$before_sources = $db->media_sources;
$db->fail_binding_source_readback = true;
$result = $writer->mutate_resource( 5, 'create', 0, 0, [
	'title' => 'Binding readback failure',
	'library_item_id' => 701,
	'library_sync_mode' => 'linked',
	'library_version_id' => 950,
], 8 );
resource_writer_check( is_wp_error( $result ) && 'resource_library_binding_readback_failed' === $result->get_error_code() && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'binding readback failure did not roll back the resource mutation' );
resource_writer_check( $before_attachments === $db->attachments && $before_tracks === $db->tracks && $before_sources === $db->media_sources && 8 === $db->content_revision, 'binding readback failure left source, track, resource, or revision effects' );

$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 701;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['document_options'] = null;
$db->tracks[2] = array(
	'id' => 2,
	'course_id' => 5,
	'entity_type' => 'attachment',
	'entity_id' => 101,
	'role' => 'main',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'readiness_status' => 'ready',
	'is_default' => 1,
);
$db->media_sources[2] = array(
	'id' => 2,
	'track_id' => 2,
	'library_version_id' => 950,
	'readiness_status' => 'ready',
	'is_default' => 1,
);
$neighbor = $db->attachments[102];
$before_revision = $db->content_revision;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [
	'library_version_id' => 950,
], $before_revision );
resource_writer_check( ! is_wp_error( $result ), 'explicit version selection on an existing linked resource failed' . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() : '' ) );
$pinned_track_sources = array_values( array_filter( $db->media_sources, static function( $source ) {
	return 2 === (int) ( $source['track_id'] ?? 0 );
} ) );
resource_writer_check( 4 === count( $db->tracks ) && 4 === count( $db->media_sources ) && isset( $db->tracks[2] ) && 1 === count( $pinned_track_sources ) && 950 === (int) $pinned_track_sources[0]['library_version_id'], 'same-item pin update created a duplicate logical main track or changed the pin' );
resource_writer_check( $neighbor === $db->attachments[102] && $before_revision + 1 === $db->content_revision, 'same-item pin update changed a neighbor or advanced the revision incorrectly' );

$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 702;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['document_options'] = null;
$db->tracks[2] = array(
	'id' => 2,
	'course_id' => 5,
	'entity_type' => 'attachment',
	'entity_id' => 101,
	'role' => 'main',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'readiness_status' => 'ready',
	'is_default' => 1,
);
$db->media_sources[2] = array( 'id' => 2, 'track_id' => 2, 'library_version_id' => 949, 'readiness_status' => 'ready', 'is_default' => 1 );
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'library_item_id' => 701, 'library_version_id' => 950 ], 8 );
$changed_item_sources = array_values( array_filter( $db->media_sources, static function( $source ) { return 2 === (int) ( $source['track_id'] ?? 0 ); } ) );
resource_writer_check( ! is_wp_error( $result ) && 1 === count( $changed_item_sources ) && 950 === (int) $changed_item_sources[0]['library_version_id'] && 701 === (int) $db->attachments[101]['library_item_id'], 'changing an existing linked primary item with a selected pin did not update the same main binding' );

$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 702;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['document_options'] = null;
$before = $db->attachments;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'library_item_id' => 701 ], 8 );
resource_writer_check( is_wp_error( $result ) && 'library_version_binding_required' === $result->get_error_code() && $before === $db->attachments && 8 === $db->content_revision, 'changing the linked primary item without a selected version was accepted or left writes' );

$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 701;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['document_options'] = null;
$before = $db->attachments;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'title' => 'Legacy linked title' ], 8 );
resource_writer_check( ! is_wp_error( $result ) && 'Legacy linked title' === $db->attachments[101]['custom_title'], 'metadata-only legacy linked title edit began requiring a new version pin' );
resource_writer_check( $before[102] === $db->attachments[102] && 9 === $db->content_revision, 'metadata-only legacy linked title edit changed neighbors or failed its single revision advance' );

// Ownership immutability wins over an otherwise inapplicable version pin.
$db = resource_writer_database();
$db->attachments[101]['library_item_id'] = 701;
$db->attachments[101]['library_sync_mode'] = 'linked';
$db->attachments[101]['document_options'] = null;
$before = $db->attachments;
$result = $writer->mutate_resource( 5, 'update', 101, 10, [ 'library_sync_mode' => 'owned', 'library_version_id' => 950 ], 8 );
resource_writer_check( is_wp_error( $result ) && 'library_sync_mode_immutable' === $result->get_error_code() && 409 === $result->get_error_data()['status'], 'a direct writer mode conversion with a pin did not retain its immutable-mode conflict' );
resource_writer_check( $before === $db->attachments && 8 === $db->content_revision && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'a refused mode conversion with a pin left effects' );

// A failed receipt after successful binding rolls back the whole linked create.
$db = resource_writer_database();
$before_attachments = $db->attachments;
$before_tracks = $db->tracks;
$before_sources = $db->media_sources;
$result = $writer->mutate_resource( 5, 'create', 0, 0, [
	'title' => 'Binding receipt failure',
	'library_item_id' => 701,
	'library_sync_mode' => 'linked',
	'library_version_id' => 950,
], 8, static function( $response ) use ( $db ) {
	$db->receipts[1] = $response;
	return false;
} );
resource_writer_check( is_wp_error( $result ) && true === ( $result->get_error_data()['resource_effects_absent'] ?? false ), 'receipt failure after binding did not report a verified rollback' );
resource_writer_check( $before_attachments === $db->attachments && $before_tracks === $db->tracks && $before_sources === $db->media_sources && [] === $db->receipts && 8 === $db->content_revision, 'receipt failure after binding did not roll back the linked resource, main source, and revision atomically' );

// Admission includes every update_syllabus table plus the transactional receipt ledger.
$db = resource_writer_database();
$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
$started = $transaction->start( 'mutate_resource' );
$expected_tables = [
	'wp_iarf_lms_courses', 'wp_iarf_lms_localizations', 'wp_iarf_lms_media_tracks', 'wp_iarf_lms_course_languages',
	'wp_iarf_lms_syllabus', 'wp_iarf_lms_attachments', 'wp_iarf_lms_syllabus_contributors', 'wp_iarf_lms_media_sources',
	'wp_iarf_request_idempotency',
];
resource_writer_check( true === $started && $expected_tables === $db->admitted_tables, 'mutate_resource did not admit the exact transactional footprint' );
resource_writer_check( true === $transaction->rollback(), 'mutate_resource transaction fixture did not roll back cleanly' );

// Rebinding a hosted document with an old URL mirror does not silently
// convert its material context into an external link.
$db = resource_writer_database();
$db->attachments[102]['library_item_id'] = 951;
$db->attachments[102]['context'] = 'resource';
$rebound = $writer->mutate_resource( 5, 'update', 102, 10, array( 'library_item_id' => 701 ), 8 );
resource_writer_check( ! is_wp_error( $rebound ) && 'resource' === $db->attachments[102]['context'], 'Library rebind must not infer link context from a stale URL.' );

// A published LMS-owned Library item remains a link when its URL changes.
// The old heuristic wrongly treated every positive Library item ID as a file.
$db = resource_writer_database();
$db->attachments[102]['library_item_id'] = 951;
$db->attachments[102]['context'] = 'resource';
$updated_link = $writer->mutate_resource( 5, 'update', 102, 10, array( 'url' => 'https://example.org/new-reading' ), 8 );
resource_writer_check( ! is_wp_error( $updated_link ) && 'link' === $db->attachments[102]['context'] && 951 === $db->attachments[102]['library_item_id'], 'Updating a published owned link must retain external-link semantics.' );

echo "LMS resource draft writer test passed.\n";
