<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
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

class WP_REST_Response {
    private $data;
    private int $status;

    public function __construct( $data, $status = 200 ) {
        $this->data = $data;
        $this->status = (int) $status;
    }

    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
}

final class Syllabus_Controller_Request implements ArrayAccess {
    private array $route;
    private array $json;

    public function __construct( int $course_id, array $json = [], array $route = [] ) {
        $this->route = array_merge( [ 'id' => $course_id ], $route );
        $this->json = $json;
    }

    public function get_json_params() { return $this->json; }

    public function get_param( $key ) {
        if ( array_key_exists( $key, $this->json ) ) return $this->json[$key];
        return $this->route[$key] ?? null;
    }

    public function offsetExists( $offset ): bool { return array_key_exists( $offset, $this->route ); }
    public function offsetGet( $offset ): mixed { return $this->route[$offset] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->route[$offset] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->route[$offset] ); }
}

final class Syllabus_Controller_Case_State {
    public string $name = '';
    public int $actor_id = 7;
    public bool $admin = true;
    public bool $manage = true;
    public bool $migration_pending = false;
    public bool $missing_course = false;
    public bool $localization_error = false;
    public bool $write_error = false;
    public array $warnings = [];
    public int $snapshot_error_on_read = 0;
    public int $snapshot_read_count = 0;
    public int $course_record_read_count = 0;
    public int $course_revision = 8;
    public int $later_course_revision_on_read = 0;
    public array $snapshot = [];
    public array $initial_snapshot = [];
    public array $trace = [];
    public array $option_reads = [];
    public array $access_checks = [];
    public array $localization_checks = [];
    public array $writes = [];
    public array $metric_events = [];
    public array $captured_warnings = [];
    public array $checks = [];
    public bool $simulated = true;

    public function event( array $event ): void {
        $this->trace[] = $event;
    }

    public function expect( string $name, bool $passed, $actual = null ): void {
        $check = [ 'name' => $name, 'passed' => $passed ];
        if ( null !== $actual ) $check['actual'] = normalize_value( $actual );
        $this->checks[] = $check;
    }
}

function syllabus_case_state(): Syllabus_Controller_Case_State {
    if ( ! isset( $GLOBALS['syllabus_controller_case'] ) || ! $GLOBALS['syllabus_controller_case'] instanceof Syllabus_Controller_Case_State ) {
        throw new LogicException( 'No active syllabus controller case.' );
    }
    return $GLOBALS['syllabus_controller_case'];
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

function wp_json_encode( $value, $flags = 0 ) {
    return json_encode( $value, (int) $flags );
}

function rest_ensure_response( $value ) {
    if ( $value instanceof WP_Error || $value instanceof WP_REST_Response ) return $value;
    return new WP_REST_Response( $value );
}

function get_current_user_id(): int {
    return syllabus_case_state()->actor_id;
}

function current_user_can( $capability ): bool {
    if ( 'manage_options' !== $capability ) throw new UnexpectedValueException( 'Unknown capability stub call: ' . (string) $capability );
    return syllabus_case_state()->admin;
}

function get_option( $option, $default = false ) {
    $state = syllabus_case_state();
    if ( 'iarf_lms_localization_migration_pending' === $option ) {
        $value = $state->migration_pending ? '1' : '0';
    } elseif ( 'iarf_lms_db_version' === $option ) {
        $value = '1.11.1';
    } else {
        throw new UnexpectedValueException( 'Unknown option stub call: ' . (string) $option );
    }
    $read = [ 'event' => 'get_option', 'option' => (string) $option, 'default' => $default, 'value' => $value ];
    $state->option_reads[] = $read;
    $state->event( $read );
    return $value;
}

function rest_url( $path = '' ): string {
    return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) );
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function normalize_value( $value ) {
    if ( $value instanceof WP_Error ) {
        return [
            'type' => 'WP_Error',
            'code' => $value->get_error_code(),
            'message' => $value->get_error_message(),
            'data' => normalize_value( $value->get_error_data() ),
        ];
    }
    if ( $value instanceof WP_REST_Response ) {
        return [
            'type' => 'WP_REST_Response',
            'status' => $value->get_status(),
            'data' => normalize_value( $value->get_data() ),
        ];
    }
    if ( is_array( $value ) ) {
        $normalized = [];
        foreach ( $value as $key => $entry ) $normalized[$key] = normalize_value( $entry );
        return $normalized;
    }
    if ( is_object( $value ) ) return normalize_value( get_object_vars( $value ) );
    return $value;
}

function response_data( $result ) {
    return $result instanceof WP_REST_Response ? $result->get_data() : null;
}

function response_error_code( $result ): ?string {
    return $result instanceof WP_Error ? $result->get_error_code() : null;
}

function response_error_status( $result ) {
    return $result instanceof WP_Error ? ( $result->get_error_data()['status'] ?? null ) : null;
}

function request_for( array $json = [], array $route = [] ): Syllabus_Controller_Request {
    return new Syllabus_Controller_Request( 55, $json, $route );
}

function create_controller_for_case(): IARF_LMS_Syllabus_Controller {
    return new IARF_LMS_Syllabus_Controller(
        new IARF_Course_Service(),
        new IARF_LMS_Localization_Service(),
        static function() { return true; },
        static function() { return new WP_Error( 'migration_pending', 'Migration pending.', [ 'status' => 503 ] ); },
        static function( $course_id ) { return 55 === (int) $course_id; }
    );
}

function new_case_state( string $name, array $options = [] ): Syllabus_Controller_Case_State {
    $state = new Syllabus_Controller_Case_State();
    $state->name = $name;
    foreach ( $options as $property => $value ) $state->{$property} = $value;
    $state->initial_snapshot = initial_syllabus_snapshot();
    $state->snapshot = $state->initial_snapshot;
    $GLOBALS['syllabus_controller_case'] = $state;
    return $state;
}

function initial_syllabus_snapshot(): array {
	$items                = array(
		array(
			'id'                  => 10,
			'course_id'           => 55,
			'parent_id'           => 0,
			'title'               => 'Alpha',
			'description'         => 'Old',
			'start_date'          => '2026-09-01 16:00:00',
			'duration_minutes'    => 60,
			'publish_to_calendar' => 0,
			'library_sync_mode'   => 'owned',
		),
	);
	$course_materials     = array(
		array(
			'id'                => 300,
			'course_id'         => 55,
			'syllabus_id'       => 0,
			'library_item_id'   => 0,
			'library_sync_mode' => 'owned',
			'url'               => 'https://example.org/global',
		),
	);
	$revision_attachments = array(
		$course_materials[0],
		array(
			'id'                => 301,
			'course_id'         => 55,
			'syllabus_id'       => 10,
			'library_item_id'   => 201,
			'library_sync_mode' => 'owned',
			'sort_order'        => 0,
			'url'               => '',
			'title'             => 'Session reading',
		),
	);
	return array(
		'items'                => $items,
		'course_materials'     => $course_materials,
		'revision_attachments' => $revision_attachments,
	);
}

function replacement_payload( string $title = 'Renamed', array $extra = [] ): array {
    $snapshot = initial_syllabus_snapshot();
    $writable = IARF_LMS_Syllabus_Contract::writable_snapshot( $snapshot['items'], $snapshot['revision_attachments'] );
    $writable['items'][0]['title'] = $title;
    $payload = [
        'items' => $writable['items'],
        'course_materials' => $writable['course_materials'],
        'expected_revision' => 8,
    ];
    return array_merge( $payload, $extra );
}

function single_patch_payload( array $changes = [ 'title' => 'Renamed' ], array $extra = [] ): array {
    return array_merge( [ 'expected_revision' => 8, 'changes' => $changes ], $extra );
}

function bulk_patch_payload( array $changes = [ 'title' => 'Renamed' ], array $extra = [] ): array {
    return array_merge( [ 'expected_revision' => 8, 'patches' => [ [ 'id' => 10, 'changes' => $changes ] ] ], $extra );
}

