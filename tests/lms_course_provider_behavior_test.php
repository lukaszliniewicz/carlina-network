<?php
declare(strict_types=1);

/*
 * Standalone characterization of the real LMS Course service's provider
 * boundary. Every database, Calendar, Zoom, and publication-history call is
 * handled by a deterministic double; WordPress is never bootstrapped.
 */

$source_root = getenv( 'IARF_PROVIDER_SOURCE_ROOT' );
if ( false === $source_root || '' === $source_root ) $source_root = dirname( __DIR__ );
$source_root = realpath( $source_root );
if ( false === $source_root ) {
	fwrite( STDERR, "IARF_PROVIDER_SOURCE_ROOT does not resolve to a repository root.\n" );
	exit( 2 );
}
$course_service_file = $source_root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
if ( ! is_file( $course_service_file ) ) {
	fwrite( STDERR, "The LMS Course service was not found under IARF_PROVIDER_SOURCE_ROOT.\n" );
	exit( 2 );
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $source_root . DIRECTORY_SEPARATOR );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );

final class IARF_Course_Provider_Test_Error extends RuntimeException {}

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
		if ( '' !== (string) $code && (string) $code !== $this->code ) return;
		$this->data = is_array( $this->data ) && is_array( $data ) ? array_merge( $this->data, $data ) : $data;
	}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $value ): string { return trim( (string) $value ); }
function sanitize_key( $value ): string { return (string) ( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: '' ); }
function absint( $value ): int { return abs( (int) $value ); }

function iarf_course_provider_normalize( $value ) {
	if ( $value instanceof WP_Error ) {
		return [
			'error' => $value->get_error_code(),
			'message' => $value->get_error_message(),
			'data' => iarf_course_provider_normalize( $value->get_error_data() ),
		];
	}
	if ( $value instanceof IARF_Course_Provider_Test_Query ) {
		return [ 'template' => $value->template, 'args' => iarf_course_provider_normalize( $value->args ) ];
	}
	if ( $value instanceof WP_REST_Request ) {
		return [ 'method' => $value->get_method(), 'route' => $value->get_route(), 'body' => $value->get_body_params(), 'params' => $value->get_params() ];
	}
	if ( $value instanceof IARF_Course_Provider_Test_Response ) {
		return [ 'status' => $value->get_status(), 'error' => $value->is_error(), 'data' => $value->get_data() ];
	}
	if ( is_array( $value ) ) {
		$normalized = [];
		foreach ( $value as $key => $item ) $normalized[$key] = iarf_course_provider_normalize( $item );
		return $normalized;
	}
	if ( is_object( $value ) ) {
		return iarf_course_provider_normalize( get_object_vars( $value ) );
	}
	return $value;
}

final class IARF_Course_Provider_Test_Query {
	public string $template;
	public array $args;
	public function __construct( string $template, array $args ) { $this->template = $template; $this->args = $args; }
}

final class IARF_Course_Provider_Test_Response {
	private int $status;
	private array $data;
	public function __construct( int $status, array $data = [] ) { $this->status = $status; $this->data = $data; }
	public function is_error(): bool { return $this->status >= 400; }
	public function get_status(): int { return $this->status; }
	public function get_data(): array { return $this->data; }
}

final class WP_REST_Request {
	private string $method;
	private string $route;
	private array $body = [];
	private array $params = [];
	public function __construct( $method = 'GET', $route = '' ) { $this->method = strtoupper( (string) $method ); $this->route = (string) $route; }
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function set_body_params( $body ): void { $this->body = (array) $body; }
	public function get_body_params(): array { return $this->body; }
	public function set_param( $key, $value ): void { $this->params[(string) $key] = $value; }
	public function get_params(): array { return $this->params; }
}

final class IARF_Course_Provider_Test_Harness {
	public array $trace = [];
	public array $meta = [];
	public array $options = [];
	public array $published_snapshot = [];
	public $course_record = null;
	public array $resync_items = [];
	public array $live_syllabus_rows = [];
	public ?array $sync_job = null;
	public array $calendar_responses = [];
	public array $calendar_revision_lookups = [];
	public array $zoom = [];
	public array $course_relationships = [];
	public array $syllabus_contributors = [];
	public bool $fail_syllabus_mapping = false;
	public bool $fail_revision_payload = false;
	public $revision_payload_result = 1;
	public int $published_revision_id = 15;

	public function __construct( array $seed = [] ) {
		foreach ( $seed as $key => $value ) {
			if ( ! property_exists( $this, $key ) ) throw new IARF_Course_Provider_Test_Error( 'Unknown harness seed: ' . $key );
			$this->{$key} = $value;
		}
	}

	public function record( string $method, array $args = [], $result = null, array $extra = [] ): void {
		$event = [ 'method' => $method, 'args' => iarf_course_provider_normalize( $args ), 'result' => iarf_course_provider_normalize( $result ) ];
		foreach ( $extra as $key => $value ) $event[$key] = iarf_course_provider_normalize( $value );
		$this->trace[] = $event;
	}
}

function iarf_course_provider_harness(): IARF_Course_Provider_Test_Harness {
	return $GLOBALS['iarf_course_provider_harness'];
}

function iarf_course_provider_sql_parts( $query ): array {
	if ( $query instanceof IARF_Course_Provider_Test_Query ) return [ 'template' => $query->template, 'args' => $query->args ];
	return [ 'template' => (string) $query, 'args' => [] ];
}

function iarf_course_provider_compact_sql( string $sql ): string {
	return trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
}

