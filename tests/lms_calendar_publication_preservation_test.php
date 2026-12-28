<?php

// phpcs:ignoreFile WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- The assigned acceptance path is fixed and this standalone fixture defines several WordPress stubs.

/**
 * Exercise Calendar publication preservation through the integration service.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'OBJECT_K' ) ) {
	define( 'OBJECT_K', 'OBJECT_K' );
}

/** Minimal WP_Error substitute for standalone integration-service testing. */
final class WP_Error {
    /** Error code. */
    private string $code;

    /** Error message. */
    private string $message;

    /** Error data. */
    private $data;

    /**
     * Initialize the synthetic error.
     *
     * @param string $code    Error code.
     * @param string $message Error message.
     * @param mixed  $data    Additional error data.
     */
    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    /**
     * Get the error code.
     *
     * @return string Error code.
     */
    public function get_error_code(): string {
        return $this->code;
    }

    /**
     * Get the error message.
     *
     * @return string Error message.
     */
    public function get_error_message(): string {
        return $this->message;
    }

    /**
     * Get additional error data.
     *
     * @return mixed Error data.
     */
    public function get_error_data() {
        return $this->data;
    }
    public function add_data( $data, $code = '' ): void {
        $this->data = $data;
    }
}

/** Check whether a value is the synthetic WordPress error type. */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- This standalone fixture defines required WordPress function and class stubs together.
function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

/** Provide a public upload base while keeping unknown legacy URLs unmapped. */
function wp_upload_dir(): array {
	return array(
		'basedir' => sys_get_temp_dir(),
		'baseurl' => 'https://example.test/wp-content/uploads',
		'error'   => false,
	);
}

/** Keep the unresolved-legacy publication case independent of WordPress attachment state. */
function attachment_url_to_postid( $url ): int {
	unset( $url );
	return 0;
}

/**
 * Encode values through the native JSON implementation for the WordPress stub.
 *
 * @param mixed $value The value to encode.
 * @param int   $flags JSON encoding flags.
 * @param int   $depth Maximum encoding depth.
 * @return string|false Encoded JSON or false on failure.
 */
// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This stub supplies wp_json_encode to the production service under test.
function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
    return json_encode( $value, $flags, $depth );
}

/**
 * Read a synthetic Calendar payload-hash option.
 *
 * @param string $key     Option key.
 * @param mixed  $default Default value.
 * @return mixed Stored synthetic option value.
 */
function get_option( $key, $default = '' ) {
	$prefix = 'iarf_lms_calendar_payload_hash_';
	if ( 0 !== strpos( (string) $key, $prefix ) ) {
		return $default;
	}
	$state                 = &$GLOBALS['calendar_publication_state'];
	$event_id              = (int) substr( (string) $key, strlen( $prefix ) );
	$state['meta_reads'][] = array( $event_id, (string) $key );
	return $state['meta'][ (string) $event_id ] ?? $default;
}

/**
 * Record a synthetic Calendar payload-hash option.
 *
 * @param string $key      Option key.
 * @param mixed  $value    Option value.
 * @param bool   $autoload Whether the option is autoloaded.
 * @return bool Whether the synthetic write succeeded.
 */
function update_option( $key, $value, $autoload = false ) {
	$state                                    = &$GLOBALS['calendar_publication_state'];
	$event_id = (int) substr( (string) $key, strlen( 'iarf_lms_calendar_payload_hash_' ) );
	$write                                    = array( $event_id, (string) $key, (string) $value, $autoload );
	$state['meta_writes'][]                   = $write;
	$state['meta'][ (string) $event_id ] = (string) $value;
	return true;
}
function delete_option( $key ) {
    $event_id = (int) substr( (string) $key, strlen( 'iarf_lms_calendar_payload_hash_' ) );
    unset( $GLOBALS['calendar_publication_state']['meta'][(string) $event_id] );
    return true;
}

/** Minimal REST request substitute for standalone integration-service testing. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This required WordPress request stub shares the standalone fixture file.
final class WP_REST_Request {
    /** Request method. */
    private string $method;

    /** Request route. */
    private string $route;

    /** Request parameters. */
    private array $params = array();

    /** Request body parameters. */
    private array $body   = array();

    /**
     * Initialize a synthetic request.
     *
     * @param string $method HTTP method.
     * @param string $route  REST route.
     */
    public function __construct( string $method = 'GET', string $route = '' ) {
		$this->method = strtoupper( $method );
		$this->route  = $route;
    }

    /** Set request body parameters.
     *
     * @param array $body Request body parameters.
     * @return void
     */
    public function set_body_params( array $body ): void {
        $this->body = $body;
    }

    /** Set one request parameter.
     *
     * @param string $key   Parameter name.
     * @param mixed  $value Parameter value.
     * @return void
     */
    public function set_param( string $key, $value ): void {
        $this->params[ $key ] = $value;
    }

    /** Get the request method.
     *
     * @return string HTTP method.
     */
    public function get_method(): string {
        return $this->method;
    }

    /** Get the request route.
     *
     * @return string REST route.
     */
    public function get_route(): string {
        return $this->route;
    }

    /** Get request body parameters.
     *
     * @return array Request body parameters.
     */
    public function get_body_params(): array {
        return $this->body;
    }

    /** Get all request parameters.
     *
     * @return array Request parameters.
     */
    public function get_params(): array {
        return $this->params;
    }
}