function snapshot_title( Syllabus_Controller_Case_State $state ): ?string {
    return $state->snapshot['items'][0]['title'] ?? null;
}

/** Give a case a second top-level session so order has something to change. */
function add_reorder_session( Syllabus_Controller_Case_State $state ): void {
    $state->snapshot['items'][] = array(
        'id'                  => 11,
        'course_id'           => 55,
        'parent_id'           => 0,
        'title'               => 'Beta',
        'description'         => '',
        'start_date'          => null,
        'duration_minutes'    => 60,
        'publish_to_calendar' => 0,
        'library_sync_mode'   => 'owned',
        'sort_order'          => 1,
    );
    $state->initial_snapshot = $state->snapshot;
}

function event_names( Syllabus_Controller_Case_State $state ): array {
    return array_values( array_map( static function( $event ) { return $event['event'] ?? ''; }, $state->trace ) );
}

function trace_has_order( Syllabus_Controller_Case_State $state, array $ordered_events ): bool {
    $events = event_names( $state );
    $position = -1;
    foreach ( $ordered_events as $expected ) {
        $found = false;
        for ( $index = $position + 1, $length = count( $events ); $index < $length; $index++ ) {
            if ( $events[$index] === $expected ) {
                $position = $index;
                $found = true;
                break;
            }
        }
        if ( ! $found ) return false;
    }
    return true;
}

function unchanged_simulated_state( Syllabus_Controller_Case_State $state ): bool {
    return $state->course_revision === 8
        && $state->snapshot === $state->initial_snapshot
        && $state->simulated === true;
}

function add_warning_failures( Syllabus_Controller_Case_State $state ): void {
    foreach ( $state->captured_warnings as $warning ) {
        $state->expect( 'no PHP warning or notice', false, $warning );
    }
}

function run_case( string $name, array $options, callable $invoke, callable $assert ): void {
    $state = new_case_state( $name, $options );
    $result = null;
    $exception = null;
    try {
        $controller = new IARF_LMS_API_Controller();
        $result = $invoke( $controller, $state );
        $assert( $result, $state );
    } catch ( Throwable $error ) {
        $exception = [ 'class' => get_class( $error ), 'message' => $error->getMessage() ];
        $state->expect( 'invocation and assertions complete without unknown stub calls or exceptions', false, $exception );
    }
    add_warning_failures( $state );
    $GLOBALS['syllabus_controller_report_cases'][] = [
        'name' => $name,
        'checks' => $state->checks,
        'result' => normalize_value( $result ),
        'trace' => normalize_value( $state->trace ),
        'state' => [
            'simulated' => $state->simulated,
            'actor_id' => $state->actor_id,
            'admin' => $state->admin,
            'manage' => $state->manage,
            'migration_pending' => $state->migration_pending,
            'course_revision' => $state->course_revision,
            'snapshot' => normalize_value( $state->snapshot ),
            'snapshot_reads' => $state->snapshot_read_count,
            'course_record_reads' => $state->course_record_read_count,
            'option_reads' => normalize_value( $state->option_reads ),
            'access_checks' => normalize_value( $state->access_checks ),
            'localization_checks' => normalize_value( $state->localization_checks ),
            'writes' => normalize_value( $state->writes ),
            'metrics' => normalize_value( $state->metric_events ),
            'warnings' => normalize_value( $state->captured_warnings ),
        ],
    ];
}

function expect_result_error( Syllabus_Controller_Case_State $state, $result, string $code, $status ): void {
    $state->expect( 'returns WP_Error code ' . $code, $result instanceof WP_Error && $result->get_error_code() === $code, $result instanceof WP_Error ? normalize_value( $result ) : normalize_value( $result ) );
    $state->expect( 'error carries expected HTTP status', $result instanceof WP_Error && response_error_status( $result ) === $status, response_error_status( $result ) );
}

function expect_rest_result( Syllabus_Controller_Case_State $state, $result, string $mode ): void {
    $state->expect( 'returns a REST response with status 200', $result instanceof WP_REST_Response && $result->get_status() === 200, normalize_value( $result ) );
    $data = response_data( $result );
    $state->expect( 'response mode is ' . $mode, is_array( $data ) && ( $data['mode'] ?? null ) === $mode, is_array( $data ) ? ( $data['mode'] ?? null ) : null );
}

class IARF_Course_Service {
    public function __construct() {
        syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] );
    }

    public function get_syllabus_write_snapshot( $course_id ) {
        $state = syllabus_case_state();
        $read = ++$state->snapshot_read_count;
        $state->event( [ 'event' => 'get_syllabus_write_snapshot', 'course_id' => (int) $course_id, 'read' => $read ] );
        if ( $read === $state->snapshot_error_on_read ) return new WP_Error( 'fixture_snapshot_error', 'Configured simulated snapshot failure.', [ 'status' => 500 ] );
        return $state->snapshot;
    }

    public function get_course_record( $course_id ) {
        $state = syllabus_case_state();
        $state->course_record_read_count++;
        if ( $state->missing_course ) {
            $record = null;
        } else {
            $revision = $state->course_record_read_count > 1 && $state->later_course_revision_on_read > 0
                ? $state->later_course_revision_on_read
                : $state->course_revision;
            $record = (object) [ 'id' => (int) $course_id, 'content_revision' => $revision ];
        }
        $state->event( [
            'event' => 'get_course_record',
            'course_id' => (int) $course_id,
            'read' => $state->course_record_read_count,
            'result' => $record ? [ 'id' => $record->id, 'content_revision' => $record->content_revision ] : null,
        ] );
        return $record;
    }

    public function update_syllabus( $course_id, $items, $materials, $expected_revision = null, &$created_ids = null, &$applied_content_revision = null ) {
        $state = syllabus_case_state();
        $created_ids = [];
        $applied_content_revision = null;
        $arguments = [
            'course_id' => (int) $course_id,
            'items' => $items,
            'course_materials' => $materials,
            'expected_revision' => $expected_revision,
        ];
        $state->writes[] = $arguments;
        $state->event( [ 'event' => 'update_syllabus', 'arguments' => $arguments ] );
        if ( $state->write_error ) return new WP_Error( 'fixture_write_error', 'Configured simulated write failure.', [ 'status' => 500 ] );

        $state->course_revision = 9;
        $applied_content_revision = 9;
        foreach ( $items as $item ) {
            $id = (int) ( $item['id'] ?? 0 );
            if ( 0 === $id ) {
                $id = 100;
                $created_ids[] = [ 'id' => $id, 'parent_id' => 0 ];
                $state->snapshot['items'][] = [ 'id' => $id, 'course_id' => (int) $course_id, 'parent_id' => 0, 'title' => $item['title'], 'library_sync_mode' => 'owned' ];
                foreach ( (array) ( $item['occurrences'] ?? [] ) as $index => $occurrence ) {
                    $child_id = 101 + $index;
                    $created_ids[] = [ 'id' => $child_id, 'parent_id' => $id ];
                    $state->snapshot['items'][] = [ 'id' => $child_id, 'course_id' => (int) $course_id, 'parent_id' => $id, 'title' => $occurrence['title'], 'library_sync_mode' => 'owned' ];
                }
                continue;
            }
            foreach ( $state->snapshot['items'] as &$current ) {
                if ( (int) ( $current['id'] ?? 0 ) === $id ) $current['title'] = (string) ( $item['title'] ?? '' );
            }
            unset( $current );
        }
        $state->snapshot['course_materials'] = $state->initial_snapshot['course_materials'];
        $state->snapshot['revision_attachments'] = $state->initial_snapshot['revision_attachments'];
        return true;
    }

    public function get_syllabus_warnings() {
        $state = syllabus_case_state();
        $state->event( [ 'event' => 'get_syllabus_warnings', 'warnings' => $state->warnings ] );
        return $state->warnings;
    }

    public function __call( $name, $arguments ) {
        throw new UnexpectedValueException( 'Unknown IARF_Course_Service stub call: ' . $name );
    }
}