final class IARF_Course_Provider_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	private IARF_Course_Provider_Test_Harness $harness;

	public function __construct( IARF_Course_Provider_Test_Harness $harness ) { $this->harness = $harness; }

	public function prepare( $query, ...$args ): IARF_Course_Provider_Test_Query {
		return new IARF_Course_Provider_Test_Query( (string) $query, $args );
	}

	public function get_row( $query, $output = OBJECT ) {
		$parts = iarf_course_provider_sql_parts( $query );
		$sql = iarf_course_provider_compact_sql( $parts['template'] );
		$expected = 'SELECT * FROM wp_iarf_lms_courses WHERE id = %d';
		if ( $sql !== $expected || 1 !== count( $parts['args'] ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.get_row: ' . $sql );
		$id = (int) $parts['args'][0];
		$row = null;
		$course_record = null === $this->harness->course_record ? null : (array) $this->harness->course_record;
		if ( null !== $course_record && (int) ( $course_record['id'] ?? 0 ) === $id ) {
			$row = (object) iarf_course_provider_normalize( $course_record );
		}
		$this->harness->record( 'wpdb.get_row', [ 'query' => $parts, 'output' => $output ], $row );
		return $row;
	}

	public function get_results( $query, $output = OBJECT ) {
		$parts = iarf_course_provider_sql_parts( $query );
		$sql = iarf_course_provider_compact_sql( $parts['template'] );
		$calendar_ids_sql = 'SELECT id, calendar_event_id FROM wp_iarf_lms_syllabus WHERE course_id = %d AND calendar_event_id > 0';
		$live_rows_sql = 'SELECT * FROM wp_iarf_lms_syllabus WHERE course_id = %d';
		if ( $sql === $calendar_ids_sql && 1 === count( $parts['args'] ) ) {
			$result = $this->harness->resync_items;
		} elseif ( $sql === $live_rows_sql && 1 === count( $parts['args'] ) && OBJECT_K === $output ) {
			$result = [];
			foreach ( $this->harness->live_syllabus_rows as $row ) {
				$row = (object) iarf_course_provider_normalize( $row );
				$result[(int) $row->id] = $row;
			}
		} else {
			throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.get_results: ' . $sql );
		}
		$this->harness->record( 'wpdb.get_results', [ 'query' => $parts, 'output' => $output ], $result );
		return $result;
	}

	public function get_var( $query ) {
		$parts = iarf_course_provider_sql_parts( $query );
		$sql = iarf_course_provider_compact_sql( $parts['template'] );
		$reader_prefix = 'SELECT r.payload FROM wp_iarf_lms_courses c INNER JOIN wp_iarf_lms_course_revisions r ON r.id = c.published_revision_id WHERE c.id = %d AND ';
		$reader_active = $reader_prefix . "c.status = 'published' AND r.revision_state = 'published'";
		$reader_inactive = $reader_prefix . "r.revision_state = 'published'";
		if ( ( $sql === $reader_active || $sql === $reader_inactive ) && 1 === count( $parts['args'] ) ) {
			$this->harness->record( 'IARF_LMS_Published_Snapshot_Reader::get', [ (int) $parts['args'][0], $sql === $reader_active ], $this->harness->published_snapshot );
			return wp_json_encode( $this->harness->published_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		if ( 'SELECT published_revision_id FROM wp_iarf_lms_courses WHERE id = %d' === $sql && 1 === count( $parts['args'] ) ) {
			$this->harness->record( 'wpdb.get_var', [ 'published_revision_id' => (int) $parts['args'][0] ], $this->harness->published_revision_id );
			return $this->harness->published_revision_id;
		}
		$expected = "SELECT before_state FROM wp_iarf_lms_sync_jobs WHERE id = %d AND lease_token = %s AND job_status = 'running'";
		if ( $sql !== $expected || 2 !== count( $parts['args'] ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.get_var: ' . $sql );
		$job = $this->harness->sync_job;
		$matches = $job
			&& (int) $job['id'] === (int) $parts['args'][0]
			&& (string) $job['lease_token'] === (string) $parts['args'][1]
			&& 'running' === (string) $job['job_status'];
		$result = $matches ? wp_json_encode( (array) $job['before_state'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null;
		$this->harness->record( 'wpdb.get_var', [ 'query' => $parts ], $result );
		return $result;
	}

	public function update( $table, $data, $where = [], $format = null, $where_format = null ) {
		$table = (string) $table;
		$data = (array) $data;
		$where = (array) $where;
		if ( 'wp_iarf_lms_sync_jobs' === $table ) {
			$before = $this->harness->sync_job ? (array) $this->harness->sync_job['before_state'] : null;
			$matches = $this->harness->sync_job
				&& $where === [
					'id' => (int) $this->harness->sync_job['id'],
					'lease_token' => (string) $this->harness->sync_job['lease_token'],
					'job_status' => 'running',
				]
				&& (int) ( $this->harness->sync_job['id'] ?? 0 ) === (int) ( $where['id'] ?? 0 )
				&& (string) ( $this->harness->sync_job['lease_token'] ?? '' ) === (string) ( $where['lease_token'] ?? '' )
				&& 'running' === (string) ( $this->harness->sync_job['job_status'] ?? '' );
			$result = $matches ? 1 : 0;
			$after = $before;
			if ( $matches && array_key_exists( 'before_state', $data ) ) {
				$after = json_decode( (string) $data['before_state'], true );
				if ( ! is_array( $after ) ) throw new IARF_Course_Provider_Test_Error( 'Journal write was not valid JSON.' );
				$this->harness->sync_job['before_state'] = $after;
			}
			$this->harness->record( 'wpdb.update', [ 'table' => $table, 'data' => $data, 'where' => $where, 'format' => $format, 'where_format' => $where_format ], $result, [ 'journal_before' => $before, 'journal_after' => $after ] );
			return $result;
		}
		if ( 'wp_iarf_lms_syllabus' === $table ) {
			$result = $this->harness->fail_syllabus_mapping ? false : 1;
			$this->harness->record( 'wpdb.update', [ 'table' => $table, 'data' => $data, 'where' => $where, 'format' => $format, 'where_format' => $where_format ], $result );
			return $result;
		}
		throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.update table: ' . $table );
	}

	public function query( $query ) {
		$parts = iarf_course_provider_sql_parts( $query );
		$sql = iarf_course_provider_compact_sql( $parts['template'] );
		$expected = "UPDATE wp_iarf_lms_course_revisions SET payload = %s, checksum = %s WHERE id = %d AND revision_state = 'published' AND id = (SELECT published_revision_id FROM wp_iarf_lms_courses WHERE id = %d)";
		if ( $sql !== $expected || 4 !== count( $parts['args'] ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.query: ' . $sql );
		if ( (int) $parts['args'][2] !== $this->harness->published_revision_id ) throw new IARF_Course_Provider_Test_Error( 'The snapshot was not written to the baseline revision.' );
		$result = $this->harness->fail_revision_payload ? false : $this->harness->revision_payload_result;
		$this->harness->record( 'wpdb.query', [ 'query' => $parts ], $result );
		return $result;
	}

	public function __call( string $name, array $arguments ) {
		throw new IARF_Course_Provider_Test_Error( 'Unexpected wpdb.' . $name . ' call.' );
	}
}

final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ): array {
		$harness = iarf_course_provider_harness();
		if ( ! $harness->course_relationships ) throw new IARF_Course_Provider_Test_Error( 'Unexpected contributor relationship read.' );
		$harness->record( 'IARF_LMS_Contributor_Service::get_for_course', [ (int) $course_id ], $harness->course_relationships );
		return $harness->course_relationships;
	}
	public function calendar_snapshot( $course_id, $syllabus_id ): array {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( (int) $syllabus_id, $harness->syllabus_contributors ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected syllabus contributor snapshot read.' );
		$result = $harness->syllabus_contributors[(int) $syllabus_id] ?? [];
		$harness->record( 'IARF_LMS_Contributor_Service::calendar_snapshot', [ (int) $course_id, (int) $syllabus_id ], $result );
		return $result;
	}
}

final class IARF_LMS_Publication_Service {
	/** The published revision as the calendar resync reads it: its bound sessions and the people it publishes. */
	public function get_published_snapshot( $course_id ): array {
		$harness = iarf_course_provider_harness();
		return [
			'course' => [ 'id' => (int) $course_id ],
			'syllabus' => array_map( static fn( $item ) => [ 'id' => (int) $item->id ], $harness->resync_items ),
			'course_relationships' => $harness->course_relationships,
			'syllabus_relationships' => $harness->syllabus_contributors,
		];
	}
	public function get_last_published_snapshot( $course_id ): array {
		$harness = iarf_course_provider_harness();
		$harness->record( 'IARF_LMS_Publication_Service::get_last_published_snapshot', [ (int) $course_id ], null );
		return ( new IARF_LMS_Published_Snapshot_Reader() )->get( (int) $course_id, false );
	}
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $view = '', $item = null ): string {
		$harness = iarf_course_provider_harness();
		$args = [ $course, $view ];
		if ( null !== $item ) $args[] = $item;
		$id = (int) ( $course->id ?? 0 );
		$url = 'https://network.example.test/courses/' . $id;
		if ( 'content' === $view ) $url .= '/content/' . (int) ( $item->id ?? 0 );
		$harness->record( 'IARF_LMS_Permalink_Service::course_url', $args, $url );
		return $url;
	}
}

final class IARF_LMS_Zoom_Service {
	public function preflight() {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( 'preflight', $harness->zoom ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Zoom preflight call.' );
		$result = $harness->zoom['preflight'];
		$harness->record( 'IARF_LMS_Zoom_Service::preflight', [], $result );
		return $result;
	}
	public function create_meeting( ...$args ) {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( 'create', $harness->zoom ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Zoom create call.' );
		$result = $harness->zoom['create'];
		$harness->record( 'IARF_LMS_Zoom_Service::create_meeting', $args, $result );
		return $result;
	}
	public function delete_meeting( ...$args ) {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( 'delete', $harness->zoom ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Zoom delete call.' );
		$result = $harness->zoom['delete'];
		$harness->record( 'IARF_LMS_Zoom_Service::delete_meeting', $args, $result );
		return $result;
	}
	public function update_meeting( ...$args ) {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( 'update', $harness->zoom ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Zoom update call.' );
		$result = $harness->zoom['update'];
		$harness->record( 'IARF_LMS_Zoom_Service::update_meeting', $args, $result );
		return $result;
	}
	public function find_meeting_by_idempotency_key( ...$args ) {
		$harness = iarf_course_provider_harness();
		if ( ! array_key_exists( 'find', $harness->zoom ) ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Zoom idempotency lookup.' );
		$result = $harness->zoom['find'];
		$harness->record( 'IARF_LMS_Zoom_Service::find_meeting_by_idempotency_key', $args, $result );
		return $result;
	}
}

final class IARF_Events_Repository {
	public static function find_event_by_source_revision( ...$args ) {
		$harness = iarf_course_provider_harness();
		if ( ! $harness->calendar_revision_lookups ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Calendar source-revision lookup.' );
		$result = array_shift( $harness->calendar_revision_lookups );
		$harness->record( 'IARF_Events_Repository::find_event_by_source_revision', $args, $result );
		return $result;
	}
}

final class IARF_Events_Service {
	public static function dispatch_request( $request ) {
		$harness = iarf_course_provider_harness();
		if ( ! $request instanceof WP_REST_Request ) throw new IARF_Course_Provider_Test_Error( 'Calendar dispatch received a non-REST request.' );
		if ( ! $harness->calendar_responses ) throw new IARF_Course_Provider_Test_Error( 'Unexpected Calendar provider call.' );
		$config = array_shift( $harness->calendar_responses );
		$response = $config instanceof IARF_Course_Provider_Test_Response
			? $config
			: new IARF_Course_Provider_Test_Response( (int) ( $config['status'] ?? 200 ), (array) ( $config['data'] ?? [] ) );
		$harness->record( 'IARF_Events_Service::dispatch_request', [ 'request' => $request ], $response );
		return $response;
	}
}

function get_post_meta( $post_id, $key, $single = false ) {
	$harness = iarf_course_provider_harness();
	$result = $harness->meta[(int) $post_id][(string) $key] ?? '';
	$harness->record( 'get_post_meta', [ (int) $post_id, (string) $key, (bool) $single ], $result );
	return $result;
}

function update_post_meta( $post_id, $key, $value ) {
	$harness = iarf_course_provider_harness();
	$harness->meta[(int) $post_id][(string) $key] = $value;
	$harness->record( 'update_post_meta', [ (int) $post_id, (string) $key, $value ], true );
	return true;
}

function get_option( $key, $default = false ) {
	$harness = iarf_course_provider_harness();
	$exists = array_key_exists( (string) $key, $harness->options );
	$result = $exists ? $harness->options[(string) $key] : $default;
	$harness->record( 'get_option', [ (string) $key, $default ], $result );
	return $result;
}

function update_option( $key, $value, $autoload = null ) {
	$harness = iarf_course_provider_harness();
	$updated = ! array_key_exists( (string) $key, $harness->options ) || $harness->options[(string) $key] !== $value;
	$harness->options[(string) $key] = $value;
	$harness->record( 'update_option', [ (string) $key, $value, $autoload ], $updated );
	return $updated;
}

function delete_option( $key ) {
	$harness = iarf_course_provider_harness();
	$existed = array_key_exists( (string) $key, $harness->options );
	unset( $harness->options[(string) $key] );
	$harness->record( 'delete_option', [ (string) $key ], $existed );
	return $existed;
}

function iarf_course_provider_install( array $seed = [] ): IARF_Course_Provider_Test_Harness {
	$harness = new IARF_Course_Provider_Test_Harness( $seed );
	$GLOBALS['iarf_course_provider_harness'] = $harness;
	$GLOBALS['wpdb'] = new IARF_Course_Provider_Test_DB( $harness );
	return $harness;
}

function iarf_course_provider_assert( bool $condition, string $message ): void {
	if ( ! $condition ) throw new IARF_Course_Provider_Test_Error( $message );
}

function iarf_course_provider_assert_same( $expected, $actual, string $message ): void {
	if ( $expected === $actual ) return;
	throw new IARF_Course_Provider_Test_Error( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
}

function iarf_course_provider_error_code( $value ): string {
	return $value instanceof WP_Error ? $value->get_error_code() : '';
}

function iarf_course_provider_error_data( $value ): array {
	return $value instanceof WP_Error && is_array( $value->get_error_data() ) ? $value->get_error_data() : [];
}

function iarf_course_provider_methods( array $trace ): array {
	return array_values( array_map( static function ( $event ) { return $event['method']; }, $trace ) );
}

function iarf_course_provider_filter_trace( array $trace, string $method ): array {
	return array_values( array_filter( $trace, static function ( $event ) use ( $method ) { return $event['method'] === $method; } ) );
}

function iarf_course_provider_job_seed( array $journal = [], int $job_id = 77, string $lease = 'lease-77' ): array {
	return [ 'sync_job' => [ 'id' => $job_id, 'lease_token' => $lease, 'job_status' => 'running', 'before_state' => array_merge( [ 'retained' => 'keep' ], $journal ) ] ];
}

function iarf_course_provider_course( int $id = 301, int $revision = 12 ): array {
	return [
		'id' => $id,
		'title' => 'Provider test course',
		'type' => 'course',
		'timezone' => 'UTC',
		'access_mode' => 'open',
		'requires_enrollment' => 0,
		'image_url' => '',
		'content_revision' => $revision,
	];
}

function iarf_course_provider_syllabus( array $overrides = [] ): array {
	return array_merge( [
		'id' => 14,
		'parent_id' => 0,
		'title' => 'Provider test session',
		'description' => 'Deterministic provider fixture.',
		'start_date' => '2099-02-03 10:00:00',
		'duration_minutes' => 60,
		'publish_to_calendar' => 0,
		'calendar_event_id' => 0,
		'zoom_mode' => 'none',
		'zoom_meeting_id' => '',
		'zoom_join_url' => '',
		'zoom_passcode' => '',
	], $overrides );
}

function iarf_course_provider_snapshot( array $syllabus = [], int $course_id = 301, int $revision = 12, array $extra = [] ): array {
	return array_merge( [
		'course' => iarf_course_provider_course( $course_id, $revision ),
		'syllabus' => $syllabus,
		'course_relationships' => [ 'contributors' => [], 'organisers' => [] ],
		'syllabus_relationships' => [],
		'publication_options' => [ 'zoom_policy' => 'required' ],
	], $extra );
}

function iarf_course_provider_guard( IARF_Course_Provider_Test_Harness $harness, $result = true, int $job_id = 77, string $lease = 'lease-77' ): callable {
	return static function () use ( $harness, $result, $job_id, $lease ) {
		$harness->record( 'publication_lease_guard', [ 'job_id' => $job_id, 'lease_token' => $lease ], $result );
		return $result;
	};
}

function iarf_course_provider_case( array &$cases, string $name, callable $body ): void {
	$harness = iarf_course_provider_install();
	try {
		$result = $body( $harness );
		if ( is_array( $result ) && ! empty( $result['__composite_case'] ) ) {
			$cases[] = [ 'name' => $name, 'result' => iarf_course_provider_normalize( $result['result'] ), 'trace' => iarf_course_provider_normalize( $result['trace'] ) ];
		} else {
			$cases[] = [ 'name' => $name, 'result' => iarf_course_provider_normalize( $result ), 'trace' => iarf_course_provider_normalize( iarf_course_provider_harness()->trace ) ];
		}
	} catch ( Throwable $error ) {
		fwrite( STDERR, "LMS course provider behavior failed in '{$name}': " . $error->getMessage() . "\n" );
		fwrite( STDERR, "Trace: " . wp_json_encode( iarf_course_provider_normalize( iarf_course_provider_harness()->trace ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
		exit( 1 );
	}
}

function iarf_course_provider_stage( array $seed, callable $body ): array {
	$harness = iarf_course_provider_install( $seed );
	$result = $body( $harness );
	return [ 'result' => iarf_course_provider_normalize( $result ), 'trace' => $harness->trace ];
}

function iarf_course_provider_composite( array $stages ): array {
	$result = [];
	$trace = [];
	foreach ( $stages as $name => $stage ) {
		$result[$name] = $stage['result'];
		foreach ( $stage['trace'] as $event ) {
			$event['stage'] = $name;
			$trace[] = $event;
		}
	}
	return [ '__composite_case' => true, 'result' => $result, 'trace' => $trace ];
}

set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
	if ( 0 === ( error_reporting() & $severity ) ) return false;
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );

require_once $course_service_file;

$cases = [];

iarf_course_provider_case( $cases, 'empty candidate avoids course and syllabus database reads and Calendar/Zoom calls', static function ( $harness ) {
	$service = new IARF_Course_Service();
	$result = $service->validate_publication_integrations( 301, iarf_course_provider_snapshot() );
	iarf_course_provider_assert( is_array( $result ) && true === $result['valid'], 'An empty immutable candidate should validate.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_row' ), 'Empty candidate unexpectedly read the canonical course row.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_results' ), 'Empty candidate unexpectedly read canonical syllabus rows.' );
	$db_calls = array_values( array_filter( $harness->trace, static function ( $event ) { return 0 === strpos( $event['method'], 'wpdb.' ); } ) );
	iarf_course_provider_assert_same( [], $db_calls, 'Empty candidate unexpectedly called wpdb.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Empty candidate called Calendar.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ), 'Empty candidate called Zoom.' );
	$publication_reads = iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Publication_Service::get_last_published_snapshot' );
	iarf_course_provider_assert_same( [ 301 ], $publication_reads[0]['args'], 'The immutable candidate must perform one published-snapshot lookup for its course.' );
	iarf_course_provider_assert_same( 1, count( $publication_reads ), 'Published-snapshot lookup count changed.' );
	$reader_reads = iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' );
	iarf_course_provider_assert_same( [ 301, false ], $reader_reads[0]['args'], 'Published-snapshot reader received an unexpected identity or activity requirement.' );
	iarf_course_provider_assert_same( 1, count( $reader_reads ), 'Published-snapshot reader count changed.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'candidate for another course returns 409 before reads or providers', static function ( $harness ) {
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, iarf_course_provider_snapshot( [], 302 ) );
	iarf_course_provider_assert_same( 'publication_snapshot_course_mismatch', iarf_course_provider_error_code( $result ), 'Wrong-course candidate was accepted.' );
	iarf_course_provider_assert_same( 409, iarf_course_provider_error_data( $result )['status'] ?? null, 'Wrong-course candidate did not return 409.' );
	iarf_course_provider_assert_same( [], $harness->trace, 'Wrong-course candidate performed reads or provider calls.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'missing live course returns 404 after one canonical course read', static function ( $harness ) {
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301 );
	iarf_course_provider_assert_same( 'course_not_found', iarf_course_provider_error_code( $result ), 'Missing course did not return course_not_found.' );
	iarf_course_provider_assert_same( 404, iarf_course_provider_error_data( $result )['status'] ?? null, 'Missing course did not return 404.' );
	$reads = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_row' );
	iarf_course_provider_assert_same( 1, count( $reads ), 'Missing course must use exactly one canonical course read.' );
	iarf_course_provider_assert_same( [ 'template' => 'SELECT * FROM wp_iarf_lms_courses WHERE id = %d', 'args' => [ 301 ] ], $reads[0]['args']['query'], 'Missing-course read query or scope changed.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ), 'Missing course called Zoom.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Missing course called Calendar.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'Calendar-required item without a start time is rejected', static function ( $harness ) {
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1, 'start_date' => '' ] ) ] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate );
	iarf_course_provider_assert_same( 'calendar_start_required', iarf_course_provider_error_code( $result ), 'Missing Calendar start time was accepted.' );
	iarf_course_provider_assert_same( 422, iarf_course_provider_error_data( $result )['status'] ?? null, 'Missing Calendar start time did not return 422.' );
	iarf_course_provider_assert_same( 14, iarf_course_provider_error_data( $result )['syllabus_id'] ?? null, 'Missing Calendar start time did not name its session.' );
	iarf_course_provider_assert_same( 'Provider test session', iarf_course_provider_error_data( $result )['title'] ?? null, 'Missing Calendar start time did not name its session title.' );
	iarf_course_provider_assert_same( '“Provider test session” is listed on the calendar but has no start time. Give it a time, or take it off the calendar.', $result instanceof WP_Error ? $result->get_error_message() : '', 'Missing Calendar start time message does not tell the author how to fix it.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_row' ), 'Candidate unexpectedly read the canonical course.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_results' ), 'Candidate unexpectedly read canonical syllabus rows.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ), 'Calendar structural error called Zoom.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' ) ), 'Candidate did not read the published snapshot exactly once.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'generated Zoom session without a start time is rejected with 422 naming the session', static function ( $harness ) {
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'zoom_mode' => 'generated', 'start_date' => '' ] ) ] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate );
	iarf_course_provider_assert_same( 'zoom_start_time_required', iarf_course_provider_error_code( $result ), 'Generated Zoom session without a start time was accepted.' );
	iarf_course_provider_assert_same( 422, iarf_course_provider_error_data( $result )['status'] ?? null, 'Generated Zoom start error did not return 422.' );
	iarf_course_provider_assert_same( 14, iarf_course_provider_error_data( $result )['syllabus_id'] ?? null, 'Generated Zoom start error did not name its session.' );
	iarf_course_provider_assert_same( 'Provider test session', iarf_course_provider_error_data( $result )['title'] ?? null, 'Generated Zoom start error did not name its session title.' );
	iarf_course_provider_assert_same( '“Provider test session” has a generated Zoom meeting but no start time. Give it a time, or switch generated Zoom off for this session.', $result instanceof WP_Error ? $result->get_error_message() : '', 'Generated Zoom start error message does not tell the author how to fix it.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ), 'Zoom structural error called Zoom.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'repeated Calendar session without a scheduled occurrence is rejected with 422 naming the session', static function ( $harness ) {
	$candidate = iarf_course_provider_snapshot( [
		iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1, 'title' => 'Repeated session', 'start_date' => '' ] ),
		iarf_course_provider_syllabus( [ 'id' => 15, 'parent_id' => 14, 'title' => 'First occurrence', 'start_date' => '' ] ),
		iarf_course_provider_syllabus( [ 'id' => 16, 'parent_id' => 14, 'title' => 'Second occurrence', 'start_date' => '' ] ),
	] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate );
	iarf_course_provider_assert_same( 'calendar_sessions_required', iarf_course_provider_error_code( $result ), 'Repeated Calendar session without a scheduled occurrence was accepted.' );
	iarf_course_provider_assert_same( 422, iarf_course_provider_error_data( $result )['status'] ?? null, 'Repeated Calendar session error did not return 422.' );
	iarf_course_provider_assert_same( 14, iarf_course_provider_error_data( $result )['syllabus_id'] ?? null, 'Repeated Calendar session error did not name its parent session.' );
	iarf_course_provider_assert_same( 'Repeated session', iarf_course_provider_error_data( $result )['title'] ?? null, 'Repeated Calendar session error did not name its parent title.' );
	iarf_course_provider_assert_same( '“Repeated session” is listed on the calendar as a repeated session but none of its occurrences has a start time. Give at least one occurrence a time, or take it off the calendar.', $result instanceof WP_Error ? $result->get_error_message() : '', 'Repeated Calendar session message does not tell the author how to fix it.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'reconcile generated Zoom session without a start time keeps 422 naming the session', static function ( $harness ) {
	$harness->zoom = [ 'preflight' => [ 'healthy' => true, 'checked_at' => '2099-01-01T00:00:00Z' ] ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'zoom_mode' => 'generated', 'start_date' => '', 'title' => 'Zoom session' ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate );
	iarf_course_provider_assert_same( 'zoom_start_time_required', iarf_course_provider_error_code( $result ), 'Reconciled generated Zoom session without a start time was accepted.' );
	iarf_course_provider_assert_same( 422, iarf_course_provider_error_data( $result )['status'] ?? null, 'Reconciled Zoom start error did not keep 422.' );
	iarf_course_provider_assert_same( 14, iarf_course_provider_error_data( $result )['syllabus_id'] ?? null, 'Reconciled Zoom start error did not name its session.' );
	iarf_course_provider_assert_same( 'Zoom session', iarf_course_provider_error_data( $result )['title'] ?? null, 'Reconciled Zoom start error did not name its session title.' );
	iarf_course_provider_assert( is_array( iarf_course_provider_error_data( $result )['integration_state'] ?? null ), 'Reconciled Zoom start error lost its integration state.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::create_meeting' ), 'Zoom start error created a meeting.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'reconcile Calendar-required item without a start time keeps 422 naming the session', static function ( $harness ) {
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1, 'start_date' => '', 'title' => 'Calendar session' ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate );
	iarf_course_provider_assert_same( 'calendar_start_required', iarf_course_provider_error_code( $result ), 'Reconciled Calendar item without a start time was accepted.' );
	iarf_course_provider_assert_same( 422, iarf_course_provider_error_data( $result )['status'] ?? null, 'Reconciled Calendar start error did not keep 422.' );
	iarf_course_provider_assert_same( 14, iarf_course_provider_error_data( $result )['syllabus_id'] ?? null, 'Reconciled Calendar start error did not name its session.' );
	iarf_course_provider_assert_same( 'Calendar session', iarf_course_provider_error_data( $result )['title'] ?? null, 'Reconciled Calendar start error did not name its session title.' );
	iarf_course_provider_assert_same( '“Calendar session” is listed on the calendar but has no start time. Give it a time, or take it off the calendar.', $result instanceof WP_Error ? $result->get_error_message() : '', 'Reconciled Calendar start message does not tell the author how to fix it.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Calendar start error called Calendar.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'generated Zoom session returns healthy deterministic preflight', static function ( $harness ) {
	$harness->zoom = [ 'preflight' => [ 'healthy' => true, 'checked_at' => '2099-01-01T00:00:00Z' ] ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'zoom_mode' => 'generated' ] ) ] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate );
	iarf_course_provider_assert( is_array( $result ) && true === ( $result['zoom']['healthy'] ?? false ), 'Healthy Zoom preflight was not reported.' );
	iarf_course_provider_assert_same( true, $result['zoom']['required'] ?? null, 'Generated Zoom was not marked required.' );
	iarf_course_provider_assert_same( '2099-01-01T00:00:00Z', $result['zoom']['checked_at'] ?? null, 'Zoom check time was not preserved deterministically.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ) ), 'Generated Zoom candidate must perform one preflight.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' ) ), 'Candidate preflight must read the prior published snapshot once.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'required Zoom health error is returned', static function ( $harness ) {
	$health_error = new WP_Error( 'zoom_auth_required', 'Deterministic Zoom authentication failure.', [ 'status' => 503, 'integration' => 'zoom' ] );
	$harness->zoom = [ 'preflight' => $health_error ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'zoom_mode' => 'generated' ] ) ] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate, 'required' );
	iarf_course_provider_assert_same( 'zoom_auth_required', iarf_course_provider_error_code( $result ), 'Required Zoom health failure was not returned.' );
	iarf_course_provider_assert_same( 503, iarf_course_provider_error_data( $result )['status'] ?? null, 'Required Zoom health failure lost its status.' );
	iarf_course_provider_assert_same( [], $harness->trace ? iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ) : [], 'Required Zoom health failure called Calendar.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' ) ), 'Generated Zoom candidate preflight must read the prior published snapshot once.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'defer retains the owned generated meeting and reports a warning', static function ( $harness ) {
	$health_error = new WP_Error( 'zoom_auth_required', 'Deterministic Zoom authentication failure.', [ 'status' => 503, 'integration' => 'zoom' ] );
	$harness->zoom = [ 'preflight' => $health_error ];
	$harness->published_snapshot = [ 'syllabus' => [ iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ) ] ];
	$candidate_row = iarf_course_provider_syllabus( [ 'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_passcode' => '', 'zoom_mode' => 'generated' ] );
	$candidate = iarf_course_provider_snapshot( [ $candidate_row ], 301, 12, [ 'publication_options' => [ 'zoom_policy' => 'defer' ] ] );
	$service = new IARF_Course_Service();
	$validation = $service->validate_publication_integrations( 301, $candidate, 'defer' );
	iarf_course_provider_assert( is_array( $validation ) && true === ( $validation['zoom']['deferred'] ?? false ), 'Explicit Zoom deferral was not reported.' );
	iarf_course_provider_assert_same( 'zoom_deferred', $validation['warnings'][0]['code'] ?? null, 'Deferred Zoom warning was missing.' );
	$state = $service->reconcile_publication_integrations( 301, $harness->published_snapshot, $candidate );
	iarf_course_provider_assert_same( 'zoom-owned-922', $state['syllabus']['14']['zoom_meeting_id'] ?? null, 'Deferred reconciliation did not retain the previously owned meeting ID.' );
	iarf_course_provider_assert_same( true, $state['zoom']['deferred'] ?? null, 'Reconciliation did not preserve deferred Zoom state.' );
	iarf_course_provider_assert_same( 2, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ) ), 'Validation and reconciliation must each perform one deterministic preflight.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' ) ), 'Validation must read the prior published snapshot exactly once.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::delete_meeting' ), 'Deferred reconciliation attempted to delete the owned meeting.' );
	return [ 'validation' => $validation, 'reconciliation' => $state ];
} );