/** Minimal REST response substitute for standalone integration-service testing. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This required WordPress response stub shares the standalone fixture file.
final class WP_REST_Response {
    /** Response data. */
    private $data;

    /** HTTP response status. */
    private int $status;

    /** Whether the response represents an error. */
    private bool $error;

    /**
     * Initialize a synthetic response.
     *
     * @param mixed $data   Response data.
     * @param int   $status HTTP response status.
     * @param bool  $error  Whether the response is an error.
     */
    public function __construct( $data = null, int $status = 200, bool $error = false ) {
		$this->data   = $data;
		$this->status = $status;
		$this->error  = $error;
    }

    /** Check whether the response is an error.
     *
     * @return bool Whether the response is an error.
     */
    public function is_error(): bool {
        return $this->error;
    }

    /** Get response data.
     *
     * @return mixed Response data.
     */
    public function get_data() {
        return $this->data;
    }

    /** Get the HTTP response status.
     *
     * @return int HTTP response status.
     */
    public function get_status(): int {
        return $this->status;
    }
}

/** Count Calendar provider calls without issuing network requests. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This synthetic provider stub is required to count dispatches in the standalone fixture.
final class IARF_Events_Service {
    /**
     * Record a synthetic Calendar dispatch.
     *
     * @param WP_REST_Request $request The request to record.
     * @return WP_REST_Response Synthetic provider response.
     */
    public static function dispatch_request( WP_REST_Request $request ): WP_REST_Response {
		$state                 = &$GLOBALS['calendar_publication_state'];
		$call                  = array(
			'method' => $request->get_method(),
			'route'  => $request->get_route(),
			'body'   => $request->get_body_params(),
			'params' => $request->get_params(),
			'bound_policy' => IARF_LMS_Publication_Notification_Policy::bound_request_policy( $request ),
			'request' => $request,
		);
		$state['dispatches'][] = $call;
		$state['trace'][]      = 'provider:' . $call['method'];
		if ( ! empty( $state['throw_on_dispatch'] ) ) throw new RuntimeException( 'Synthetic Calendar dispatch failure.' );
		if ( in_array( $call['method'], array( 'POST', 'PUT' ), true ) && 'suppress' !== ( $call['bound_policy']['announcements'] ?? 'default' ) ) ++$state['announcement_operations'];
		if ( 'POST' === $call['method'] ) {
			++$state['next_event_id'];
			return new WP_REST_Response( array( 'id' => $state['next_event_id'] ) );
		}
		if ( 'PUT' === $call['method'] && preg_match( '~/([0-9]+)$~', $call['route'], $match ) ) {
			return new WP_REST_Response( array( 'id' => (int) $match[1] ) );
		}
		return new WP_REST_Response( array() );
	}
}

/** Return deterministic local links for the synthetic course. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This required permalink stub shares the standalone fixture file.
final class IARF_LMS_Permalink_Service {
    /**
     * Build a deterministic synthetic course URL.
     *
     * @param object      $course  Course record.
     * @param string|null $section Optional section name.
     * @param object|null $item    Optional syllabus item.
     * @return string Synthetic course URL.
     */
    public static function course_url( $course, $section = null, $item = null ): string {
		$url = 'https://example.test/courses/' . (int) $course->id;
		if ( 'content' === $section && is_object( $item ) ) {
			$url .= '/content/' . (int) $item->id;
		}
		return $url;
	}
}

/** Empty contributor-service stub required by Calendar payload projection. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This production dependency stub shares the standalone fixture file.
final class IARF_LMS_Contributor_Service {}

/** Synthetic database recorder for publication integration journal access. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This wpdb substitute is required to assert journal reads and writes.
final class IARF_Calendar_Publication_Test_DB {
    /** Synthetic database table prefix. */
    public string $prefix = 'wp_';

    /** Recorded database updates. */
    public array $updates = array();

    /** Recorded database reads. */
    public array $reads   = array();
    public array $calendar_rows = array();
    public string $last_error = '';

    /**
     * Return a prepared query unchanged.
     *
     * @param string $query SQL query.
     * @param mixed  ...$args Query arguments.
     * @return string Unchanged synthetic query.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Retain the wpdb::prepare variadic signature used by the service.
    public function prepare( string $query, ...$args ): string {
        $index = 0;
        return preg_replace_callback( '/%[ds]/', static function ( $match ) use ( &$index, $args ) {
            $value = $args[$index++];
            return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
    }

    /** Record a synthetic scalar database read.
     *
     * @param string $query SQL query.
     * @return null No database value is present in the synthetic fixture.
     */
    public function get_var( string $query ) {
		$this->reads[] = $query;
		return null;
    }

	public function get_results( string $query, $mode = null ): array {
		$this->reads[] = $query;
        if ( preg_match( '/iarf_cal_events WHERE parent_id = (\d+)/', $query, $match ) ) return array_values( array_filter( $this->calendar_rows, static function ( $row ) use ( $match ) { return (int) $row->parent_id === (int) $match[1]; } ) );
		return array();
	}
    public function get_row( string $query ) {
        $this->reads[] = $query;
        if ( preg_match( '/iarf_cal_events WHERE id = (\d+)/', $query, $match ) ) return $this->calendar_rows[(int) $match[1]] ?? null;
        return null;
    }

	public function query( string $query ): int {
		$this->updates[] = array( 'query', $query );
		return 1;
	}

    /** Record a synthetic database update.
     *
     * @param string $table Database table name.
     * @param array  $data  Values to update.
     * @param array  $where Update conditions.
     * @return int Synthetic affected-row count.
     */
    public function update( string $table, array $data, array $where ): int {
		$this->updates[] = array( $table, $data, $where );
		return 1;
	}
}