class IARF_LMS_Enrollment_Service {
    public function __construct() { syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] ); }
    public function __call( $name, $arguments ) { throw new UnexpectedValueException( 'Unknown IARF_LMS_Enrollment_Service stub call: ' . $name ); }
}

class IARF_LMS_Zoom_Service {
    public function __construct() { syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] ); }
    public function __call( $name, $arguments ) { throw new UnexpectedValueException( 'Unknown IARF_LMS_Zoom_Service stub call: ' . $name ); }
}

class IARF_LMS_Library_Sync_Service {
    public function __construct() { syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] ); }
    public function __call( $name, $arguments ) { throw new UnexpectedValueException( 'Unknown IARF_LMS_Library_Sync_Service stub call: ' . $name ); }
}

class IARF_LMS_Contributor_Service {
    public function __construct() { syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] ); }
    public static function public_roles(): array {
        return [ 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor' ];
    }
    public static function __callStatic( $name, $arguments ) { throw new UnexpectedValueException( 'Unknown IARF_LMS_Contributor_Service static stub call: ' . $name ); }
    public function __call( $name, $arguments ) { throw new UnexpectedValueException( 'Unknown IARF_LMS_Contributor_Service stub call: ' . $name ); }
}

class IARF_LMS_Localization_Service {
    public function __construct() { syllabus_case_state()->event( [ 'event' => 'construct_service', 'class' => static::class ] ); }

    public function assert_expected_revision( $course_id, $expected_revision = null ) {
        $state = syllabus_case_state();
        $result = $state->localization_error
            ? new WP_Error( 'fixture_revision_conflict', 'Configured simulated course revision conflict.', [ 'status' => 409 ] )
            : true;
        $call = [
            'course_id' => (int) $course_id,
            'expected_revision' => $expected_revision,
            'result' => $result instanceof WP_Error ? [ 'error' => $result->get_error_code(), 'status' => response_error_status( $result ) ] : $result,
        ];
        $state->localization_checks[] = $call;
        $state->event( [ 'event' => 'assert_expected_revision' ] + $call );
        return $result;
    }

    public function __call( $name, $arguments ) {
        throw new UnexpectedValueException( 'Unknown IARF_LMS_Localization_Service stub call: ' . $name );
    }
}

class IARF_LMS_Access_Policy {
    public static function can_manage( $subject, $actor_id ): bool {
        $state = syllabus_case_state();
        $serialized_subject = is_object( $subject ) ? get_object_vars( $subject ) : $subject;
        $check = [ 'subject' => normalize_value( $serialized_subject ), 'actor_id' => (int) $actor_id, 'result' => $state->manage ];
        $state->access_checks[] = $check;
        $state->event( [ 'event' => 'access_policy_can_manage' ] + $check );
        return $state->manage;
    }

    public static function __callStatic( $name, $arguments ) {
        throw new UnexpectedValueException( 'Unknown IARF_LMS_Access_Policy static stub call: ' . $name );
    }
}

class IARF_LMS_Metrics_Service {
    public static function elapsed_ms( $started_at ): int { return 17; }

    public static function record( $event, $milliseconds, $course_id, $metadata = [] ): void {
        $metric = [ 'event' => (string) $event, 'ms' => (int) $milliseconds, 'course_id' => (int) $course_id ];
        syllabus_case_state()->metric_events[] = $metric;
        syllabus_case_state()->event( $metric );
    }

    public static function __callStatic( $name, $arguments ) {
        throw new UnexpectedValueException( 'Unknown IARF_LMS_Metrics_Service static stub call: ' . $name );
    }
}

final class IARF_LMS_Draft_Status {
    public static function for_course( $course_id ) {
        $state = syllabus_case_state();
        $state->event( [ 'event' => 'draft_status', 'course_id' => (int) $course_id ] );
        return draft_status_fixture();
    }
}

function draft_status_fixture(): array {
    return [
        'state' => 'draft_ahead',
        'draft_content_revision' => 8,
        'live_content_revision' => 7,
        'live_revision_id' => 77,
        'publishing_revision_id' => 0,
        'message' => 'Saved to the working draft (content revision 8). Visitors still see content revision 7 until a publication request succeeds.',
    ];
}

function current_syllabus_revision( ?Syllabus_Controller_Case_State $state = null ): string {
    $state = $state ?? syllabus_case_state();
    return IARF_LMS_Syllabus_Contract::revision( $state->initial_snapshot['items'], $state->initial_snapshot['revision_attachments'] );
}

function expected_replacement_write( array $payload, Syllabus_Controller_Case_State $state ): array {
    $normalized = IARF_LMS_Syllabus_Contract::validate_replacement( $payload, $state->initial_snapshot['items'], $state->initial_snapshot['revision_attachments'] );
    return [
        'course_id' => 55,
        'items' => $normalized['items'],
        'course_materials' => $normalized['course_materials'],
        'expected_revision' => $normalized['expected_revision'] ?: null,
    ];
}

function expected_patch_write( array $payload, int $route_item_id, Syllabus_Controller_Case_State $state ): array {
    $normalized = IARF_LMS_Syllabus_Contract::build_patch_replacement(
        $payload,
        $state->initial_snapshot['items'],
        $state->initial_snapshot['revision_attachments'],
        $route_item_id
    );
    return [
        'course_id' => 55,
        'items' => $normalized['items'],
        'course_materials' => $normalized['course_materials'],
        'expected_revision' => $normalized['expected_revision'],
    ];
}

function expect_no_write( Syllabus_Controller_Case_State $state ): void {
    $state->expect( 'no syllabus write occurred', count( $state->writes ) === 0, $state->writes );
}

function expect_migration_reads( Syllabus_Controller_Case_State $state ): void {
    $actual = array_column( $state->option_reads, 'option' );
    $expected = [ 'iarf_lms_localization_migration_pending' ];
    if ( ! $state->migration_pending ) $expected[] = 'iarf_lms_db_version';
    $state->expect( 'migration gate reads the pending flag and reads database version only when needed', $actual === $expected, $actual );
}