iarf_course_provider_case( $cases, 'publication refuses a meeting number the course never published', static function ( $harness ) {
	$harness->zoom = [];
	$harness->published_snapshot = [ 'syllabus' => [ iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ) ] ];
	$candidate = iarf_course_provider_snapshot( [
		iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ),
		iarf_course_provider_syllabus( [ 'id' => 15, 'zoom_meeting_id' => 'zoom-foreign-5', 'zoom_mode' => 'generated' ] ),
	] );
	$service = new IARF_Course_Service();
	$validation = $service->validate_publication_integrations( 301, $candidate, 'required' );
	iarf_course_provider_assert_same( 'zoom_meeting_not_owned', iarf_course_provider_error_code( $validation ), 'Preflight accepted a Zoom meeting number this course never published.' );
	iarf_course_provider_assert_same( 15, iarf_course_provider_error_data( $validation )['syllabus_id'] ?? null, 'Preflight named the wrong session for the refused meeting number.' );
	$state = $service->reconcile_publication_integrations( 301, $harness->published_snapshot, $candidate );
	iarf_course_provider_assert_same( 'zoom_meeting_not_owned', iarf_course_provider_error_code( $state ), 'Reconciliation accepted a Zoom meeting number this course never published.' );
	$zoom_calls = array_filter( iarf_course_provider_methods( $harness->trace ), static function ( $method ) { return str_starts_with( (string) $method, 'IARF_LMS_Zoom_Service::' ); } );
	iarf_course_provider_assert_same( [], array_values( $zoom_calls ), 'A meeting number outside the course reached Zoom.' );
	return [ 'validation' => iarf_course_provider_error_code( $validation ), 'reconciliation' => iarf_course_provider_error_code( $state ) ];
} );