/**
 * Fail the fixture with a diagnostic when an acceptance condition is false.
 *
 * @param bool   $condition Whether the condition passed.
 * @param string $message   Failure description.
 * @return void
 */
function calendar_publication_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The standalone CLI fixture reports failed assertions to STDERR.
		fwrite( STDERR, "Calendar publication preservation test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Reset all synthetic provider, option, database, and guard state.
 *
 * @param array $meta Existing synthetic event hashes.
 * @return void
 */
function calendar_publication_reset( array $meta = array() ): void {
	$GLOBALS['calendar_publication_state'] = array(
		'dispatches'    => array(),
		'meta'          => $meta,
		'meta_reads'    => array(),
		'meta_writes'   => array(),
		'next_event_id' => 9000,
		'announcement_operations' => 0,
		'trace'         => array(),
	);
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the disposable database recorder required by this standalone fixture.
	$GLOBALS['wpdb']                       = new IARF_Calendar_Publication_Test_DB();
}

/** Build a complete synthetic published course record.
 *
 * @param array $changes Course fields to override.
 * @return array Synthetic course fields.
 */
function calendar_publication_course( array $changes = array() ): array {
	return array_merge(
		array(
			'id'                  => 301,
			'title'               => 'Published course',
			'timezone'            => 'UTC',
			'type'                => 'course',
			'requires_enrollment' => 0,
			'image_url'           => '',
		),
		$changes
	);
}

/** Build a complete synthetic published syllabus row.
 *
 * @param array $changes Syllabus fields to override.
 * @return array Synthetic syllabus fields.
 */
function calendar_publication_row( array $changes = array() ): array {
	return array_merge(
		array(
			'id'                  => 14,
			'parent_id'           => 0,
			'title'               => 'Published session',
			'description'         => 'Published description',
			'start_date'          => '2026-10-08 14:00:00',
			'duration_minutes'    => 60,
			'publish_to_calendar' => 1,
			'calendar_event_id'   => 0,
			'zoom_mode'           => 'none',
			'zoom_meeting_id'     => '',
			'zoom_join_url'       => '',
			'zoom_passcode'       => '',
		),
		$changes
	);
}

/** Build a complete synthetic publication snapshot.
 *
 * @param array $course  Course fields to override.
 * @param array $row     Syllabus fields to override.
 * @param array $changes Snapshot fields to override.
 * @return array Synthetic immutable publication snapshot.
 */
function calendar_publication_snapshot( array $course = array(), array $row = array(), array $changes = array() ): array {
	return array_merge(
		array(
			'course'                 => calendar_publication_course( $course ),
			'syllabus'               => array( calendar_publication_row( $row ) ),
			'course_relationships'   => array(
				'contributors' => array(),
				'organisers'   => array(),
			),
			'syllabus_relationships' => array(),
			'publication_options'    => array( 'zoom_policy' => 'required' ),
		),
		$changes
	);
}

/** Record the lease guard used by synthetic provider mutations.
 *
 * @return bool Whether the synthetic lease remains valid.
 */
function calendar_publication_guard(): bool {
	$GLOBALS['calendar_publication_state']['trace'][] = 'guard';
	return true;
}

/** Run actual publication integration reconciliation with synthetic dependencies.
 *
 * @param mixed $previous Prior immutable publication snapshot.
 * @param array $candidate Candidate immutable publication snapshot.
 * @return array|WP_Error Integration state or a finite reconciliation error.
 */
function calendar_publication_reconcile( $previous, array $candidate ) {
	$service = new IARF_LMS_Course_Publication_Integration_Service(
		static function ( $course_id ) {
			return (object) calendar_publication_course( array( 'id' => (int) $course_id ) );
		}
	);
	return $service->reconcile_publication_integrations( 301, $previous, $candidate, 0, '', 'calendar_publication_guard' );
}

/** Assert returned integration state retains the expected Calendar binding.
 *
 * @param mixed  $result   Reconciliation result.
 * @param int    $event_id Expected event ID.
 * @param string $scenario Acceptance scenario name.
 * @return void
 */
function calendar_publication_assert_mapping( $result, int $event_id, string $scenario ): void {
	calendar_publication_assert( is_array( $result ), "{$scenario} returned an error instead of integration state." );
	$actual_event_id = $result['syllabus']['14']['calendar_event_id'] ?? null;
	calendar_publication_assert( true === ( $event_id === $actual_event_id ), "{$scenario} returned the wrong Calendar binding." );
}

/** Assert the synthetic lease guard ran immediately before provider dispatch.
 *
 * @param string $scenario Acceptance scenario name.
 * @return void
 */
function calendar_publication_assert_guard_precedes_provider( string $scenario ): void {
	$trace      = $GLOBALS['calendar_publication_state']['trace'];
	$dispatches = $GLOBALS['calendar_publication_state']['dispatches'];
	$method     = $dispatches[ count( $dispatches ) - 1 ]['method'] ?? '';
	calendar_publication_assert( array( 'guard', 'provider:' . $method ) === $trace, "{$scenario} did not guard its provider call." );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';

// 1. An unchanged published intent stays unbound instead of creating an event.
calendar_publication_reset();
$previous  = calendar_publication_snapshot(
	array( 'id' => '301' ),
	array(
		'id'                => '14',
		'parent_id'         => '0',
		'calendar_event_id' => '0',
	)
);
$candidate = calendar_publication_snapshot();
$preview_service = new IARF_LMS_Course_Publication_Integration_Service( static function () { return null; } );
$preview = $preview_service->preview_calendar_effects( 301, $candidate, $previous );
calendar_publication_assert( 'unchanged' === ( $preview[0]['action'] ?? '' ) && 0 === ( $preview[0]['event_id'] ?? -1 ), 'Read-only preview invented a create for unchanged unbound intent.' );
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 0, 'unchanged unbound intent' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['dispatches'], 'Unchanged unbound intent dispatched Calendar.' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['meta_reads'] && array() === $GLOBALS['calendar_publication_state']['meta_writes'], 'Unchanged unbound intent read or wrote Calendar hash metadata.' );
calendar_publication_assert( array() === $GLOBALS['wpdb']->updates && array() === $GLOBALS['wpdb']->reads && array() === $GLOBALS['calendar_publication_state']['trace'], 'Unchanged unbound intent wrote the journal or called a lease guard.' );

// 2. A bound historical event is preserved when its cache hash is absent.
calendar_publication_reset();
$global_contributor = array(
	'library_author_id'   => 71,
	'role'                => 'author',
	'name'                => 'Published contributor',
	'photo_url'           => '',
	'bio'                 => '',
	'profile_url'         => '',
	'network_profile_url' => '',
);
$relationships      = array(
	'contributors' => array( $global_contributor ),
	'organisers'   => array(),
);
$previous           = calendar_publication_snapshot(
	array( 'id' => '301' ),
	array(
		'id'                => '14',
		'parent_id'         => '0',
		'calendar_event_id' => '1214',
	),
	array( 'course_relationships' => $relationships )
);
$candidate          = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ), array( 'course_relationships' => $relationships ) );
$result             = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'unchanged bound intent with missing hash' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['dispatches'], 'Unchanged bound intent dispatched Calendar.' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['meta_reads'] && array() === $GLOBALS['calendar_publication_state']['meta_writes'], 'Unchanged bound intent read or wrote Calendar hash metadata.' );
calendar_publication_assert( array() === $GLOBALS['wpdb']->updates && array() === $GLOBALS['wpdb']->reads && array() === $GLOBALS['calendar_publication_state']['trace'], 'Unchanged bound intent wrote the journal or called a lease guard.' );