function register_cases(): void {
    $schema = IARF_LMS_Syllabus_Contract::schema_document();

	run_case(
		'edit refuses null stored ownership',
		array(),
		static function ( $controller, $state ) {
			$state->snapshot['items'][0]['library_sync_mode'] = null;
			$state->initial_snapshot                          = $state->snapshot;
			return $controller->get_syllabus_edit( request_for() );
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'library_sync_mode_unavailable', 503 );
			$state->expect( 'ownership refusal stops before course read', 1 === $state->snapshot_read_count && 0 === $state->course_record_read_count );
			$state->expect( 'ownership refusal preserves simulated state', unchanged_simulated_state( $state ) );
			expect_no_write( $state );
		}
	);

	run_case(
		'replacement preview refuses deleting an item with absent ownership',
		array(),
		static function ( $controller, $state ) {
			$payload          = replacement_payload();
			$payload['items'] = array();
			unset( $state->snapshot['items'][0]['library_sync_mode'] );
			$state->initial_snapshot = $state->snapshot;
			return $controller->preview_syllabus( request_for( $payload ) );
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'library_sync_mode_unavailable', 503 );
			$state->expect( 'preview refusal precedes revision checks', 0 === $state->course_record_read_count && 0 === count( $state->localization_checks ) );
			$state->expect( 'preview refusal preserves simulated state', unchanged_simulated_state( $state ) && array() === $state->metric_events );
			expect_no_write( $state );
		}
	);

	run_case(
		'patch refuses an unchanged material with empty ownership',
		array(),
		static function ( $controller, $state ) {
			$payload = single_patch_payload( array( 'title' => 'Renamed' ) );
			$state->snapshot['revision_attachments'][0]['library_sync_mode'] = '';
			$state->snapshot['course_materials'][0]['library_sync_mode']     = '';
			$state->initial_snapshot = $state->snapshot;
			return $controller->patch_syllabus_item( request_for( $payload, array( 'syllabus_id' => 10 ) ) );
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'library_sync_mode_unavailable', 503 );
			$state->expect( 'patch refusal precedes revision checks', 0 === $state->course_record_read_count && 0 === count( $state->localization_checks ) );
			$state->expect( 'patch refusal preserves simulated state', unchanged_simulated_state( $state ) && array() === $state->metric_events );
			expect_no_write( $state );
		}
	);

    run_case( 'schema returns Contract schema', [], static function( $controller ) {
        return $controller->get_syllabus_schema( request_for() );
    }, static function( $result, $state ) use ( $schema ) {
        $state->expect( 'schema returns REST response status 200', $result instanceof WP_REST_Response && $result->get_status() === 200, normalize_value( $result ) );
        $state->expect( 'schema data equals current Contract schema', response_data( $result ) === $schema, response_data( $result ) );
        $state->expect( 'schema read does not touch course or migration state', $state->snapshot_read_count === 0 && $state->course_record_read_count === 0 && count( $state->option_reads ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'edit plain returns writable snapshot revision and canonical routes', [], static function( $controller ) {
        return $controller->get_syllabus_edit( request_for() );
    }, static function( $result, $state ) {
        $data = response_data( $result );
        $expected = IARF_LMS_Syllabus_Contract::writable_snapshot( $state->initial_snapshot['items'], $state->initial_snapshot['revision_attachments'] );
        $state->expect( 'edit read returns REST response status 200', $result instanceof WP_REST_Response && $result->get_status() === 200, normalize_value( $result ) );
        $state->expect( 'edit response contains writable item and course-material snapshots', is_array( $data ) && $data['items'] === $expected['items'] && $data['course_materials'] === $expected['course_materials'], $data );
        $state->expect( 'edit response identifies course 55, edit context, and revision 8', is_array( $data ) && $data['course_id'] === 55 && $data['context'] === 'edit' && $data['content_revision'] === 8, $data );
        $state->expect( 'edit response contains Contract revision token', is_array( $data ) && $data['syllabus_revision'] === current_syllabus_revision( $state ), $data['syllabus_revision'] ?? null );
        $state->expect( 'edit response contains canonical schema and patch route URLs', is_array( $data )
            && $data['schema_url'] === 'https://example.test/wp-json/iarf-lms/v1/courses/55/syllabus/schema'
            && $data['patch_routes'] === [
                'single' => 'https://example.test/wp-json/iarf-lms/v1/courses/55/syllabus/items/{syllabus_id}',
                'bulk' => 'https://example.test/wp-json/iarf-lms/v1/courses/55/syllabus/items',
                'reorder' => 'https://example.test/wp-json/iarf-lms/v1/courses/55/syllabus/order',
            ], $data );
        $state->expect( 'edit response carries the draft status fixture', is_array( $data ) && ( $data['draft_status'] ?? null ) === draft_status_fixture(), $data['draft_status'] ?? null );
        $state->expect( 'plain edit omits write schema', is_array( $data ) && ! array_key_exists( 'write_schema', $data ) );
        $state->expect( 'edit performs one snapshot read and one course-record read only', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 && count( $state->option_reads ) === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        expect_no_write( $state );
    } );

    run_case( 'edit include_schema adds exact schema', [], static function( $controller ) {
        return $controller->get_syllabus_edit( request_for( [], [ 'include_schema' => true ] ) );
    }, static function( $result, $state ) use ( $schema ) {
        $data = response_data( $result );
        $state->expect( 'edit response contains exact Contract write schema', is_array( $data ) && ( $data['write_schema'] ?? null ) === $schema, $data['write_schema'] ?? null );
        $state->expect( 'schema inclusion does not add a write or extra course read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 && count( $state->writes ) === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count, 'writes' => $state->writes ] );
    } );

    run_case( 'edit snapshot WP_Error propagates', [ 'snapshot_error_on_read' => 1 ], static function( $controller ) {
        return $controller->get_syllabus_edit( request_for() );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_snapshot_error', 500 );
        $state->expect( 'snapshot error stops before course-record read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        expect_no_write( $state );
    } );

    run_case( 'edit missing course gives 404 and no write', [ 'missing_course' => true ], static function( $controller ) {
        return $controller->get_syllabus_edit( request_for() );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'course_not_found', 404 );
        $state->expect( 'missing course is detected after one snapshot and one record read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        expect_no_write( $state );
    } );

    run_case( 'replacement pending migration blocks before course reads or write', [ 'migration_pending' => true ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'lms_migration_pending', 503 );
        expect_migration_reads( $state );
        $state->expect( 'pending migration blocks before snapshot and permission reads', $state->snapshot_read_count === 0 && $state->course_record_read_count === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        expect_no_write( $state );
    } );

    run_case( 'replacement anonymous actor is denied before snapshot', [ 'actor_id' => 0, 'admin' => false ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'forbidden', 403 );
        expect_migration_reads( $state );
        $state->expect( 'anonymous actor is denied without course or snapshot reads', $state->snapshot_read_count === 0 && $state->course_record_read_count === 0 && count( $state->access_checks ) === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count, 'access_checks' => $state->access_checks ] );
        expect_no_write( $state );
    } );

    run_case( 'replacement nonmanager is denied after permission course read', [ 'admin' => false, 'manage' => false ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'forbidden', 403 );
        $state->expect( 'permission decision reads course once but no syllabus snapshot', $state->course_record_read_count === 1 && $state->snapshot_read_count === 0, [ 'course_record_reads' => $state->course_record_read_count, 'snapshot_reads' => $state->snapshot_read_count ] );
        $state->expect( 'AccessPolicy receives course 55 and actor 7 and denies', count( $state->access_checks ) === 1 && $state->access_checks[0]['subject']['id'] === 55 && $state->access_checks[0]['actor_id'] === 7 && $state->access_checks[0]['result'] === false, $state->access_checks );
        expect_no_write( $state );
    } );

    run_case( 'replacement invalid payload is rejected after snapshot', [], static function( $controller ) {
        return $controller->update_syllabus( request_for( [ 'items' => [] ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'invalid_syllabus_replacement', 400 );
        expect_migration_reads( $state );
        $state->expect( 'invalid payload is checked after one snapshot and before course revision read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'invalid payload stops before localization revision check', count( $state->localization_checks ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'forced preview works during pending migration without revision check', [ 'migration_pending' => true ], static function( $controller ) {
        return $controller->preview_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'replace' );
        $data = response_data( $result );
        $state->expect( 'forced preview marks dry_run and contains current revision', is_array( $data ) && $data['dry_run'] === true && $data['current_revision'] === current_syllabus_revision( $state ), $data );
        $state->expect( 'pending flag is read but does not block forced preview', count( $state->option_reads ) === 1 && $state->option_reads[0]['option'] === 'iarf_lms_localization_migration_pending' && $state->snapshot_read_count === 1 && $state->course_record_read_count === 1, [ 'option_reads' => $state->option_reads, 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'forced preview skips localization revision assertion', count( $state->localization_checks ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'replacement dry_run previews without revision check', [], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload( 'Renamed', [ 'dry_run' => true ] ) ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'replace' );
        $data = response_data( $result );
        $state->expect( 'replacement dry_run response contains the title change preview', is_array( $data ) && $data['dry_run'] === true && ( $data['summary']['update'] ?? null ) === 1, $data );
        $state->expect( 'replacement dry_run reads snapshot and course record once', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'replacement dry_run skips revision assertion and metrics', count( $state->localization_checks ) === 0 && count( $state->metric_events ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'replacement preview rejects ownership conversion before preview or write', [], static function( $controller ) {
        $payload = replacement_payload( 'Renamed' );
        $payload['items'][0]['library_sync_mode'] = 'linked';
        return $controller->preview_syllabus( request_for( $payload ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'library_sync_mode_immutable', 409 );
        $state->expect( 'ownership conflict includes the canonical request path and message', $result instanceof WP_Error && '/items/0/library_sync_mode' === ( $result->get_error_data()['path'] ?? null ) && 'Library ownership cannot be changed for an existing syllabus item or material.' === $result->get_error_message(), $result instanceof WP_Error ? normalize_value( $result ) : null );
        $state->expect( 'replacement preview stops after one snapshot before course read and localization', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0 && count( $state->localization_checks ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'replacement localization revision failure propagates before write', [ 'localization_error' => true ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_revision_conflict', 409 );
        $state->expect( 'replacement checks course revision once after its preview reads', count( $state->localization_checks ) === 1 && $state->snapshot_read_count === 1 && $state->course_record_read_count === 1, [ 'localization_checks' => $state->localization_checks, 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'localization failure precedes any update call', trace_has_order( $state, [ 'get_syllabus_write_snapshot', 'get_course_record', 'assert_expected_revision' ] ) && ! in_array( 'update_syllabus', event_names( $state ), true ), event_names( $state ) );
        expect_no_write( $state );
    } );

    run_case( 'replacement stale syllabus hash returns 409 before write', [], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload( 'Renamed', [ 'expected_syllabus_revision' => str_repeat( 'a', 64 ) ] ) ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'syllabus_revision_conflict', 409 );
        $state->expect( 'stale hash conflict includes current and expected syllabus revisions', $result instanceof WP_Error && $result->get_error_data()['expected_syllabus_revision'] === str_repeat( 'a', 64 ) && $result->get_error_data()['current_syllabus_revision'] === current_syllabus_revision( $state ), $result instanceof WP_Error ? $result->get_error_data() : null );
        $state->expect( 'replacement revision assertion happens before hash comparison', count( $state->localization_checks ) === 1 && trace_has_order( $state, [ 'assert_expected_revision' ] ), $state->localization_checks );
        expect_no_write( $state );
    } );

    run_case( 'replacement saves normalized graph with warning', [ 'warnings' => [ 'fixture warning' ] ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'replace' );
        $data = response_data( $result );
        $expected_payload = replacement_payload();
        $state->expect( 'replacement writer receives exact real-Contract normalized complete graph', count( $state->writes ) === 1 && $state->writes[0] === expected_replacement_write( $expected_payload, $state ), $state->writes );
        $state->expect( 'saved result reports revision 9, saved state and warning', is_array( $data ) && $data['success'] === true && $data['content_revision'] === 9 && $data['save_state'] === 'saved' && $data['warnings'] === [ 'fixture warning' ], $data );
        $state->expect( 'simulated state advances title and revision after successful write', snapshot_title( $state ) === 'Renamed' && $state->course_revision === 9 && $state->simulated, [ 'title' => snapshot_title( $state ), 'course_revision' => $state->course_revision, 'simulated' => $state->simulated ] );
        $state->expect( 'replacement performs post-save snapshot and course reads', $state->snapshot_read_count === 2 && $state->course_record_read_count === 2, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'replacement metrics record save event with fixed elapsed value', $state->metric_events === [ [ 'event' => 'syllabus_draft_save', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
        $state->expect( 'replacement revision check precedes one write and post-save reads', trace_has_order( $state, [ 'assert_expected_revision', 'update_syllabus', 'get_syllabus_write_snapshot', 'get_course_record', 'get_syllabus_warnings', 'syllabus_draft_save' ] ), event_names( $state ) );
    } );

    run_case( 'replacement writer error preserves simulated state', [ 'write_error' => true ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_write_error', 500 );
        $state->expect( 'failed replacement write preserves initial simulated state', unchanged_simulated_state( $state ), [ 'title' => snapshot_title( $state ), 'course_revision' => $state->course_revision, 'simulated' => $state->simulated ] );
        $state->expect( 'writer error has no post-write snapshot or record read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count ] );
        $state->expect( 'writer error skips warnings and metrics', count( $state->metric_events ) === 0 && ! in_array( 'get_syllabus_warnings', event_names( $state ), true ) );
        expect_migration_reads( $state );
    } );

    run_case( 'replacement post-save snapshot error retains saved response', [ 'snapshot_error_on_read' => 2 ], static function( $controller ) {
        return $controller->update_syllabus( request_for( replacement_payload() ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'replace' );
        $data = response_data( $result );
        $state->expect( 'saved result uses null applied_revision when post-save snapshot fails', is_array( $data ) && $data['save_state'] === 'saved' && $data['applied_revision'] === null && $data['content_revision'] === 9, $data );
        $state->expect( 'post-save snapshot error follows successful write and does not undo simulated state', count( $state->writes ) === 1 && $state->snapshot_read_count === 2 && snapshot_title( $state ) === 'Renamed' && $state->course_revision === 9 && $state->simulated, [ 'writes' => count( $state->writes ), 'snapshot_reads' => $state->snapshot_read_count, 'title' => snapshot_title( $state ), 'course_revision' => $state->course_revision, 'simulated' => $state->simulated ] );
        $state->expect( 'replacement still records success metric after post-save snapshot error', $state->metric_events === [ [ 'event' => 'syllabus_draft_save', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
    } );

    run_case( 'single patch pending migration blocks before reads', [ 'migration_pending' => true ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'lms_migration_pending', 503 );
        expect_migration_reads( $state );
        $state->expect( 'pending migration blocks permission and syllabus reads', $state->snapshot_read_count === 0 && $state->course_record_read_count === 0 );
        expect_no_write( $state );
    } );

    run_case( 'single patch denies nonmanager before snapshot', [ 'admin' => false, 'manage' => false ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'forbidden', 403 );
        $state->expect( 'nonmanager permission read precedes and blocks snapshot', $state->course_record_read_count === 1 && $state->snapshot_read_count === 0 && count( $state->access_checks ) === 1, [ 'course_record_reads' => $state->course_record_read_count, 'snapshot_reads' => $state->snapshot_read_count, 'access_checks' => $state->access_checks ] );
        expect_no_write( $state );
    } );

    run_case( 'single patch rejects foreign route syllabus id', [], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 999 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'foreign_syllabus_id', 400 );
        $state->expect( 'foreign route ID is rejected after snapshot and before course or localization checks', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0 && count( $state->localization_checks ) === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count, 'localization_checks' => $state->localization_checks ] );
        expect_no_write( $state );
    } );

	run_case(
		'single patch rejects direct retired media input as read-only',
		array(),
		static function ( $controller ) {
			return $controller->patch_syllabus_item(
				request_for(
					array(
						'expected_revision' => 8,
						'file_version_id'   => 91,
					),
					array( 'syllabus_id' => 10 )
				)
			);
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'read_only_syllabus_field', 400 );
			$state->expect( 'direct retired media error identifies its request field', $result instanceof WP_Error && '/file_version_id' === ( $result->get_error_data()['path'] ?? null ), $result instanceof WP_Error ? normalize_value( $result ) : null );
			$state->expect( 'direct retired media input stops after snapshot and before course or localization reads', 1 === $state->snapshot_read_count && 0 === $state->course_record_read_count && 0 === count( $state->localization_checks ) );
			expect_no_write( $state );
		}
	);

	run_case(
		'single patch rejects changes-envelope retired media input as read-only',
		array(),
		static function ( $controller ) {
			return $controller->patch_syllabus_item( request_for( single_patch_payload( array( 'is_encrypted' => false ) ), array( 'syllabus_id' => 10 ) ) );
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'read_only_syllabus_field', 400 );
			$state->expect( 'changes-envelope retired media error identifies its request field', $result instanceof WP_Error && '/changes/is_encrypted' === ( $result->get_error_data()['path'] ?? null ), $result instanceof WP_Error ? normalize_value( $result ) : null );
			$state->expect( 'changes-envelope retired media input stops before course or localization reads', 1 === $state->snapshot_read_count && 0 === $state->course_record_read_count && 0 === count( $state->localization_checks ) );
			expect_no_write( $state );
		}
	);

	run_case(
		'bulk patch rejects retired media input as read-only',
		array(),
		static function ( $controller ) {
			return $controller->patch_syllabus_items( request_for( bulk_patch_payload( array( 'subtitle_language' => 'fr' ) ) ) );
		},
		static function ( $result, $state ) {
			expect_result_error( $state, $result, 'read_only_syllabus_field', 400 );
			$state->expect( 'bulk retired media error identifies its patch path', $result instanceof WP_Error && '/patches/0/changes/subtitle_language' === ( $result->get_error_data()['path'] ?? null ), $result instanceof WP_Error ? normalize_value( $result ) : null );
			$state->expect( 'bulk retired media input stops before course or localization reads', 1 === $state->snapshot_read_count && 0 === $state->course_record_read_count && 0 === count( $state->localization_checks ) );
			expect_no_write( $state );
		}
	);

    run_case( 'single patch localization revision failure propagates', [ 'localization_error' => true ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_revision_conflict', 409 );
        $state->expect( 'single patch reads snapshot and course then checks expected revision once', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 && count( $state->localization_checks ) === 1, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count, 'localization_checks' => $state->localization_checks ] );
        $state->expect( 'single patch revision failure precedes write', trace_has_order( $state, [ 'get_syllabus_write_snapshot', 'get_course_record', 'assert_expected_revision' ] ) && ! in_array( 'update_syllabus', event_names( $state ), true ) );
        expect_no_write( $state );
    } );

    run_case( 'single patch stale syllabus hash returns 409', [], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload( [ 'title' => 'Renamed' ], [ 'expected_syllabus_revision' => str_repeat( 'a', 64 ) ] ), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'syllabus_revision_conflict', 409 );
        $state->expect( 'single patch conflict identifies the expected token path and current revision', $result instanceof WP_Error && $result->get_error_data()['path'] === '/expected_syllabus_revision' && $result->get_error_data()['current_syllabus_revision'] === current_syllabus_revision( $state ), $result instanceof WP_Error ? $result->get_error_data() : null );
        $state->expect( 'single patch performs localization revision check before hash conflict', count( $state->localization_checks ) === 1 && trace_has_order( $state, [ 'assert_expected_revision' ] ) );
        expect_no_write( $state );
    } );

    run_case( 'single patch dry_run previews after revision check', [], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload( [ 'title' => 'Renamed' ], [ 'dry_run' => true ] ), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $state->expect( 'single patch dry_run identifies item 10 and its title change', is_array( $data ) && $data['dry_run'] === true && $data['patched_ids'] === [ 10 ] && ( $data['summary']['update'] ?? null ) === 1, $data );
        $state->expect( 'single patch dry_run performs revision check before preview return', count( $state->localization_checks ) === 1 && trace_has_order( $state, [ 'assert_expected_revision' ] ), event_names( $state ) );
        $state->expect( 'single patch dry_run reads one snapshot and course record', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 );
        expect_no_write( $state );
        $state->expect( 'single patch dry_run emits no metric', count( $state->metric_events ) === 0 );
    } );

    run_case( 'single patch dry_run rejects ownership conversion before course read or write', [], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload( [ 'library_sync_mode' => 'linked' ], [ 'dry_run' => true ] ), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'library_sync_mode_immutable', 409 );
        $state->expect( 'PATCH ownership conflict includes its canonical request path', $result instanceof WP_Error && '/items/0/library_sync_mode' === ( $result->get_error_data()['path'] ?? null ), $result instanceof WP_Error ? normalize_value( $result ) : null );
        $state->expect( 'PATCH ownership conflict stops after snapshot before course or localization reads', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0 && count( $state->localization_checks ) === 0 );
        expect_no_write( $state );
    } );

    run_case( 'single patch no-op returns unchanged without write or metric', [], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload( [ 'title' => 'Alpha' ] ), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $state->expect( 'single patch no-op reports unchanged revision and save state', is_array( $data ) && $data['no_op'] === true && $data['save_state'] === 'unchanged' && $data['applied_revision'] === current_syllabus_revision( $state ) && $data['content_revision'] === 8, $data );
        $state->expect( 'single patch no-op retains validated patched ID and performs revision check', is_array( $data ) && $data['patched_ids'] === [ 10 ] && count( $state->localization_checks ) === 1, $data );
        $state->expect( 'single patch no-op does not fetch applied snapshot or warnings', $state->snapshot_read_count === 1 && ! in_array( 'get_syllabus_warnings', event_names( $state ), true ), event_names( $state ) );
        expect_no_write( $state );
        $state->expect( 'single patch no-op emits no metric', count( $state->metric_events ) === 0 );
    } );

    run_case( 'single patch saves title with warning', [ 'warnings' => [ 'fixture patch warning' ] ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $payload = single_patch_payload();
        $state->expect( 'single patch writer receives exact real-Contract normalized graph', count( $state->writes ) === 1 && $state->writes[0] === expected_patch_write( $payload, 10, $state ), $state->writes );
        $state->expect( 'single patch reports item 10 saved at revision 9 with warning', is_array( $data ) && $data['no_op'] === false && $data['patched_ids'] === [ 10 ] && $data['content_revision'] === 9 && $data['save_state'] === 'saved' && $data['warnings'] === [ 'fixture patch warning' ], $data );
        $state->expect( 'single patch advances simulated title and content revision', snapshot_title( $state ) === 'Renamed' && $state->course_revision === 9 && $state->simulated );
        $state->expect( 'single patch emits one patch-save metric at fixed elapsed time', $state->metric_events === [ [ 'event' => 'syllabus_draft_patch', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
        $state->expect( 'single patch checks revision before one write and applied reads', trace_has_order( $state, [ 'assert_expected_revision', 'update_syllabus', 'get_syllabus_write_snapshot', 'get_course_record', 'get_syllabus_warnings', 'syllabus_draft_patch' ] ), event_names( $state ) );
    } );

    run_case( 'single patch writer error preserves simulated state', [ 'write_error' => true ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_write_error', 500 );
        $state->expect( 'failed single patch preserves initial simulated state', unchanged_simulated_state( $state ), [ 'title' => snapshot_title( $state ), 'course_revision' => $state->course_revision, 'simulated' => $state->simulated ] );
        $state->expect( 'single patch writer error has no post-write snapshot or record read', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 );
        $state->expect( 'single patch writer error skips warning retrieval and metric', count( $state->metric_events ) === 0 && ! in_array( 'get_syllabus_warnings', event_names( $state ), true ) );
    } );

    run_case( 'single patch post-save snapshot error retains saved response', [ 'snapshot_error_on_read' => 2 ], static function( $controller ) {
        return $controller->patch_syllabus_item( request_for( single_patch_payload(), [ 'syllabus_id' => 10 ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $state->expect( 'single patch keeps saved response with null applied revision after snapshot error', is_array( $data ) && $data['save_state'] === 'saved' && $data['applied_revision'] === null && $data['content_revision'] === 9, $data );
        $state->expect( 'single patch post-save error follows one write and preserves simulated title', count( $state->writes ) === 1 && $state->snapshot_read_count === 2 && snapshot_title( $state ) === 'Renamed' && $state->course_revision === 9 && $state->simulated );
        $state->expect( 'single patch records save metric despite applied-snapshot error', $state->metric_events === [ [ 'event' => 'syllabus_draft_patch', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
    } );

    run_case( 'bulk patch dry_run returns patched id without write', [], static function( $controller ) {
        return $controller->patch_syllabus_items( request_for( bulk_patch_payload( [ 'title' => 'Renamed' ], [ 'dry_run' => true ] ) ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $state->expect( 'bulk dry_run returns item 10 preview with title update', is_array( $data ) && $data['dry_run'] === true && $data['patched_ids'] === [ 10 ] && ( $data['summary']['update'] ?? null ) === 1, $data );
        $state->expect( 'bulk dry_run retains revision-check order', count( $state->localization_checks ) === 1 && trace_has_order( $state, [ 'get_course_record', 'assert_expected_revision' ] ), event_names( $state ) );
        $state->expect( 'bulk dry_run reads one snapshot and course record', $state->snapshot_read_count === 1 && $state->course_record_read_count === 1 );
        expect_no_write( $state );
    } );

    run_case( 'bulk patch no-op returns unchanged without write or metric', [], static function( $controller ) {
        return $controller->patch_syllabus_items( request_for( bulk_patch_payload( [ 'title' => 'Alpha' ] ) ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $state->expect( 'bulk no-op reports unchanged state and item 10', is_array( $data ) && $data['no_op'] === true && $data['patched_ids'] === [ 10 ] && $data['save_state'] === 'unchanged' && $data['content_revision'] === 8, $data );
        $state->expect( 'bulk no-op checks revision and avoids applied snapshot read', count( $state->localization_checks ) === 1 && $state->snapshot_read_count === 1 );
        expect_no_write( $state );
        $state->expect( 'bulk no-op emits no metric', count( $state->metric_events ) === 0 );
    } );

    run_case( 'bulk patch saves title with one normalized write', [], static function( $controller ) {
        return $controller->patch_syllabus_items( request_for( bulk_patch_payload() ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'patch' );
        $data = response_data( $result );
        $payload = bulk_patch_payload();
        $state->expect( 'bulk patch uses real Contract normalizer and performs one full replacement write', count( $state->writes ) === 1 && $state->writes[0] === expected_patch_write( $payload, 0, $state ), $state->writes );
        $state->expect( 'bulk patch reports saved item 10 at revision 9', is_array( $data ) && $data['patched_ids'] === [ 10 ] && $data['no_op'] === false && $data['content_revision'] === 9 && $data['save_state'] === 'saved', $data );
        $state->expect( 'bulk patch advances simulated title and revision', snapshot_title( $state ) === 'Renamed' && $state->course_revision === 9 && $state->simulated );
        $state->expect( 'bulk patch emits one fixed-duration patch metric', $state->metric_events === [ [ 'event' => 'syllabus_draft_patch', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
    } );

    run_case( 'bulk patch rejects duplicate item changes without write', [], static function( $controller ) {
        $payload = [
            'expected_revision' => 8,
            'patches' => [
                [ 'id' => 10, 'changes' => [ 'title' => 'Renamed' ] ],
                [ 'id' => 10, 'changes' => [ 'description' => 'Changed' ] ],
            ],
        ];
        return $controller->patch_syllabus_items( request_for( $payload ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'duplicate_syllabus_patch', 400 );
        $state->expect( 'duplicate patch is rejected after snapshot and before course/revision reads', $state->snapshot_read_count === 1 && $state->course_record_read_count === 0 && count( $state->localization_checks ) === 0, [ 'snapshot_reads' => $state->snapshot_read_count, 'course_record_reads' => $state->course_record_read_count, 'localization_checks' => $state->localization_checks ] );
        $state->expect( 'duplicate patch leaves simulated snapshot and revision unchanged', unchanged_simulated_state( $state ) );
        expect_no_write( $state );
    } );

    run_case( 'create requires course revision', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'expected_revision_required', 428 );
        expect_no_write( $state );
    } );

    run_case( 'create stale course revision has no write', [ 'localization_error' => true ], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 7, 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'fixture_revision_conflict', 409 );
        expect_no_write( $state );
    } );

    run_case( 'create stale syllabus token has no write', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'expected_syllabus_revision' => str_repeat( 'a', 64 ), 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'syllabus_revision_conflict', 409 );
        expect_no_write( $state );
    } );

    run_case( 'create dry run previews one parent and child without write', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'dry_run' => true, 'item' => [ 'title' => 'New', 'occurrences' => [ [ 'title' => 'Child' ] ] ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'create' );
        $data = response_data( $result );
        $state->expect( 'create preview plans two inserts and no deletion', ( $data['summary']['create'] ?? null ) === 2 && ( $data['summary']['delete'] ?? null ) === 0, $data );
        expect_no_write( $state );
    } );

    run_case( 'create appends parent and child with committed ID receipt', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'item' => [ 'title' => 'New', 'occurrences' => [ [ 'title' => 'Child' ] ] ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'create' );
        $data = response_data( $result );
        $write = $state->writes[0] ?? [];
        $state->expect( 'existing item and course material keep their identity in replacement', ( $write['items'][0]['id'] ?? null ) === 10 && ( $write['course_materials'][0]['id'] ?? null ) === 300 && ( $write['items'][1]['title'] ?? null ) === 'New', $write );
        $state->expect( 'new IDs come from writer acknowledgement', ( $data['created_session_id'] ?? null ) === 100 && ( $data['created_occurrence_ids'] ?? null ) === [ 101 ] && ( $data['content_revision'] ?? null ) === 9, $data );
        $state->expect( 'existing row remains after write', ( $state->snapshot['items'][0]['id'] ?? null ) === 10 && count( $state->snapshot['items'] ) === 3 );
    } );

    run_case( 'create receipt keeps committed revision after a later course write', [ 'later_course_revision_on_read' => 10 ], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'create' );
        $data = response_data( $result );
        $state->expect( 'committed revision and IDs come from writer acknowledgement', ( $data['content_revision'] ?? null ) === 9 && ( $data['created_session_id'] ?? null ) === 100, $data );
        $state->expect( 'later observed revision cannot be misreported as applied syllabus hash', array_key_exists( 'applied_revision', $data ) && null === $data['applied_revision'] && ( $data['observed_content_revision'] ?? null ) === 10, $data );
    } );

    run_case( 'create reports its appended position and draft status', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'create' );
        $data = response_data( $result );
        $state->expect( 'appended create reports the second position', ( $data['created_position'] ?? null ) === 2, $data );
        $state->expect( 'create response carries the draft status fixture', ( $data['draft_status'] ?? null ) === draft_status_fixture(), $data['draft_status'] ?? null );
    } );

    run_case( 'create before an anchor reports its inserted position', [], static function( $controller ) {
        return create_controller_for_case()->create_syllabus_item( request_for( [ 'expected_revision' => 8, 'position' => [ 'before_id' => 10 ], 'item' => [ 'title' => 'New' ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'create' );
        $data = response_data( $result );
        $write = $state->writes[0] ?? [];
        $state->expect( 'positioned create inserts the new session first', ( $data['created_position'] ?? null ) === 1 && ( $write['items'][0]['title'] ?? null ) === 'New' && ( $write['items'][1]['id'] ?? null ) === 10, [ 'data' => normalize_value( $data ), 'write' => normalize_value( $write ) ] );
    } );

    run_case( 'reorder dry run returns the move plan without a write', [], static function( $controller, $state ) {
        add_reorder_session( $state );
        return $controller->reorder_syllabus( request_for( [ 'expected_revision' => 8, 'dry_run' => true, 'item_ids' => [ 11, 10 ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'reorder' );
        $data = response_data( $result );
        $state->expect( 'reorder dry run reports one moved session', is_array( $data ) && $data['dry_run'] === true && ( $data['summary']['reordered'] ?? null ) === 1 && ( $data['changes']['reordered'][0]['id'] ?? null ) === 11, $data );
        $state->expect( 'draft status is not added to a dry-run preview', is_array( $data ) && ! array_key_exists( 'draft_status', $data ), $data );
        expect_no_write( $state );
    } );

    run_case( 'reorder writes the new order once with draft status', [], static function( $controller, $state ) {
        add_reorder_session( $state );
        return $controller->reorder_syllabus( request_for( [ 'expected_revision' => 8, 'item_ids' => [ 11, 10 ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'reorder' );
        $data = response_data( $result );
        $write = $state->writes[0] ?? [];
        $state->expect( 'applied reorder writes exactly once with the requested order', count( $state->writes ) === 1 && array_column( $write['items'] ?? [], 'id' ) === [ 11, 10 ], $state->writes );
        $state->expect( 'applied reorder returns the moved item and saved state', is_array( $data ) && $data['no_op'] === false && $data['save_state'] === 'saved' && ( $data['reordered'][0]['id'] ?? null ) === 11 && ( $data['content_revision'] ?? null ) === 9, $data );
        $state->expect( 'applied reorder carries the draft status fixture', is_array( $data ) && ( $data['draft_status'] ?? null ) === draft_status_fixture(), $data['draft_status'] ?? null );
        $state->expect( 'applied reorder emits one reorder metric', $state->metric_events === [ [ 'event' => 'syllabus_draft_reorder', 'ms' => 17, 'course_id' => 55 ] ], $state->metric_events );
    } );

    run_case( 'reorder identity order writes nothing', [], static function( $controller, $state ) {
        add_reorder_session( $state );
        return $controller->reorder_syllabus( request_for( [ 'expected_revision' => 8, 'item_ids' => [ 10, 11 ] ] ) );
    }, static function( $result, $state ) {
        expect_rest_result( $state, $result, 'reorder' );
        $data = response_data( $result );
        $state->expect( 'unchanged reorder reports unchanged state', is_array( $data ) && $data['no_op'] === true && $data['save_state'] === 'unchanged' && ( $data['summary']['reordered'] ?? null ) === 0 && $data['applied_revision'] === current_syllabus_revision( $state ), $data );
        $state->expect( 'unchanged reorder carries the draft status fixture', is_array( $data ) && ( $data['draft_status'] ?? null ) === draft_status_fixture(), $data['draft_status'] ?? null );
        expect_no_write( $state );
        $state->expect( 'unchanged reorder emits no metric', count( $state->metric_events ) === 0 );
    } );

    run_case( 'reorder stale syllabus hash returns 409', [], static function( $controller, $state ) {
        add_reorder_session( $state );
        return $controller->reorder_syllabus( request_for( [ 'expected_revision' => 8, 'expected_syllabus_revision' => str_repeat( 'a', 64 ), 'item_ids' => [ 11, 10 ] ] ) );
    }, static function( $result, $state ) {
        expect_result_error( $state, $result, 'syllabus_revision_conflict', 409 );
        $state->expect( 'reorder conflict identifies the current syllabus revision', $result instanceof WP_Error && $result->get_error_data()['current_syllabus_revision'] === current_syllabus_revision( $state ), $result instanceof WP_Error ? normalize_value( $result ) : null );
        expect_no_write( $state );
    } );
}

function parse_cli_arguments( array $arguments ): array {
    $root = dirname( __DIR__ );
    $options = [
        'controller_source' => $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
        'report' => null,
    ];
    foreach ( $arguments as $argument ) {
        if ( str_starts_with( $argument, '--controller-source=' ) ) {
            $options['controller_source'] = substr( $argument, strlen( '--controller-source=' ) );
        } elseif ( str_starts_with( $argument, '--report=' ) ) {
            $options['report'] = substr( $argument, strlen( '--report=' ) );
        } else {
            throw new InvalidArgumentException( 'Unknown command line argument: ' . $argument );
        }
    }
    if ( ! str_starts_with( $options['controller_source'], '/' ) || ! is_file( $options['controller_source'] ) ) {
        throw new InvalidArgumentException( 'Controller source must be an existing absolute file path.' );
    }
    if ( null !== $options['report'] && ! str_starts_with( $options['report'], '/' ) ) {
        throw new InvalidArgumentException( 'Report path must be absolute.' );
    }
    return $options;
}

try {
    $cli = parse_cli_arguments( array_slice( $argv, 1 ) );
} catch ( Throwable $error ) {
    fwrite( STDERR, $error->getMessage() . "\n" );
    exit( 2 );
}

$GLOBALS['syllabus_controller_report_cases'] = [];
$GLOBALS['syllabus_controller_boot_warnings'] = [];
set_error_handler( static function( $severity, $message, $file, $line ) {
    if ( ! ( error_reporting() & $severity ) ) return false;
    $warning = [ 'severity' => (int) $severity, 'message' => (string) $message, 'file' => (string) $file, 'line' => (int) $line ];
    if ( isset( $GLOBALS['syllabus_controller_case'] ) && $GLOBALS['syllabus_controller_case'] instanceof Syllabus_Controller_Case_State ) {
        $GLOBALS['syllabus_controller_case']->captured_warnings[] = $warning;
    } else {
        $GLOBALS['syllabus_controller_boot_warnings'][] = $warning;
    }
    return true;
} );

$contract_path = realpath( dirname( $cli['controller_source'] ) . '/../services/class-syllabus-contract.php' );
$current_contract_path = realpath( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php' );
if ( ! is_file( $contract_path ) || hash_file( 'sha256', $contract_path ) !== hash_file( 'sha256', $current_contract_path ) ) {
    fwrite( STDERR, 'Selected controller contract is missing or differs from the current syllabus contract.' . "\n" );
    exit( 2 );
}
require_once $contract_path;
require_once $cli['controller_source'];

register_cases();

if ( $GLOBALS['syllabus_controller_boot_warnings'] ) {
    $first = $GLOBALS['syllabus_controller_report_cases'][0] ?? null;
    if ( null !== $first ) {
        $first['checks'][] = [ 'name' => 'no PHP warning or notice during fixture bootstrap', 'passed' => false, 'actual' => $GLOBALS['syllabus_controller_boot_warnings'] ];
        $first['state']['warnings'] = array_merge( $first['state']['warnings'], $GLOBALS['syllabus_controller_boot_warnings'] );
        $GLOBALS['syllabus_controller_report_cases'][0] = $first;
    }
}

$cases = $GLOBALS['syllabus_controller_report_cases'];
$passed_cases = 0;
$failed_cases = 0;
foreach ( $cases as $case ) {
    $failed = false;
    foreach ( $case['checks'] as $check ) {
        if ( empty( $check['passed'] ) ) {
            $failed = true;
            break;
        }
    }
    if ( $failed ) $failed_cases++;
    else $passed_cases++;
}

$report = [
    'source' => [
        'controller_path' => $cli['controller_source'],
        'controller_sha256' => hash_file( 'sha256', $cli['controller_source'] ),
        'contract_path' => $contract_path,
        'contract_sha256' => hash_file( 'sha256', $contract_path ),
        'contract_matches_current' => true,
    ],
    'case_count' => count( $cases ),
    'passed' => $passed_cases,
    'failed' => $failed_cases,
    'cases' => $cases,
];
$json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
if ( false === $json ) {
    fwrite( STDERR, 'Could not encode deterministic characterization report.' . "\n" );
    exit( 2 );
}
if ( null !== $cli['report'] ) {
    $report_directory = dirname( $cli['report'] );
    if ( ! is_dir( $report_directory ) && ! mkdir( $report_directory, 0770, true ) && ! is_dir( $report_directory ) ) {
        fwrite( STDERR, 'Could not create report directory: ' . $report_directory . "\n" );
        exit( 2 );
    }
    if ( false === file_put_contents( $cli['report'], $json . "\n" ) ) {
        fwrite( STDERR, 'Could not write report file: ' . $cli['report'] . "\n" );
        exit( 2 );
    }
    fwrite( STDOUT, $json . "\n" );
} else {
    fwrite( STDOUT, sprintf( "Syllabus controller behavior: %d/%d cases passed.\n", $passed_cases, count( $cases ) ) );
    foreach ( $cases as $case ) {
        foreach ( $case['checks'] as $check ) {
            if ( empty( $check['passed'] ) ) fwrite( STDERR, $case['name'] . ': ' . $check['name'] . "\n" );
        }
    }
}
exit( $failed_cases > 0 || count( $cases ) !== 50 ? 1 : 0 );