iarf_course_provider_case( $cases, 'publication keeps a copied meeting number the course published', static function ( $harness ) {
	$harness->zoom = [ 'preflight' => [ 'checked_at' => '2099-01-01T00:00:00+00:00' ] ];
	$harness->published_snapshot = [ 'syllabus' => [ iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ) ] ];
	$candidate = iarf_course_provider_snapshot( [
		iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ),
		iarf_course_provider_syllabus( [ 'id' => 15, 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ),
	] );
	$validation = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate, 'required' );
	iarf_course_provider_assert( is_array( $validation ) && true === ( $validation['valid'] ?? false ), 'Preflight refused a copied meeting number the course had published.' );
	return $validation;
} );

iarf_course_provider_case( $cases, 'defer rejects removal of an owned generated meeting', static function ( $harness ) {
	$harness->zoom = [ 'preflight' => new WP_Error( 'zoom_auth_required', 'Deterministic Zoom authentication failure.', [ 'status' => 503 ] ) ];
	$harness->published_snapshot = [ 'syllabus' => [ iarf_course_provider_syllabus( [ 'zoom_meeting_id' => 'zoom-owned-922', 'zoom_mode' => 'generated' ] ) ] ];
	$candidate = iarf_course_provider_snapshot( [], 301, 12, [ 'publication_options' => [ 'zoom_policy' => 'defer' ] ] );
	$result = ( new IARF_Course_Service() )->validate_publication_integrations( 301, $candidate, 'defer' );
	iarf_course_provider_assert_same( 'zoom_defer_unsafe', iarf_course_provider_error_code( $result ), 'Removing an owned meeting was allowed under Zoom deferral.' );
	iarf_course_provider_assert_same( 'deleted', iarf_course_provider_error_data( $result )['requested_zoom_mode'] ?? null, 'Unsafe deletion did not identify the deleted candidate row.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ) ), 'Removal validation must preflight Zoom once before rejecting.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Published_Snapshot_Reader::get' ) ), 'Removal validation must read the prior published snapshot exactly once.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'Calendar create journals planned and executing before POST and completes before hash meta without local mapping', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->calendar_revision_lookups = [ 0, 0 ];
	$harness->calendar_responses = [ [ 'status' => 201, 'data' => [ 'id' => 8101 ] ] ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$service = new IARF_Course_Service();
	$result = $service->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 8101, $result['syllabus']['14']['calendar_event_id'] ?? null, 'Calendar create ID was not captured in integration state.' );
	$job_updates = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' );
	$journal_events = array_values( array_filter( $job_updates, static function ( $event ) { return 'wp_iarf_lms_sync_jobs' === ( $event['args']['table'] ?? '' ); } ) );
	iarf_course_provider_assert_same( [ 'planned', 'executing', 'completed' ], array_map( static function ( $event ) { return $event['journal_after']['integration_operations']['calendar:upsert:14']['status'] ?? ''; }, $journal_events ), 'Calendar journal transition sequence changed.' );
	$methods = iarf_course_provider_methods( $harness->trace );
	$planned_index = array_search( 'wpdb.update', $methods, true );
	$guard_index = array_search( 'publication_lease_guard', $methods, true );
	$calendar_index = array_search( 'IARF_Events_Service::dispatch_request', $methods, true );
	$completed_index = false;
	$hash_index = array_search( 'update_option', $methods, true );
	foreach ( $journal_events as $event ) {
		if ( 'completed' === ( $event['journal_after']['integration_operations']['calendar:upsert:14']['status'] ?? '' ) ) {
			$completed_index = array_search( $event, $harness->trace, true );
		}
	}
	iarf_course_provider_assert( is_int( $planned_index ) && is_int( $guard_index ) && is_int( $calendar_index ) && is_int( $completed_index ) && is_int( $hash_index ) && $planned_index < $guard_index && $guard_index < $calendar_index && $calendar_index < $completed_index && $completed_index < $hash_index, 'Calendar create write order must be planned, guarded, executing, POST, completed, then the payload-hash write.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::preflight' ), 'Calendar-only create called Zoom.' );
	iarf_course_provider_assert_same( [], array_values( array_filter( iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' ), static function ( $event ) { return 'wp_iarf_lms_syllabus' === ( $event['args']['table'] ?? '' ); } ) ), 'Reconciliation persisted provider mapping before explicit apply.' );
	iarf_course_provider_assert( 1 === count( iarf_course_provider_filter_trace( $harness->trace, 'update_option' ) ) && preg_match( '/^[a-f0-9]{32}$/', (string) ( $harness->options['iarf_lms_calendar_payload_hash_8101'] ?? '' ) ), 'Calendar full-payload hash was not written to the payload-hash option.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'completed Calendar journal replay adopts its ID without Calendar provider write', static function ( $harness ) {
	$journal = [ 'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'completed', 'provider_id' => 8101, 'source_revision' => 'stable-source-revision' ] ] ];
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed( $journal ) );
	$harness->calendar_revision_lookups = [ 0 ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 8101, $result['syllabus']['14']['calendar_event_id'] ?? null, 'Completed Calendar journal ID was not adopted.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Completed replay repeated a Calendar provider write.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' ), 'Completed replay unexpectedly entered a new guarded operation.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'update_option' ) ), 'Replay did not retain the payload hash for the adopted ID.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'next publish skips Calendar write when only unrelated content revision changes', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->calendar_revision_lookups = [ 0, 0 ];
	$harness->calendar_responses = [ [ 'status' => 201, 'data' => [ 'id' => 8102 ] ] ];
	$service = new IARF_Course_Service();
	$initial = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$first = $service->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $initial, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	$event_count_before = count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ) );
	$hash_count_before = count( iarf_course_provider_filter_trace( $harness->trace, 'update_option' ) );
	$second = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1, 'calendar_event_id' => 8102 ] ) ], 301, 13 );
	$second_result = $service->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $second, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 12, $initial['course']['content_revision'], 'Initial candidate revision fixture drifted.' );
	iarf_course_provider_assert_same( 13, $second['course']['content_revision'], 'Follow-up candidate did not advance unrelated content revision.' );
	iarf_course_provider_assert_same( 8102, $first['syllabus']['14']['calendar_event_id'] ?? null, 'Initial event was not created.' );
	iarf_course_provider_assert_same( 8102, $second_result['syllabus']['14']['calendar_event_id'] ?? null, 'Existing event was not retained.' );
	iarf_course_provider_assert_same( $event_count_before, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ) ), 'Unrelated content revision triggered another Calendar write.' );
	iarf_course_provider_assert_same( $hash_count_before, count( iarf_course_provider_filter_trace( $harness->trace, 'update_option' ) ), 'Hash-match path rewrote the full Calendar payload hash.' );
	iarf_course_provider_assert( '' !== (string) ( $harness->options['iarf_lms_calendar_payload_hash_8102'] ?? '' ), 'Initial event hash was not present for the no-op publish.' );
	return [ 'first_publish' => $first, 'next_publish' => $second_result ];
} );