// 3. No prior publication keeps the existing Calendar create path.
calendar_publication_reset();
$candidate = calendar_publication_snapshot();
$preview = $preview_service->preview_calendar_effects( 301, $candidate );
calendar_publication_assert( 'create' === ( $preview[0]['action'] ?? '' ) && array() === $GLOBALS['calendar_publication_state']['dispatches'], 'Read-only planner did not predict initial Calendar create or dispatched it.' );
$result    = calendar_publication_reconcile( null, $candidate );
calendar_publication_assert_mapping( $result, 9001, 'initial Calendar publication' );
calendar_publication_assert( 1 === count( $GLOBALS['calendar_publication_state']['dispatches'] ), 'Initial publication did not dispatch exactly once.' );
calendar_publication_assert( 'POST' === $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] && '/iarf-cal/v1/events' === $GLOBALS['calendar_publication_state']['dispatches'][0]['route'], 'Initial publication did not use Calendar POST.' );
calendar_publication_assert( array( 'guard', 'provider:POST' ) === $GLOBALS['calendar_publication_state']['trace'], 'Initial publication did not guard Calendar POST.' );
$initial_hash = $GLOBALS['calendar_publication_state']['meta_writes'][0][2] ?? '';
calendar_publication_assert( '' !== $initial_hash, 'Initial publication did not retain its existing cache hash.' );
calendar_publication_assert( false === ( $GLOBALS['calendar_publication_state']['meta_writes'][0][3] ?? null ), 'Calendar payload cache was autoloaded.' );

// A quiet publication still creates its Calendar event. Policy is request-only.
calendar_publication_reset();
$candidate = calendar_publication_snapshot( array(), array(), array( 'publication_options' => array( 'zoom_policy' => 'required', 'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'inherit' ) ) ) );
$result = calendar_publication_reconcile( null, $candidate );
calendar_publication_assert_mapping( $result, 9001, 'quiet Calendar create' );
calendar_publication_assert( 'POST' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Quiet publication did not create the Calendar event.' );
calendar_publication_assert( ! isset( $GLOBALS['calendar_publication_state']['dispatches'][0]['body']['notification_policy'] ), 'Request policy contaminated the source-owned Calendar payload.' );
calendar_publication_assert( 'suppress' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['params']['notification_policy']['announcements'] ?? '' )
    && 'inherit' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['params']['notification_policy']['reminders'] ?? '' ), 'Calendar dispatch lost independent quiet choices.' );

// 4. Changed Calendar text, date, and contributor data keep the existing PUT path.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$candidate = calendar_publication_snapshot(
	array( 'title' => 'Updated published course' ),
	array(
		'title'             => 'Updated session',
		'description'       => 'Updated description',
		'start_date'        => '2026-10-08 15:00:00',
		'calendar_event_id' => 1214,
	),
	array(
		'course_relationships' => array(
			'contributors' => array(
				array(
					'library_author_id'   => 71,
					'role'                => 'author',
					'name'                => 'New contributor',
					'photo_url'           => '',
					'bio'                 => '',
					'profile_url'         => '',
					'network_profile_url' => '',
				),
			),
			'organisers'   => array(),
		),
	)
);
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'changed Calendar payload' );
$dispatch = $GLOBALS['calendar_publication_state']['dispatches'][0] ?? array();
calendar_publication_assert( 1 === count( $GLOBALS['calendar_publication_state']['dispatches'] ) && 'PUT' === ( $dispatch['method'] ?? '' ) && '/iarf-cal/v1/events/1214' === ( $dispatch['route'] ?? '' ), 'Changed Calendar payload did not update the existing event.' );
calendar_publication_assert( 'Updated published course' === ( $dispatch['body']['title'] ?? null ) && 'Updated description' === ( $dispatch['body']['description'] ?? null ), 'Changed Calendar text was absent from the PUT payload.' );
calendar_publication_assert( '2026-10-08 15:00:00' === ( $dispatch['body']['start_date'] ?? null ), 'Changed Calendar date was absent from the PUT payload.' );
calendar_publication_assert( 'New contributor' === ( $dispatch['body']['contributors'][0]['name'] ?? null ), 'Changed contributor was absent from the PUT payload.' );
calendar_publication_assert_guard_precedes_provider( 'changed Calendar payload' );