iarf_course_provider_case( $cases, 'lost journal lease read prevents all provider writes', static function ( $harness ) {
	$harness = iarf_course_provider_install( [ 'sync_job' => [ 'id' => 77, 'lease_token' => 'other-lease', 'job_status' => 'running', 'before_state' => [] ] ] );
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 'publication_job_lease_lost', iarf_course_provider_error_code( $result ), 'A stale lease was allowed to reconcile providers.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_var' ) ), 'Lost lease path did not perform exactly one guarded journal read.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' ), 'Lost lease path wrote the journal or local mapping.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Lost lease path called Calendar.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::create_meeting' ), 'Lost lease path called Zoom.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'lease guard rejection after planned journal prevents provider writes', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->calendar_revision_lookups = [ 0, 0 ];
	$lost = new WP_Error( 'publication_job_lease_lost', 'Deterministic lease guard rejection.', [ 'status' => 409 ] );
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness, $lost ) );
	iarf_course_provider_assert_same( 'publication_job_lease_lost', iarf_course_provider_error_code( $result ), 'Rejected lease guard did not stop reconciliation.' );
	$operations = (array) ( $harness->sync_job['before_state']['integration_operations'] ?? [] );
	iarf_course_provider_assert_same( 'planned', $operations['calendar:upsert:14']['status'] ?? null, 'Planned journal intent was not retained after guard rejection.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' ) ), 'Lease guard call count changed.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Rejected guard allowed a Calendar write.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::create_meeting' ), 'Rejected guard allowed a Zoom write.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'Calendar failure returns integration state and leaves journal executing', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->calendar_revision_lookups = [ 0, 0 ];
	$harness->calendar_responses = [ [ 'status' => 503, 'data' => [ 'message' => 'Deterministic Calendar outage.' ] ] ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 'calendar_sync_failed', iarf_course_provider_error_code( $result ), 'Calendar provider failure was not returned.' );
	$data = iarf_course_provider_error_data( $result );
	iarf_course_provider_assert_same( 'Deterministic Calendar outage.', $data['response']['message'] ?? null, 'Calendar provider error details were not preserved.' );
	iarf_course_provider_assert_same( 14, $data['integration_state']['syllabus']['14']['id'] ?? null, 'Failure omitted its integration state.' );
	$operation = $harness->sync_job['before_state']['integration_operations']['calendar:upsert:14'] ?? [];
	iarf_course_provider_assert_same( 'executing', $operation['status'] ?? null, 'Calendar failure did not retain executing journal state.' );
	iarf_course_provider_assert_same( 2, count( iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' ) ), 'Calendar failure wrote an unexpected completed journal or local mapping.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'update_option' ), 'Failed Calendar write persisted a successful payload hash.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'generated Zoom create uses stable idempotency arguments and captures provider identifiers', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->zoom = [
		'preflight' => [ 'healthy' => true, 'checked_at' => '2099-01-01T00:00:00Z' ],
		'create' => [ 'id' => 'zoom-501', 'join_url' => 'https://zoom.example.test/j/501', 'password' => 'fixed-pass' ],
	];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'title' => 'Generated session', 'zoom_mode' => 'generated', 'publish_to_calendar' => 0, 'duration_minutes' => 45 ] ) ] );
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, [ 'course' => iarf_course_provider_course(), 'syllabus' => [] ], $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	$expected_key = hash( 'sha256', implode( '|', [ 301, 12, 'zoom:create:14' ] ) );
	$creates = iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::create_meeting' );
	iarf_course_provider_assert_same( 1, count( $creates ), 'Generated Zoom create count changed.' );
	iarf_course_provider_assert_same( [ 'Provider test course - Generated session', '2099-02-03 10:00:00 UTC', 45, 'UTC', $expected_key ], $creates[0]['args'], 'Zoom create arguments or idempotency key changed.' );
	iarf_course_provider_assert_same( 'zoom-501', $result['syllabus']['14']['zoom_meeting_id'] ?? null, 'Zoom meeting ID was not captured.' );
	iarf_course_provider_assert_same( 'https://zoom.example.test/j/501', $result['syllabus']['14']['zoom_join_url'] ?? null, 'Zoom join URL was not captured.' );
	iarf_course_provider_assert_same( 'fixed-pass', $result['syllabus']['14']['zoom_passcode'] ?? null, 'Zoom passcode was not captured.' );
	$operation = $harness->sync_job['before_state']['integration_operations']['zoom:create:14'] ?? [];
	iarf_course_provider_assert_same( 'completed', $operation['status'] ?? null, 'Zoom create journal did not complete.' );
	iarf_course_provider_assert_same( $expected_key, $operation['idempotency_key'] ?? null, 'Zoom idempotency key was not retained in the journal.' );
	iarf_course_provider_assert_same( 'zoom-501', $operation['result']['id'] ?? null, 'Provider response was not retained in the journal.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Zoom-only create called Calendar.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'removed Calendar delete accepts 404 then deletes Zoom under ordered lease guards', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->zoom = [ 'preflight' => [ 'healthy' => true, 'checked_at' => '2099-01-01T00:00:00Z' ], 'delete' => true ];
	$harness->calendar_responses = [ [ 'status' => 404, 'data' => [ 'message' => 'Already absent.' ] ] ];
	$previous_row = iarf_course_provider_syllabus( [ 'calendar_event_id' => 9901, 'zoom_mode' => 'generated', 'zoom_meeting_id' => 'zoom-9901', 'publish_to_calendar' => 1 ] );
	$previous = [ 'course' => iarf_course_provider_course(), 'syllabus' => [ $previous_row ] ];
	$candidate = iarf_course_provider_snapshot();
	$result = ( new IARF_Course_Service() )->reconcile_publication_integrations( 301, $previous, $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	$provider_methods = array_values( array_filter( iarf_course_provider_methods( $harness->trace ), static function ( $method ) { return in_array( $method, [ 'IARF_Events_Service::dispatch_request', 'IARF_LMS_Zoom_Service::delete_meeting' ], true ); } ) );
	iarf_course_provider_assert_same( [ 'IARF_Events_Service::dispatch_request', 'IARF_LMS_Zoom_Service::delete_meeting' ], $provider_methods, 'Removed-session providers ran in an unexpected order.' );
	$guards = iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' );
	$calendar_index = array_search( 'IARF_Events_Service::dispatch_request', iarf_course_provider_methods( $harness->trace ), true );
	$zoom_index = array_search( 'IARF_LMS_Zoom_Service::delete_meeting', iarf_course_provider_methods( $harness->trace ), true );
	$guard_positions = [];
	foreach ( $harness->trace as $index => $event ) if ( 'publication_lease_guard' === $event['method'] ) $guard_positions[] = $index;
	iarf_course_provider_assert_same( 2, count( $guards ), 'Each removed provider operation must have a lease guard.' );
	iarf_course_provider_assert( $guard_positions[0] < $calendar_index && $calendar_index < $guard_positions[1] && $guard_positions[1] < $zoom_index, 'Provider writes were not preceded by their corresponding lease guards.' );
	$calendar_delete = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' )[0];
	iarf_course_provider_assert_same( [ 'status' => 404, 'error' => true, 'data' => [ 'message' => 'Already absent.' ] ], $calendar_delete['result'], 'Calendar 404 was not represented as the expected idempotent absence.' );
	iarf_course_provider_assert_same( [ 'zoom-9901' ], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::delete_meeting' )[0]['args'], 'Removed Zoom delete targeted the wrong meeting.' );
	$final_operations = (array) ( $harness->sync_job['before_state']['integration_operations'] ?? [] );
	iarf_course_provider_assert_same( 'completed', $final_operations['calendar:delete:removed:14']['status'] ?? null, '404 Calendar delete was not journaled as completed.' );
	iarf_course_provider_assert_same( 'completed', $final_operations['zoom:delete:removed:14']['status'] ?? null, 'Zoom delete was not journaled as completed.' );
	iarf_course_provider_assert( is_array( $result ) && isset( $result['syllabus'] ), 'Removed provider reconciliation failed.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'partial contributor resync returns Calendar warning without reading or writing the full payload hash', static function ( $harness ) {
	$harness = iarf_course_provider_install();
	$harness->course_record = (object) iarf_course_provider_course();
	$harness->resync_items = [ (object) [ 'id' => 14, 'calendar_event_id' => 8103 ] ];
	$harness->course_relationships = [ 'contributors' => [], 'organisers' => [ [ 'name' => 'IARF Institute' ] ] ];
	$harness->syllabus_contributors = [ 14 => [] ];
	$harness->calendar_responses = [ [ 'status' => 503, 'data' => [ 'message' => 'Deterministic partial-sync failure.' ] ] ];
	$result = ( new IARF_Course_Service() )->resync_calendar_snapshots( 301 );
	iarf_course_provider_assert_same( [ [ 'calendar_event_id' => 8103, 'message' => 'Deterministic partial-sync failure.' ] ], $result, 'Partial contributor sync warning changed.' );
	$reads = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_results' );
	iarf_course_provider_assert_same( 1, count( $reads ), 'Partial contributor resync must read the course-scoped Calendar event list once.' );
	iarf_course_provider_assert_same( [ 'template' => 'SELECT id, calendar_event_id FROM wp_iarf_lms_syllabus WHERE course_id = %d AND calendar_event_id > 0', 'args' => [ 301 ] ], $reads[0]['args']['query'], 'Partial resync syllabus read scope changed.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ) ), 'Partial resync must issue the scoped Calendar PUT once.' );
	$put = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' )[0]['args']['request'];
	iarf_course_provider_assert_same( 'PUT', $put['method'], 'Partial contributor resync did not use PUT.' );
	iarf_course_provider_assert_same( '/iarf-cal/v1/events/8103', $put['route'], 'Partial contributor resync targeted the wrong Calendar event.' );
	iarf_course_provider_assert_same( [ 'IARF Institute' ], $put['body']['organisers'] ?? null, 'Partial contributor resync did not carry the contributor snapshot into its PUT.' );
	iarf_course_provider_assert_same( 'iarf_lms', $put['body']['source_type'] ?? null, 'Partial contributor resync lost its source identity.' );
	$options_read = array_map( static function ( $event ) { return $event['args'][0]; }, iarf_course_provider_filter_trace( $harness->trace, 'get_option' ) );
	iarf_course_provider_assert_same( [ 'iarf_cal_course_organiser_types' ], $options_read, 'Partial contributor resync read an option besides the organiser types, such as the full-payload hash.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'update_option' ), 'Partial contributor resync overwrote the full-payload hash.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'integration mapping apply succeeds and false DB result returns scoped error', static function ( $unused_harness ) {
	$mapping = [ 'syllabus' => [ '14' => [ 'id' => 14, 'calendar_event_id' => 8104, 'zoom_meeting_id' => 'zoom-14', 'zoom_join_url' => 'https://zoom.example.test/j/14', 'zoom_passcode' => 'pass-14' ] ] ];
	$success = iarf_course_provider_stage( [], static function () use ( $mapping ) {
		$result = ( new IARF_Course_Service() )->apply_publication_integration_state( 301, $mapping );
		iarf_course_provider_assert_same( true, $result, 'Provider mapping apply did not succeed.' );
		$writes = iarf_course_provider_filter_trace( iarf_course_provider_harness()->trace, 'wpdb.update' );
		iarf_course_provider_assert_same( 1, count( $writes ), 'Successful mapping apply did not write once.' );
		iarf_course_provider_assert_same( 'wp_iarf_lms_syllabus', $writes[0]['args']['table'], 'Mapping apply targeted the wrong table.' );
		iarf_course_provider_assert_same( [ 'id' => 14, 'course_id' => 301 ], $writes[0]['args']['where'], 'Mapping apply was not scoped by course and syllabus IDs.' );
		return $result;
	} );
	$failure = iarf_course_provider_stage( [ 'fail_syllabus_mapping' => true ], static function () use ( $mapping ) {
		$result = ( new IARF_Course_Service() )->apply_publication_integration_state( 301, $mapping );
		iarf_course_provider_assert_same( 'publication_integration_mapping_failed', iarf_course_provider_error_code( $result ), 'False DB result did not become a mapping error.' );
		$writes = iarf_course_provider_filter_trace( iarf_course_provider_harness()->trace, 'wpdb.update' );
		iarf_course_provider_assert_same( [ 'id' => 14, 'course_id' => 301 ], $writes[0]['args']['where'], 'Failed mapping write lost its course/syllabus scope.' );
		return $result;
	} );
	return iarf_course_provider_composite( [ 'success' => $success, 'explicit_false' => $failure ] );
} );

iarf_course_provider_case( $cases, 'journal reset and compensation marking preserve exact running lease filters', static function ( $unused_harness ) {
	$initial = [ 'integration_operations' => [
		'calendar:upsert:1' => [ 'status' => 'planned', 'compensation_attempts' => 4 ],
		'calendar:upsert:2' => [ 'status' => 'executing', 'compensation_attempts' => 0 ],
		'zoom:create:3' => [ 'status' => 'completed', 'compensation_attempts' => 2 ],
		'zoom:update:4' => [ 'status' => 'compensating', 'compensation_attempts' => 3 ],
		'calendar:upsert:5' => [ 'status' => 'failed', 'compensation_attempts' => 9 ],
	] ];
	$reset = iarf_course_provider_stage( iarf_course_provider_job_seed( $initial ), static function () {
		$result = ( new IARF_Course_Service() )->reset_publication_integration_journal( 77, 'lease-77' );
		iarf_course_provider_assert_same( true, $result, 'Journal reset did not succeed.' );
		$journal = iarf_course_provider_harness()->sync_job['before_state'];
		iarf_course_provider_assert_same( [], $journal['integration_operations'] ?? null, 'Journal reset retained stale operation entries.' );
		iarf_course_provider_assert_same( 'keep', $journal['retained'] ?? null, 'Journal reset discarded unrelated before_state data.' );
		return $journal;
	} );
	$marked = iarf_course_provider_stage( iarf_course_provider_job_seed( $initial ), static function () {
		$result = ( new IARF_Course_Service() )->mark_publication_integration_journal_compensating( 77, 'lease-77' );
		iarf_course_provider_assert_same( true, $result, 'Compensation marking did not succeed.' );
		$operations = iarf_course_provider_harness()->sync_job['before_state']['integration_operations'];
		iarf_course_provider_assert_same( [ 'planned', 'compensating', 'compensating', 'compensating', 'failed' ], array_map( static function ( $operation ) { return $operation['status']; }, array_values( $operations ) ), 'Compensation status filter changed.' );
		iarf_course_provider_assert_same( [ 4, 1, 3, 4, 9 ], array_map( static function ( $operation ) { return (int) $operation['compensation_attempts']; }, array_values( $operations ) ), 'Compensation attempt increments changed.' );
		return $operations;
	} );
	foreach ( [ $reset, $marked ] as $stage ) {
		foreach ( iarf_course_provider_filter_trace( $stage['trace'], 'wpdb.get_var' ) as $read ) {
			iarf_course_provider_assert_same( [ 'template' => "SELECT before_state FROM wp_iarf_lms_sync_jobs\n             WHERE id = %d AND lease_token = %s AND job_status = 'running'", 'args' => [ 77, 'lease-77' ] ], $read['args']['query'], 'Journal read lost the exact job/lease/running filter.' );
		}
		foreach ( iarf_course_provider_filter_trace( $stage['trace'], 'wpdb.update' ) as $write ) {
			iarf_course_provider_assert_same( [ 'id' => 77, 'lease_token' => 'lease-77', 'job_status' => 'running' ], $write['args']['where'], 'Journal mutation lost its exact lease/running filters.' );
		}
	}
	return iarf_course_provider_composite( [ 'reset' => $reset, 'marked' => $marked ] );
} );

iarf_course_provider_case( $cases, 'journal recovery resolves Zoom idempotency and Calendar source revision identities', static function ( $harness ) {
	$journal = [ 'integration_operations' => [
		'zoom:create:14' => [ 'status' => 'executing', 'idempotency_key' => 'zoom-idempotency-14', 'before' => iarf_course_provider_syllabus( [ 'id' => 14 ] ) ],
		'calendar:upsert:15' => [ 'status' => 'executing', 'source_revision' => 'calendar-source-revision-15', 'before' => iarf_course_provider_syllabus( [ 'id' => 15 ] ) ],
	] ];
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed( $journal ) );
	$harness->zoom = [ 'find' => [ 'id' => 'zoom-614', 'join_url' => 'https://zoom.example.test/j/614', 'password' => 'fixed-614' ] ];
	$harness->calendar_revision_lookups = [ 92015 ];
	$candidate = iarf_course_provider_snapshot( [ iarf_course_provider_syllabus( [ 'id' => 14 ] ), iarf_course_provider_syllabus( [ 'id' => 15 ] ) ] );
	$result = ( new IARF_Course_Service() )->publication_integration_state_from_journal( 301, $candidate, 77, 'lease-77' );
	iarf_course_provider_assert_same( 'zoom-614', $result['syllabus']['14']['zoom_meeting_id'] ?? null, 'Zoom recovery lookup ID was not reconstructed.' );
	iarf_course_provider_assert_same( 'https://zoom.example.test/j/614', $result['syllabus']['14']['zoom_join_url'] ?? null, 'Zoom recovery URL was not reconstructed.' );
	iarf_course_provider_assert_same( 'fixed-614', $result['syllabus']['14']['zoom_passcode'] ?? null, 'Zoom recovery passcode was not reconstructed.' );
	iarf_course_provider_assert_same( 92015, $result['syllabus']['15']['calendar_event_id'] ?? null, 'Calendar source-revision lookup ID was not reconstructed.' );
	$zoom_lookups = iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::find_meeting_by_idempotency_key' );
	iarf_course_provider_assert_same( [ 'zoom-idempotency-14' ], $zoom_lookups[0]['args'], 'Zoom recovery did not use the journal idempotency key.' );
	$calendar_lookups = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Repository::find_event_by_source_revision' );
	iarf_course_provider_assert_same( [ 'iarf_lms', 301, 15, 'calendar-source-revision-15' ], $calendar_lookups[0]['args'], 'Calendar recovery lookup source identity changed.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Recovery lookup performed a Calendar write.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'compensation with no journal operation returns without DB or provider calls', static function ( $harness ) {
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, [], [ 'syllabus' => [], 'integration_operations' => [] ] );
	iarf_course_provider_assert_same( true, $result, 'Empty compensation did not return true.' );
	iarf_course_provider_assert_same( [], $harness->trace, 'Empty compensation performed a DB or provider call.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'compensation stops before provider write when lease guard is lost', static function ( $harness ) {
	$harness = iarf_course_provider_install();
	$harness->live_syllabus_rows = [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005, 'publish_to_calendar' => 1 ] ) ];
	$state = [
		'syllabus' => [ '14' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005, 'publish_to_calendar' => 1 ] ) ],
		'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'executing', 'before' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 0 ] ), 'before_course' => iarf_course_provider_course() ] ],
	];
	$lost = new WP_Error( 'publication_job_lease_lost', 'Deterministic compensation lease loss.', [ 'status' => 409 ] );
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, [], $state, iarf_course_provider_guard( $harness, $lost ) );
	iarf_course_provider_assert_same( 'publication_job_lease_lost', iarf_course_provider_error_code( $result ), 'Lost compensation lease was not returned.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'wpdb.get_results' ) ), 'Compensation did not read only the affected course syllabus rows.' );
	iarf_course_provider_assert_same( 1, count( iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' ) ), 'Compensation guard was not checked before provider mutation.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' ), 'Compensation called Calendar after losing its lease.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'IARF_LMS_Zoom_Service::delete_meeting' ), 'Compensation called Zoom after losing its lease.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'compensation fails closed without local writes when Calendar restore is not reconfirmed', static function ( $unused_harness ) {
	$snapshot = [
		'course' => iarf_course_provider_course(),
		'syllabus' => [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005, 'publish_to_calendar' => 1 ] ) ],
	];
	$state = [
		'syllabus' => [ '14' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 9005, 'publish_to_calendar' => 1 ] ) ],
		'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'completed', 'provider_id' => 9005, 'before' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005 ] ) ] ],
	];
	$harness = iarf_course_provider_install();
	$harness->live_syllabus_rows = [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 9005, 'publish_to_calendar' => 1 ] ) ];
	$harness->calendar_responses = [
		[ 'status' => 404, 'data' => [ 'message' => 'Candidate event already absent.' ] ],
		[ 'status' => 503, 'data' => [ 'message' => 'Deterministic restore failure.' ] ],
		[ 'status' => 503, 'data' => [ 'message' => 'Deterministic restore fallback failure.' ] ],
	];
	$harness->calendar_revision_lookups = [ 0 ];
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, $snapshot, $state, iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 'publication_integration_compensation_failed', iarf_course_provider_error_code( $result ), 'Calendar restore failure was not returned by the compensation result.' );
	iarf_course_provider_assert_same( 'Could not restore Calendar event for syllabus item 14.', $result instanceof WP_Error ? $result->get_error_message() : '', 'Fail-closed compensation did not identify the unrestorable syllabus item.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_error_data( $result ), 'Fail-closed compensation reported accumulated errors instead of returning the restore failure directly.' );
	$provider_calls = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' );
	iarf_course_provider_assert_same( [ 'DELETE', 'PUT', 'POST' ], array_map( static function ( $event ) { return $event['args']['request']['method']; }, $provider_calls ), 'Compensation did not delete the candidate event then attempt snapshot PUT and fallback POST.' );
	iarf_course_provider_assert_same( [ '/iarf-cal/v1/events/9005', '/iarf-cal/v1/events/7005', '/iarf-cal/v1/events' ], array_map( static function ( $event ) { return $event['args']['request']['route']; }, $provider_calls ), 'Compensation targeted unexpected Calendar event routes.' );
	$guards = iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' );
	iarf_course_provider_assert_same( 3, count( $guards ), 'Candidate delete, restore PUT, and restore POST must each be guarded before the fail-closed return.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' ), 'Compensation persisted a local mapping after a failed Calendar restore.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'wpdb.query' ), 'Compensation persisted an immutable revision payload after a failed Calendar restore.' );
	iarf_course_provider_assert_same( [], iarf_course_provider_filter_trace( $harness->trace, 'update_option' ), 'Compensation persisted a Calendar payload hash after a failed Calendar restore.' );
	foreach ( $provider_calls as $write ) {
		$write_pos = array_search( $write, $harness->trace, true );
		iarf_course_provider_assert( is_int( $write_pos ) && $write_pos > 0 && 'publication_lease_guard' === $harness->trace[$write_pos - 1]['method'], 'A compensation provider write was not immediately preceded by its lease guard.' );
	}
	return $result;
} );

iarf_course_provider_case( $cases, 'compensation guards Calendar restore and local writes when the restore is reconfirmed', static function ( $unused_harness ) {
	$snapshot = [
		'course' => iarf_course_provider_course(),
		'syllabus' => [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005, 'publish_to_calendar' => 1 ] ) ],
	];
	$state = [
		'syllabus' => [ '14' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 9005, 'publish_to_calendar' => 1 ] ) ],
		'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'completed', 'provider_id' => 9005, 'before' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 7005 ] ) ] ],
	];
	$harness = iarf_course_provider_install();
	$harness->live_syllabus_rows = [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 9005, 'publish_to_calendar' => 1 ] ) ];
	$harness->calendar_responses = [
		[ 'status' => 404, 'data' => [ 'message' => 'Candidate event already absent.' ] ],
		[ 'status' => 200, 'data' => [ 'id' => 7005 ] ],
	];
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, $snapshot, $state, iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( true, $result, 'Reconfirmed Calendar restore did not complete compensation.' );
	$provider_calls = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' );
	iarf_course_provider_assert_same( [ 'DELETE', 'PUT' ], array_map( static function ( $event ) { return $event['args']['request']['method']; }, $provider_calls ), 'Compensation did not delete the candidate event then restore the snapshot PUT.' );
	iarf_course_provider_assert_same( [ '/iarf-cal/v1/events/9005', '/iarf-cal/v1/events/7005' ], array_map( static function ( $event ) { return $event['args']['request']['route']; }, $provider_calls ), 'Compensation targeted unexpected Calendar event routes.' );
	$mapping = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' );
	iarf_course_provider_assert_same( 1, count( $mapping ), 'Compensation did not persist exactly one restored local mapping.' );
	iarf_course_provider_assert_same( 'wp_iarf_lms_syllabus', $mapping[0]['args']['table'], 'Compensation mapping used the wrong table.' );
	iarf_course_provider_assert_same( [ 'id' => 14, 'course_id' => 301 ], $mapping[0]['args']['where'], 'Compensation mapping was not scoped by course and syllabus IDs.' );
	$revision_writes = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.query' );
	iarf_course_provider_assert_same( 1, count( $revision_writes ), 'Compensation did not persist the compensated immutable revision payload.' );
	iarf_course_provider_assert_same( 15, $revision_writes[0]['args']['query']['args'][2], 'Compensated revision payload was not written to the baseline revision.' );
	iarf_course_provider_assert_same( 301, $revision_writes[0]['args']['query']['args'][3], 'Compensated revision payload lost its course scope.' );
	$guards = iarf_course_provider_filter_trace( $harness->trace, 'publication_lease_guard' );
	iarf_course_provider_assert_same( 4, count( $guards ), 'Candidate delete, restore write, mapping, and revision payload must each be guarded.' );
	$guarded_writes = [ $provider_calls[0], $provider_calls[1], $mapping[0], $revision_writes[0] ];
	foreach ( $guarded_writes as $write ) {
		$write_pos = array_search( $write, $harness->trace, true );
		iarf_course_provider_assert( is_int( $write_pos ) && $write_pos > 0 && 'publication_lease_guard' === $harness->trace[$write_pos - 1]['method'], 'A compensation provider or local write was not immediately preceded by its lease guard.' );
	}
	return $result;
} );