// An unresolved legacy image omits both image fields from an existing-event PUT.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$candidate = calendar_publication_snapshot(
	array(),
	array(
		'calendar_event_id' => 1214,
		'image_url'         => 'https://example.test/wp-content/uploads/unmapped-legacy-cover.jpg',
	)
);
$result = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'unresolved legacy image preservation' );
$dispatch = $GLOBALS['calendar_publication_state']['dispatches'][0] ?? array();
calendar_publication_assert( 'PUT' === ( $dispatch['method'] ?? '' ), 'Unresolved legacy image did not retain the existing-event PUT path.' );
calendar_publication_assert( ! array_key_exists( 'image_id', $dispatch['body'] ?? array() ), 'Unresolved legacy image overwrote the existing image ID.' );
calendar_publication_assert( ! array_key_exists( 'image_url', $dispatch['body'] ?? array() ), 'Unresolved legacy image overwrote the existing image URL.' );
$unresolved_source_revision = $dispatch['body']['source_revision'] ?? '';
calendar_publication_assert( is_string( $unresolved_source_revision ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/i', $unresolved_source_revision ), 'Unresolved legacy publication did not retain a stable source revision.' );

calendar_publication_reset();
$candidate = calendar_publication_snapshot(
	array(),
	array(
		'calendar_event_id' => 1214,
		'image_url'         => 'https://example.test/wp-content/uploads/a-different-unmapped-cover.jpg',
	)
);
$result = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'second unresolved legacy image preservation' );
$second_unresolved_dispatch = $GLOBALS['calendar_publication_state']['dispatches'][0] ?? array();
calendar_publication_assert( $unresolved_source_revision === ( $second_unresolved_dispatch['body']['source_revision'] ?? null ), 'Unresolved URL/path data changed the source revision instead of retaining a blank image identity.' );

// 5. A changed binding still updates the newly selected event ID.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$candidate = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1215 ) );
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1215, 'changed event binding' );
calendar_publication_assert( 1 === count( $GLOBALS['calendar_publication_state']['dispatches'] ) && 'PUT' === $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] && '/iarf-cal/v1/events/1215' === $GLOBALS['calendar_publication_state']['dispatches'][0]['route'], 'Changed binding did not update its selected event.' );
calendar_publication_assert_guard_precedes_provider( 'changed event binding' );

// 6. Enabling Calendar on a previously disabled item keeps the create path.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'publish_to_calendar' => 0 ) );
$candidate = calendar_publication_snapshot();
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 9001, 'Calendar enablement' );
calendar_publication_assert( 'POST' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Calendar enablement did not create an event.' );
calendar_publication_assert_guard_precedes_provider( 'Calendar enablement' );

// 7. Disabling Calendar on a bound published item keeps the delete path.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$candidate = calendar_publication_snapshot( array(), array( 'publish_to_calendar' => 0 ) );
$preview = $preview_service->preview_calendar_effects( 301, $candidate, $previous );
calendar_publication_assert( 'delete' === ( $preview[0]['action'] ?? '' ) && 1214 === ( $preview[0]['event_id'] ?? 0 ) && array() === $GLOBALS['calendar_publication_state']['dispatches'], 'Read-only planner did not predict Calendar disablement delete.' );
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 0, 'Calendar disablement' );
calendar_publication_assert( 1 === count( $GLOBALS['calendar_publication_state']['dispatches'] ) && 'DELETE' === $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] && '/iarf-cal/v1/events/1214' === $GLOBALS['calendar_publication_state']['dispatches'][0]['route'], 'Calendar disablement did not delete the bound event.' );
calendar_publication_assert_guard_precedes_provider( 'Calendar disablement' );
calendar_publication_reset();
$candidate = calendar_publication_snapshot( array(), array( 'publish_to_calendar' => 0 ) );
$preview = $preview_service->preview_calendar_effects( 301, $candidate );
calendar_publication_assert( 'disabled' === ( $preview[0]['action'] ?? '' ) && 0 === ( $preview[0]['event_id'] ?? -1 ), 'Read-only planner invented an event for disabled Calendar intent.' );