iarf_course_provider_case( $cases, 'failed first publication removes its candidate Calendar event without creating another', static function ( $unused_harness ) {
	$candidate_row = iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] );
	$state = [
		'syllabus' => [ '14' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 9005, 'publish_to_calendar' => 1 ] ) ],
		'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'compensating', 'provider_id' => 9005, 'mutation' => 'create', 'before' => $candidate_row, 'before_course' => iarf_course_provider_course() ] ],
	];
	$harness = iarf_course_provider_install();
	$harness->live_syllabus_rows = [ $candidate_row ];
	$harness->calendar_responses = [ [ 'status' => 200, 'data' => [ 'deleted' => true ] ] ];
	// No published snapshot: compensation falls back to the journal, whose "before" row is the candidate.
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, null, $state, iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( true, $result, 'First-publication compensation did not complete.' );
	$provider_calls = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' );
	iarf_course_provider_assert_same( [ 'DELETE' ], array_map( static function ( $event ) { return $event['args']['request']['method']; }, $provider_calls ), 'First-publication compensation created or updated a Calendar event instead of only removing the candidate event.' );
	iarf_course_provider_assert_same( [ '/iarf-cal/v1/events/9005' ], array_map( static function ( $event ) { return $event['args']['request']['route']; }, $provider_calls ), 'First-publication compensation targeted the wrong Calendar event.' );
	$mapping = iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' );
	iarf_course_provider_assert_same( 1, count( $mapping ), 'First-publication compensation did not reset the local mapping once.' );
	iarf_course_provider_assert_same( 0, $mapping[0]['args']['data']['calendar_event_id'] ?? null, 'First-publication compensation kept a pointer to the removed event.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'compensation does not create an event the published state never had', static function ( $unused_harness ) {
	$published_row = iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] );
	$snapshot = [ 'course' => iarf_course_provider_course(), 'syllabus' => [ $published_row ] ];
	$state = [
		'syllabus' => [ '14' => iarf_course_provider_syllabus( [ 'calendar_event_id' => 9006, 'publish_to_calendar' => 1 ] ) ],
		'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'completed', 'provider_id' => 9006, 'before' => $published_row ] ],
	];
	$harness = iarf_course_provider_install();
	$harness->live_syllabus_rows = [ iarf_course_provider_syllabus( [ 'calendar_event_id' => 9006, 'publish_to_calendar' => 1 ] ) ];
	$harness->calendar_responses = [ [ 'status' => 404, 'data' => [ 'message' => 'Candidate event already absent.' ] ] ];
	$result = ( new IARF_Course_Service() )->compensate_publication_integrations( 301, $snapshot, $state, iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( true, $result, 'Compensation without a published event did not complete.' );
	$provider_calls = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' );
	iarf_course_provider_assert_same( [ 'DELETE' ], array_map( static function ( $event ) { return $event['args']['request']['method']; }, $provider_calls ), 'Compensation created a Calendar event the published state never had.' );
	return $result;
} );

iarf_course_provider_case( $cases, 'failed first publication journal round trip leaves no Calendar event', static function ( $harness ) {
	$harness = iarf_course_provider_install( iarf_course_provider_job_seed() );
	$harness->calendar_revision_lookups = [ 0, 0 ];
	$harness->calendar_responses = [ [ 'status' => 201, 'data' => [ 'id' => 8103 ] ], [ 'status' => 200, 'data' => [ 'deleted' => true ] ] ];
	$candidate_row = iarf_course_provider_syllabus( [ 'publish_to_calendar' => 1 ] );
	$harness->live_syllabus_rows = [ $candidate_row ];
	$candidate = iarf_course_provider_snapshot( [ $candidate_row ] );
	$service = new IARF_Course_Service();
	// A never-published course has no published snapshot on either side of the saga.
	$reconciled = $service->reconcile_publication_integrations( 301, null, $candidate, 77, 'lease-77', iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( 8103, $reconciled['syllabus']['14']['calendar_event_id'] ?? null, 'The candidate event was not created.' );
	iarf_course_provider_assert_same( true, $service->mark_publication_integration_journal_compensating( 77, 'lease-77' ), 'The journal was not marked compensating.' );
	$state = $service->publication_integration_state_from_journal( 301, $candidate, 77, 'lease-77' );
	iarf_course_provider_assert_same( 8103, $state['syllabus']['14']['calendar_event_id'] ?? null, 'Journal recovery lost the candidate event.' );
	$result = $service->compensate_publication_integrations( 301, null, $state, iarf_course_provider_guard( $harness ) );
	iarf_course_provider_assert_same( true, $result, 'First-publication compensation did not complete.' );
	$provider_calls = iarf_course_provider_filter_trace( $harness->trace, 'IARF_Events_Service::dispatch_request' );
	iarf_course_provider_assert_same( [ 'POST', 'DELETE' ], array_map( static function ( $event ) { return $event['args']['request']['method']; }, $provider_calls ), 'A failed first publication did not end with its only event removed.' );
	iarf_course_provider_assert_same( '/iarf-cal/v1/events/8103', $provider_calls[1]['args']['request']['route'] ?? null, 'Compensation removed the wrong Calendar event.' );
	$mapping = array_values( array_filter( iarf_course_provider_filter_trace( $harness->trace, 'wpdb.update' ), static function ( $event ) { return 'wp_iarf_lms_syllabus' === ( $event['args']['table'] ?? '' ); } ) );
	iarf_course_provider_assert_same( 0, $mapping[0]['args']['data']['calendar_event_id'] ?? null, 'Compensation left a pointer to the removed event.' );
	return $result;
} );

iarf_course_provider_assert_same( 33, count( $cases ), 'The fixed characterization case count changed.' );
$receipt_path = getenv( 'IARF_PROVIDER_RECEIPT' );
if ( false !== $receipt_path && '' !== $receipt_path ) {
	$encoded = wp_json_encode( [ 'cases' => $cases ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( ! is_string( $encoded ) || false === file_put_contents( $receipt_path, $encoded . "\n" ) ) {
		fwrite( STDERR, "Could not write IARF_PROVIDER_RECEIPT.\n" );
		exit( 2 );
	}
}

echo 'LMS course provider behavior tests passed (' . count( $cases ) . " cases).\n";