// 8. Missing old relationship data cannot authorize preservation.
calendar_publication_reset();
$previous = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
unset( $previous['syllabus_relationships'] );
$candidate = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'missing prior relationship field' );
calendar_publication_assert( 'PUT' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Missing prior relationship data incorrectly authorized preservation.' );

// 9. Missing old target Calendar data cannot authorize preservation.
calendar_publication_reset();
$previous = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
unset( $previous['syllabus'][0]['description'] );
$candidate = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'missing prior target field' );
calendar_publication_assert( 'PUT' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Missing prior target data incorrectly authorized preservation.' );

// 10. Duplicate old syllabus IDs cannot authorize preservation.
calendar_publication_reset();
$previous               = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$previous['syllabus'][] = calendar_publication_row( array( 'calendar_event_id' => 1214 ) );
$candidate              = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$result                 = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'duplicate prior syllabus identity' );
calendar_publication_assert( 'PUT' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Duplicate prior identities incorrectly authorized preservation.' );

// 11. A malformed old event identity cannot authorize preservation.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'calendar_event_id' => false ) );
$candidate = calendar_publication_snapshot();
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 9001, 'malformed prior event identity' );
calendar_publication_assert( 'POST' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'Malformed prior event identity incorrectly authorized preservation.' );

// 12. A previous item that is not top-level cannot preserve the candidate intent.
calendar_publication_reset();
$previous  = calendar_publication_snapshot( array(), array( 'parent_id' => 8 ) );
$candidate = calendar_publication_snapshot();
$result    = calendar_publication_reconcile( $previous, $candidate );
calendar_publication_assert_mapping( $result, 9001, 'prior item is not top-level' );
calendar_publication_assert( 'POST' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['method'] ?? '' ), 'A non-top-level prior item incorrectly authorized preservation.' );

// 13. The existing persisted-hash fast path remains active outside preservation.
calendar_publication_reset( array( '1214' => $initial_hash ) );
$candidate = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$result    = calendar_publication_reconcile( null, $candidate );
calendar_publication_assert_mapping( $result, 1214, 'persisted hash fast path' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['dispatches'], 'The existing matching-hash path dispatched Calendar.' );
calendar_publication_assert( array( array( 1214, 'iarf_lms_calendar_payload_hash_1214' ) ) === $GLOBALS['calendar_publication_state']['meta_reads'], 'The existing matching-hash path did not read the event hash.' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['meta_writes'] && array() === $GLOBALS['wpdb']->updates, 'The existing matching-hash path wrote metadata or the journal.' );

// 14. Compensation with no journal operations never dispatches Calendar.
calendar_publication_reset();
$service = new IARF_LMS_Course_Publication_Integration_Service(
	static function ( $course_id ) {
		return (object) calendar_publication_course( array( 'id' => (int) $course_id ) );
	}
);
$result  = $service->compensate_publication_integrations( 301, array(), array( 'integration_operations' => array() ), 'calendar_publication_guard' );
calendar_publication_assert( true === $result, 'Empty-journal compensation did not complete.' );
calendar_publication_assert( array() === $GLOBALS['calendar_publication_state']['dispatches'] && array() === $GLOBALS['calendar_publication_state']['trace'], 'Empty-journal compensation called Calendar or a lease guard.' );

// 15. Failed quiet schedule edit restores the prior event without a second announcement.
calendar_publication_reset();
$prior = calendar_publication_snapshot( array(), array( 'calendar_event_id' => 1214 ) );
$quiet_candidate = calendar_publication_snapshot(
	array(),
	array( 'calendar_event_id' => 1214, 'start_date' => '2026-10-09 14:00:00' ),
	array( 'publication_options' => array( 'zoom_policy' => 'required', 'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'inherit' ) ) )
);
$result = calendar_publication_reconcile( $prior, $quiet_candidate );
calendar_publication_assert_mapping( $result, 1214, 'failed quiet schedule edit' );
calendar_publication_assert( 'suppress' === ( $GLOBALS['calendar_publication_state']['dispatches'][0]['bound_policy']['announcements'] ?? '' ), 'Quiet schedule edit was not bound to its frozen policy.' );
calendar_publication_assert( null === IARF_LMS_Publication_Notification_Policy::bound_request_policy( $GLOBALS['calendar_publication_state']['dispatches'][0]['request'] ), 'Calendar dispatch leaked its trusted binding.' );
$GLOBALS['calendar_publication_state']['dispatches'] = array();
$GLOBALS['calendar_publication_state']['trace'] = array();
$GLOBALS['calendar_publication_state']['announcement_operations'] = 0;
$result['integration_operations'] = array( 'calendar:upsert:14' => array( 'status' => 'completed', 'before' => $prior['syllabus'][0] ) );
$service = new IARF_LMS_Course_Publication_Integration_Service( static function ( $course_id ) { return (object) calendar_publication_course( array( 'id' => (int) $course_id ) ); } );
$compensated = $service->compensate_publication_integrations( 301, $prior, $result, 'calendar_publication_guard' );
calendar_publication_assert( true === $compensated, 'Quiet schedule compensation failed.' );
calendar_publication_assert( 1 === count( $GLOBALS['calendar_publication_state']['dispatches'] ) && 'PUT' === $GLOBALS['calendar_publication_state']['dispatches'][0]['method'], 'Quiet schedule compensation did not restore the prior Calendar event once.' );
calendar_publication_assert( 'suppress' === $GLOBALS['calendar_publication_state']['dispatches'][0]['bound_policy']['announcements'] && 'inherit' === $GLOBALS['calendar_publication_state']['dispatches'][0]['bound_policy']['reminders'], 'Compensation did not independently suppress announcements while restoring prior reminder policy.' );
calendar_publication_assert( 0 === $GLOBALS['calendar_publication_state']['announcement_operations'], 'Quiet schedule compensation emitted an announcement operation.' );
calendar_publication_assert( null === IARF_LMS_Publication_Notification_Policy::bound_request_policy( $GLOBALS['calendar_publication_state']['dispatches'][0]['request'] ), 'Compensation dispatch leaked its trusted binding.' );

// 16. In-process trust is detached even when the dispatcher throws.
calendar_publication_reset();
$GLOBALS['calendar_publication_state']['throw_on_dispatch'] = true;
$throwing_request = new WP_REST_Request( 'PUT', '/iarf-cal/v1/events/1214' );
$dispatcher = new ReflectionMethod( IARF_LMS_Course_Publication_Integration_Service::class, 'dispatch_bound_calendar_request' );
try {
	$dispatcher->invoke( $service, $throwing_request, array( 'announcements' => 'suppress', 'reminders' => 'inherit' ) );
	calendar_publication_assert( false, 'Synthetic Calendar dispatch did not throw.' );
} catch ( RuntimeException $error ) {
	calendar_publication_assert( 'Synthetic Calendar dispatch failure.' === $error->getMessage(), 'Wrong synthetic dispatcher error.' );
}
calendar_publication_assert( null === IARF_LMS_Publication_Notification_Policy::bound_request_policy( $throwing_request ), 'Exceptional Calendar dispatch leaked its trusted binding.' );

// Grouped identity uses prior UTC schedules, including occurrences omitted by a candidate.
function calendar_publication_series(): array {
    $snapshot = calendar_publication_snapshot( [], [ 'calendar_event_id' => 1214, 'start_date' => null ] );
    $snapshot['syllabus'][] = calendar_publication_row( [ 'id' => 15, 'parent_id' => 14, 'title' => 'First', 'start_date' => '2026-10-08 14:00:00', 'calendar_event_id' => 0 ] );
    $snapshot['syllabus'][] = calendar_publication_row( [ 'id' => 16, 'parent_id' => 14, 'title' => 'Second', 'start_date' => '2026-10-09 14:00:00', 'calendar_event_id' => 0 ] );
    $snapshot['syllabus'][] = calendar_publication_row( [ 'id' => 20, 'title' => 'Other series', 'publish_to_calendar' => 0 ] );
    return $snapshot;
}
function calendar_publication_seed_series( array $snapshot ): void {
    $GLOBALS['wpdb']->calendar_rows[1214] = (object) [ 'id' => 1214, 'parent_id' => 0, 'event_type' => 'parent', 'source_type' => 'iarf_lms', 'source_id' => 301, 'source_sub_id' => 14 ];
    foreach ( [ 1 => 11, 2 => 12 ] as $index => $id ) {
        $row = $snapshot['syllabus'][$index];
        $GLOBALS['wpdb']->calendar_rows[$id] = (object) [ 'id' => $id, 'parent_id' => 1214, 'event_type' => 'session', 'source_type' => 'iarf_lms', 'source_id' => 301, 'source_sub_id' => 14, 'start_date' => $row['start_date'], 'end_date' => ( new DateTimeImmutable( $row['start_date'], new DateTimeZone( 'UTC' ) ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' ) ];
    }
}
calendar_publication_reset();
$series = calendar_publication_series();
calendar_publication_seed_series( $series );
$edited = $series;
$edited['syllabus'][1]['start_date'] = '2026-10-10 14:00:00';
$edited['syllabus'] = [ $edited['syllabus'][0], $edited['syllabus'][2], $edited['syllabus'][1], $edited['syllabus'][3] ];
$result = calendar_publication_reconcile( $series, $edited );
calendar_publication_assert_mapping( $result, 1214, 'legacy reschedule and reorder' );
$body = $GLOBALS['calendar_publication_state']['dispatches'][0]['body'];
calendar_publication_assert( [ 12, 11 ] === array_column( $body['sessions'], 'id' ) && [ 16, 15 ] === array_column( $body['sessions'], 'source_sub_id' ), 'Legacy adoption followed candidate order/date instead of prior occurrence identity.' );
calendar_publication_assert( ! isset( $body['start_date'] ) && 'Published course: Published session' === $body['title'], 'TBA parent lost grouped schedule or complete title context.' );
$hasher = new ReflectionMethod( $service, 'get_calendar_payload_hash' );
$with_provider_ids = $body;
$with_provider_ids['sessions'][0]['id'] = 9999;
calendar_publication_assert( $hasher->invoke( $service, $body ) === $hasher->invoke( $service, $with_provider_ids ), 'Provider child IDs contaminated semantic hash.' );
$with_provider_ids['sessions'][0]['source_sub_id'] = 9998;
calendar_publication_assert( $hasher->invoke( $service, $body ) !== $hasher->invoke( $service, $with_provider_ids ), 'Occurrence identity was removed from semantic hash.' );
$GLOBALS['calendar_publication_state']['dispatches'] = [];
$result['integration_operations'] = [ 'calendar:upsert:14' => [ 'status' => 'completed', 'before' => $series['syllabus'][0] ] ];
$restored = $service->compensate_publication_integrations( 301, $series, $result, 'calendar_publication_guard' );
calendar_publication_assert( true === $restored, 'Series compensation failed.' );
$body = $GLOBALS['calendar_publication_state']['dispatches'][0]['body'];
calendar_publication_assert( 2 === count( $body['sessions'] ) && [ 11, 12 ] === array_column( $body['sessions'], 'id' ) && 'Published course: Published session' === $body['title'], 'Compensation omitted occurrence or other parent title context.' );
foreach ( $GLOBALS['wpdb']->updates as $write ) if ( 'wp_iarf_lms_syllabus' === $write[0] ) calendar_publication_assert( 14 === $write[2]['id'], 'Compensation rewrote an unaffected row.' );
calendar_publication_assert( 'suppress' === $GLOBALS['calendar_publication_state']['dispatches'][0]['bound_policy']['announcements'], 'Compensation announced a restoration.' );

// A grouped no-op does not retrofit identities or consult live Calendar rows.
calendar_publication_reset();
$result = calendar_publication_reconcile( $series, $series );
calendar_publication_assert_mapping( $result, 1214, 'TBA grouped no-op' );
calendar_publication_assert( [] === $GLOBALS['calendar_publication_state']['dispatches'] && [] === $GLOBALS['wpdb']->reads, 'Grouped no-op read or wrote live identities.' );

foreach ( [ 'duplicate_binding', 'ambiguous_legacy', 'unmapped_legacy', 'foreign_child', 'foreign_parent', 'missing_parent' ] as $case ) {
    calendar_publication_reset();
    calendar_publication_seed_series( $series );
    $baseline = $series;
    if ( 'duplicate_binding' === $case ) foreach ( [ 11, 12 ] as $id ) $GLOBALS['wpdb']->calendar_rows[$id]->source_sub_id = 15;
    if ( 'ambiguous_legacy' === $case ) $baseline['syllabus'][2]['start_date'] = $baseline['syllabus'][1]['start_date'];
    if ( 'unmapped_legacy' === $case ) $GLOBALS['wpdb']->calendar_rows[11]->start_date = '2026-10-01 00:00:00';
    if ( 'foreign_child' === $case ) $GLOBALS['wpdb']->calendar_rows[11]->source_id = 999;
    if ( 'foreign_parent' === $case ) $GLOBALS['wpdb']->calendar_rows[1214]->source_sub_id = 999;
    if ( 'missing_parent' === $case ) unset( $GLOBALS['wpdb']->calendar_rows[1214] );
    $preview = $preview_service->preview_calendar_effects( 301, $edited, $baseline );
    calendar_publication_assert( is_wp_error( $preview ) && 'calendar_session_identity_conflict' === $preview->get_error_code(), $case . ' was accepted by preview.' );
    $result = calendar_publication_reconcile( $baseline, $edited );
    calendar_publication_assert( is_wp_error( $result ) && [] === $GLOBALS['calendar_publication_state']['dispatches'] && [] === $GLOBALS['wpdb']->updates, $case . ' dispatched or rewrote pointers.' );
}
calendar_publication_reset();
calendar_publication_seed_series( $series );
$removed = $series;
unset( $removed['syllabus'][2] );
$result = calendar_publication_reconcile( $series, $removed );
calendar_publication_assert_mapping( $result, 1214, 'deliberate occurrence removal' );
calendar_publication_assert( [ 11 ] === array_column( $GLOBALS['calendar_publication_state']['dispatches'][0]['body']['sessions'], 'id' ), 'Removal recreated retained occurrence or included removed occurrence.' );

// Already-bound rows survive a new schedule without needing legacy date matching.
calendar_publication_reset();
calendar_publication_seed_series( $series );
$GLOBALS['wpdb']->calendar_rows[11]->source_sub_id = 15;
$GLOBALS['wpdb']->calendar_rows[12]->source_sub_id = 16;
$GLOBALS['wpdb']->calendar_rows[11]->start_date = '2026-10-11 14:00:00';
$result = calendar_publication_reconcile( $series, $edited );
calendar_publication_assert_mapping( $result, 1214, 'explicit occurrence binding' );
calendar_publication_assert( [ 12, 11 ] === array_column( $GLOBALS['calendar_publication_state']['dispatches'][0]['body']['sessions'], 'id' ), 'Explicit bindings reverted to schedule matching.' );
$GLOBALS['wpdb']->calendar_rows[13] = (object) [ 'id' => 13, 'parent_id' => 1214, 'event_type' => 'session', 'source_type' => 'iarf_lms', 'source_id' => 301, 'source_sub_id' => 17, 'start_date' => '2026-10-12 14:00:00', 'end_date' => '2026-10-12 15:00:00' ];
$result['integration_operations'] = [ 'calendar:upsert:14' => [ 'status' => 'completed', 'before' => $series['syllabus'][0] ] ];
$GLOBALS['calendar_publication_state']['dispatches'] = [];
$restored = $service->compensate_publication_integrations( 301, $series, $result, 'calendar_publication_guard' );
calendar_publication_assert( true === $restored && [ 11, 12 ] === array_column( $GLOBALS['calendar_publication_state']['dispatches'][0]['body']['sessions'], 'id' ), 'Compensation did not deliberately omit candidate-created bound occurrence.' );

// Journal-only fallback cannot reconstruct a series without its occurrences.
foreach ( [ null, '2026-10-08 14:00:00' ] as $parent_date ) {
    calendar_publication_reset();
    calendar_publication_seed_series( $series );
    $before = $series['syllabus'][0];
    $before['start_date'] = $parent_date;
    $state = [ 'integration_operations' => [ 'calendar:upsert:14' => [ 'status' => 'completed', 'before' => $before, 'before_course' => $series['course'] ] ] ];
    $restored = $service->compensate_publication_integrations( 301, null, $state, 'calendar_publication_guard' );
    calendar_publication_assert( is_wp_error( $restored ) && [] === $GLOBALS['calendar_publication_state']['dispatches'] && [] === $GLOBALS['wpdb']->updates, 'Incomplete journal restoration invented a schedule or wrote pointers.' );
}
echo "Calendar publication preservation test passed (16 original cases and grouped identity scenarios).\n";
