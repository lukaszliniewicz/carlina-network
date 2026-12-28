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
    public function __construct( $data ) { $this->data = $data; }
    public function get_data() { return $this->data; }
}

class Syllabus_Test_Request implements ArrayAccess {
    private array $route;
    private array $json;
    public function __construct( int $course_id, array $json ) {
        $this->route = [ 'id' => $course_id ];
        $this->json = $json;
    }
    public function get_json_params() { return $this->json; }
    public function offsetExists( $offset ): bool { return isset( $this->route[ $offset ] ); }
    public function offsetGet( $offset ): mixed { return $this->route[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->route[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->route[ $offset ] ); }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function get_current_user_id() { return 7; }
function current_user_can( $capability ) { return $capability === 'manage_options'; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }

class IARF_LMS_Enrollment_Service {}
class IARF_LMS_Zoom_Service {}
class IARF_LMS_Library_Sync_Service {}
class IARF_LMS_Contributor_Service {
    public static function public_roles() { return [ 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor' ]; }
}

class IARF_Course_Service {
    public static int $updates = 0;
    public static array $snapshot = [];
    public function get_syllabus_write_snapshot( $course_id ) { return self::$snapshot; }
    public function get_course_record( $course_id ) { return (object) [ 'id' => (int) $course_id, 'content_revision' => 8 ]; }
    public function update_syllabus( $course_id, $items, $materials, $expected_revision = null ) { self::$updates++; return true; }
    public function get_syllabus_warnings() { return []; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function assert_syllabus( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS syllabus contract test failed: {$message}\n" );
        exit( 1 );
    }
}

$existing_items = [
    [
        'id' => 10,
        'course_id' => 55,
        'parent_id' => 0,
        'title' => 'Session One',
        'description' => 'Original',
        'start_date' => '2026-09-01 16:00:00',
        'duration_minutes' => 60,
        'zoom_meeting_id' => '9988',
        'zoom_join_url' => 'https://zoom.example/9988',
        'zoom_passcode' => 'private',
        'publish_to_calendar' => 1,
        'calendar_event_id' => 90,
        'library_sync_mode' => 'owned',
        'contributors' => [ [ 'library_author_id' => 141, 'role' => 'leader', 'display_name' => '', 'sort_order' => 0 ] ],
    ],
    [
        'id' => 11,
        'course_id' => 55,
        'parent_id' => 10,
        'title' => 'Occurrence',
        'description' => '',
        'start_date' => '2026-09-08 16:00:00',
        'duration_minutes' => 60,
        'publish_to_calendar' => 0,
        'calendar_event_id' => 0,
        'library_sync_mode' => 'owned',
    ],
    [
        'id' => 12,
        'course_id' => 55,
        'parent_id' => 0,
        'title' => 'Omitted Session',
        'description' => '',
        'start_date' => null,
        'duration_minutes' => 60,
        'calendar_event_id' => 91,
        'library_item_id' => 200,
        'library_sync_mode' => 'owned',
    ],
];
$course_materials              = array(
	array(
		'id'                => 300,
		'course_id'         => 55,
		'syllabus_id'       => 0,
		'library_item_id'   => 0,
		'library_sync_mode' => 'owned',
		'url'               => 'https://example.org/old',
	),
);
$attachments                   = array_merge(
	$course_materials,
	array(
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
	)
);
IARF_Course_Service::$snapshot = [
    'items' => $existing_items,
    'course_materials' => $course_materials,
    'revision_attachments' => $attachments,
];

$schema = IARF_LMS_Syllabus_Contract::replacement_args();
assert_syllabus( isset( $schema['items']['items']['properties']['start_time'] ), 'nested item schema is missing start_time' );
assert_syllabus( isset( $schema['items']['items']['properties']['occurrences']['items']['properties']['duration'] ), 'nested occurrence schema is missing duration' );
assert_syllabus( isset( $schema['items']['items']['properties']['contributors']['items']['properties']['library_author_id'] ), 'session contributor schema is missing canonical Library author IDs' );
assert_syllabus( str_contains( $schema['items']['description'], 'focused item PATCH routes' ), 'replacement schema does not direct small edits to focused PATCH routes' );
assert_syllabus( isset( $schema['course_materials']['items']['properties']['library_item_id'] ), 'attachment schema is missing library_item_id' );
$patch_schema = IARF_LMS_Syllabus_Contract::patch_args( true );
assert_syllabus( isset( $patch_schema['generate_zoom'] ) && empty( $patch_schema['changes']['required'] ), 'single-item PATCH does not expose direct writable fields with an optional envelope' );
$retired_item_media_fields       = array( 'file_version_id', 'subtitle_version_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'subtitle_language', 'is_encrypted', 'original_filename', 'youtube_id' );
$retired_attachment_media_fields = array( 'file_version_id', 'gdrive_file_id', 'is_encrypted', 'original_filename' );
$media_replacement_hint          = 'Media is managed by the canonical media authoring commands.';
$item_properties                 = IARF_LMS_Syllabus_Contract::item_schema( false )['properties'];
$attachment_properties           = IARF_LMS_Syllabus_Contract::attachment_schema()['properties'];
foreach ( $retired_item_media_fields as $field ) {
	assert_syllabus( ! empty( $item_properties[ $field ]['readOnly'] ), "item schema does not expose {$field} as read-only" );
	assert_syllabus( ! array_key_exists( $field, $patch_schema ), "single-item PATCH schema exposes retired {$field}" );
}
foreach ( $retired_attachment_media_fields as $field ) {
	assert_syllabus( ! empty( $attachment_properties[ $field ]['readOnly'] ), "attachment schema does not expose {$field} as read-only" );
}
assert_syllabus( ! empty( $item_properties['subtitle_filename']['readOnly'] ), 'subtitle_filename is not projected as read-only' );
assert_syllabus( 'Subtitle metadata is managed by the canonical media authoring commands.' === substr( $item_properties['subtitle_filename']['description'] ?? '', strlen( 'Read-only: ' ) ), 'subtitle_filename replacement hint is outdated' );
assert_syllabus( IARF_LMS_Syllabus_Contract::database_datetime_to_iso( '2026-07-18 17:00:00' ) === '2026-07-18T17:00:00Z', 'database timestamp was not exposed as explicit UTC' );
assert_syllabus( IARF_LMS_Syllabus_Contract::database_datetime_to_local_iso( '2026-07-18 17:00:00', 'Europe/Berlin' ) === '2026-07-18T19:00:00+02:00', 'UTC instant was not rendered correctly in the course timezone' );
$time_contract = IARF_LMS_Syllabus_Contract::response_time_contract( 'Europe/Berlin' );
assert_syllabus( $time_contract['canonical_field'] === 'start_time' && $time_contract['canonical_timezone'] === 'UTC', 'response time contract does not identify canonical UTC' );
assert_syllabus( $time_contract['display_timezone'] === 'Europe/Berlin' && $time_contract['legacy_field_deprecated'] === true, 'response time contract does not distinguish local display from legacy storage' );

$payload = [
    'items' => [ [
        'id' => 10,
        'title' => 'Session One Rescheduled',
        'description' => 'Original',
        'start_time' => '2026-09-02T18:00:00+02:00',
        'duration' => 90,
        'generate_zoom' => true,
        'zoom_meeting_id' => '9988',
        'publish_to_calendar' => true,
        'notify_changes' => true,
        'contributors' => [
            [ 'library_author_id' => 171, 'role' => 'leader', 'display_name' => '' ],
            [ 'library_author_id' => 172, 'role' => 'leader', 'display_name' => '' ],
        ],
        'occurrences' => [ [
            'id' => 11,
            'title' => 'Occurrence',
            'start_time' => '2026-09-08T16:00:00Z',
            'duration' => 60,
            'generate_zoom' => false,
            'publish_to_calendar' => false,
        ] ],
    ], [
        'title' => 'Replacement Session',
        'start_time' => '2026-09-09T16:00:00Z',
        'duration' => 60,
        'generate_zoom' => false,
        'publish_to_calendar' => false,
    ] ],
    'course_materials' => [ [
        'library_item_id' => 0,
        'url' => 'https://example.org/handbook',
        'title' => 'Handbook',
    ] ],
];

$validated = IARF_LMS_Syllabus_Contract::validate_replacement( $payload, $existing_items );
assert_syllabus( ! is_wp_error( $validated ), 'canonical replacement was rejected' );
assert_syllabus( $validated['items'][0]['start_time'] === '2026-09-02T16:00:00Z', 'timezone offset was not normalized to UTC' );
assert_syllabus( $validated['items'][0]['contributors'][1]['sort_order'] === 1, 'session contributor order was not normalized from array order' );

$unknown_item_field                                = $payload;
$unknown_item_field['items'][0]['unrelated_field'] = 'ignored';
$validation_result                                 = IARF_LMS_Syllabus_Contract::validate_replacement( $unknown_item_field, $existing_items );
assert_syllabus( is_wp_error( $validation_result ) && 'unknown_syllabus_field' === $validation_result->get_error_code(), 'unrelated item field no longer follows the unknown-field error path' );
$unknown_attachment_field = $payload;
$unknown_attachment_field['course_materials'][0]['unrelated_field'] = 'ignored';
$validation_result = IARF_LMS_Syllabus_Contract::validate_replacement( $unknown_attachment_field, $existing_items );
assert_syllabus( is_wp_error( $validation_result ) && 'unknown_attachment_field' === $validation_result->get_error_code(), 'unrelated attachment field no longer follows the unknown-field error path' );

$invalid_duration_type                         = $payload;
$invalid_duration_type['items'][0]['duration'] = '90';
$validation_result                             = IARF_LMS_Syllabus_Contract::validate_replacement( $invalid_duration_type, $existing_items );
assert_syllabus( is_wp_error( $validation_result ) && 'invalid_syllabus_integer' === $validation_result->get_error_code() && 'duration must be an integer.' === $validation_result->get_error_message(), 'duration integer error changed' );
$invalid_duration_range                         = $payload;
$invalid_duration_range['items'][0]['duration'] = 1441;
$validation_result                              = IARF_LMS_Syllabus_Contract::validate_replacement( $invalid_duration_range, $existing_items );
assert_syllabus( is_wp_error( $validation_result ) && 'invalid_syllabus_duration' === $validation_result->get_error_code() && 'duration must be between 1 and 1440 minutes.' === $validation_result->get_error_message(), 'duration range error changed' );

$preview = IARF_LMS_Syllabus_Contract::build_preview( $validated, $existing_items, $course_materials, $attachments );
assert_syllabus( $preview['dry_run'] === true && $preview['mode'] === 'replace', 'preview metadata is incorrect' );
assert_syllabus( $preview['summary']['create'] === 1, 'preview did not identify the new session' );
assert_syllabus( $preview['summary']['delete'] === 1 && $preview['changes']['delete'][0]['id'] === 12, 'preview did not identify the omitted session' );
assert_syllabus( in_array( 'start_time', $preview['changes']['update'][0]['changed_fields'], true ), 'preview did not identify the reschedule' );
assert_syllabus( in_array( 'contributors', $preview['changes']['update'][0]['changed_fields'], true ), 'preview did not identify the contributor replacement' );
assert_syllabus( $preview['external_effects']['zoom_update'] === 1, 'preview did not identify the Zoom reschedule' );
assert_syllabus( strlen( $preview['current_revision'] ) === 64, 'preview revision is invalid' );

$read_only = $payload;
$read_only['items'][0]['start_date'] = '2026-09-02 16:00:00';
$error = IARF_LMS_Syllabus_Contract::validate_replacement( $read_only, $existing_items );
assert_syllabus( is_wp_error( $error ) && $error->get_error_code() === 'read_only_syllabus_field', 'GET-only start_date was not rejected' );
assert_syllabus( $error->get_error_data()['path'] === '/items/0/start_date', 'read-only error did not identify its exact JSON pointer' );
assert_syllabus( $error->get_error_data()['legacy_path'] === 'items[0].start_date', 'read-only error did not retain its legacy diagnostic path' );

$read_only_local = $payload;
$read_only_local['items'][0]['start_time_local'] = '2026-09-02T18:00:00+02:00';
$error = IARF_LMS_Syllabus_Contract::validate_replacement( $read_only_local, $existing_items );
assert_syllabus( is_wp_error( $error ) && $error->get_error_code() === 'read_only_syllabus_field', 'display-only start_time_local was not rejected' );

$read_only_effective_people = $payload;
$read_only_effective_people['items'][0]['effective_contributors'] = [];
$error = IARF_LMS_Syllabus_Contract::validate_replacement( $read_only_effective_people, $existing_items );
assert_syllabus( is_wp_error( $error ) && $error->get_error_code() === 'read_only_syllabus_field', 'resolved effective contributors were not marked read-only' );

$legacy_media_input                                = $payload;
$legacy_media_input['items'][0]['file_version_id'] = 999;
$validation_result                                 = IARF_LMS_Syllabus_Contract::validate_replacement( $legacy_media_input, $existing_items );
assert_syllabus( is_wp_error( $validation_result ) && $validation_result->get_error_code() === 'read_only_syllabus_field', 'flat file_version_id input remains accepted instead of read-only' );

foreach ( $retired_item_media_fields as $field ) {
	$media_input_value = 'is_encrypted' === $field ? false : 91;
	foreach ( array( 10, 11 ) as $route_id ) {
		$patch_inputs = array(
			array(
				'params'   => array(
					'expected_revision' => 8,
					$field              => $media_input_value,
				),
				'route_id' => $route_id,
				'path'     => "/{$field}",
			),
			array(
				'params'   => array(
					'expected_revision' => 8,
					'changes'           => array( $field => $media_input_value ),
				),
				'route_id' => $route_id,
				'path'     => "/changes/{$field}",
			),
			array(
				'params'   => array(
					'expected_revision' => 8,
					'patches'           => array(
						array(
							'id'      => $route_id,
							'changes' => array( $field => $media_input_value ),
						),
					),
				),
				'route_id' => 0,
				'path'     => "/patches/0/changes/{$field}",
			),
		);
		foreach ( $patch_inputs as $patch_input ) {
			$validation_result = IARF_LMS_Syllabus_Contract::build_patch_replacement( $patch_input['params'], $existing_items, $attachments, $patch_input['route_id'] );
			assert_syllabus(
				is_wp_error( $validation_result )
					&& 'read_only_syllabus_field' === $validation_result->get_error_code()
					&& $patch_input['path'] === $validation_result->get_error_data()['path']
					&& str_contains( $validation_result->get_error_message(), $media_replacement_hint ),
				"PATCH did not return read-only guidance for {$field} on stored item {$route_id}"
			);
		}
	}
}

foreach ( $retired_item_media_fields as $field ) {
	$media_input_value = 'is_encrypted' === $field ? false : 91;
	foreach ( array( 'item', 'occurrence' ) as $level ) {
		$candidate = $payload;
		if ( 'item' === $level ) {
			$candidate['items'][0][ $field ] = $media_input_value;
			$expected_path                   = "/items/0/{$field}";
		} else {
			$candidate['items'][0]['occurrences'][0][ $field ] = $media_input_value;
			$expected_path                                     = "/items/0/occurrences/0/{$field}";
		}
		$validation_result = IARF_LMS_Syllabus_Contract::validate_replacement( $candidate, $existing_items );
		assert_syllabus(
			is_wp_error( $validation_result )
				&& 'read_only_syllabus_field' === $validation_result->get_error_code()
				&& $expected_path === $validation_result->get_error_data()['path']
				&& $media_replacement_hint === $validation_result->get_error_data()['replacement_hint'],
			"replacement accepted retired item media field {$field} at {$level} level"
		);
	}
}

foreach ( $retired_attachment_media_fields as $field ) {
	$media_input_value = 'is_encrypted' === $field ? false : 91;
	foreach ( array( 'item_material', 'occurrence_material', 'course_material' ) as $scope ) {
		$candidate = $payload;
		if ( 'item_material' === $scope ) {
			$candidate['items'][0]['attachments'] = array( array( $field => $media_input_value ) );
			$expected_path                        = "/items/0/attachments/0/{$field}";
		} elseif ( 'occurrence_material' === $scope ) {
			$candidate['items'][0]['occurrences'][0]['attachments'] = array( array( $field => $media_input_value ) );
			$expected_path = "/items/0/occurrences/0/attachments/0/{$field}";
		} else {
			$candidate['course_materials'][0][ $field ] = $media_input_value;
			$expected_path                              = "/course_materials/0/{$field}";
		}
		$validation_result = IARF_LMS_Syllabus_Contract::validate_replacement( $candidate, $existing_items );
		assert_syllabus(
			is_wp_error( $validation_result )
				&& 'read_only_attachment_field' === $validation_result->get_error_code()
				&& $expected_path === $validation_result->get_error_data()['path']
				&& $media_replacement_hint === $validation_result->get_error_data()['replacement_hint'],
			"replacement accepted retired attachment media field {$field} in {$scope}"
		);
	}
}

$read_only_attachment = $payload;
$read_only_attachment['course_materials'][0]['id'] = 300;
$stable_attachment = IARF_LMS_Syllabus_Contract::validate_replacement( $read_only_attachment, $existing_items );
assert_syllabus( ! is_wp_error( $stable_attachment ) && $stable_attachment['course_materials'][0]['id'] === 300, 'stable attachment identity was not preserved' );

$foreign = $payload;
$foreign['items'][0]['id'] = 999;
$error = IARF_LMS_Syllabus_Contract::validate_replacement( $foreign, $existing_items );
assert_syllabus( is_wp_error( $error ) && $error->get_error_code() === 'foreign_syllabus_id', 'foreign syllabus ID was not rejected' );

$duplicate_contributor = $payload;
$duplicate_contributor['items'][0]['contributors'][] = [ 'library_author_id' => 171, 'role' => 'leader' ];
$error = IARF_LMS_Syllabus_Contract::validate_replacement( $duplicate_contributor, $existing_items );
assert_syllabus( is_wp_error( $error ) && $error->get_error_code() === 'duplicate_session_contributor', 'duplicate session author/role was not rejected' );

$writable = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing_items, $attachments );
assert_syllabus( count( $writable['items'] ) === 2 && count( $writable['items'][0]['occurrences'] ) === 1, 'focused edit snapshot did not preserve the complete nested syllabus tree' );
assert_syllabus( $writable['items'][0]['attachments'][0]['id'] === 301, 'focused edit snapshot did not preserve item-local attachments' );
assert_syllabus( $writable['course_materials'][0]['id'] === 300, 'focused edit snapshot did not preserve course materials' );

$legacy_rows = $existing_items;
foreach ( $legacy_rows as &$legacy_row ) {
	foreach ( $retired_item_media_fields as $field ) {
		$legacy_row[ $field ] = 81;
	}
}
unset( $legacy_row );
$legacy_attachment_rows = $attachments;
foreach ( $legacy_attachment_rows as &$legacy_attachment ) {
	foreach ( $retired_attachment_media_fields as $field ) {
		$legacy_attachment[ $field ] = 82;
	}
}
unset( $legacy_attachment );
$legacy_attachment_rows[]  = array_merge(
	array(
		'id'                => 302,
		'course_id'         => 55,
		'syllabus_id'       => 11,
		'library_item_id'   => 202,
		'library_sync_mode' => 'owned',
		'sort_order'        => 0,
		'url'               => '',
		'title'             => 'Occurrence reading',
	),
	array_fill_keys( $retired_attachment_media_fields, 83 )
);
$legacy_writable           = IARF_LMS_Syllabus_Contract::writable_snapshot( $legacy_rows, $legacy_attachment_rows );
$legacy_projection_targets = array(
	$legacy_writable['items'][0],
	$legacy_writable['items'][0]['occurrences'][0],
	$legacy_writable['items'][0]['attachments'][0],
	$legacy_writable['items'][0]['occurrences'][0]['attachments'][0],
	$legacy_writable['course_materials'][0],
);
foreach ( $legacy_projection_targets as $projection ) {
	foreach ( array_merge( $retired_item_media_fields, $retired_attachment_media_fields ) as $field ) {
		assert_syllabus( ! array_key_exists( $field, $projection ), "writable snapshot retained ineffective media input {$field}" );
	}
}
$legacy_metadata_replacement = IARF_LMS_Syllabus_Contract::validate_replacement(
	array(
		'items'            => $legacy_writable['items'],
		'course_materials' => $legacy_writable['course_materials'],
	),
	$legacy_rows,
	$legacy_attachment_rows
);
assert_syllabus( ! is_wp_error( $legacy_metadata_replacement ), 'metadata replacement built from a legacy-mirror snapshot was rejected' );
$legacy_title_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	array(
		'expected_revision' => 8,
		'title'             => 'Legacy mirrors preserved',
	),
	$legacy_rows,
	$legacy_attachment_rows,
	10
);
assert_syllabus( ! is_wp_error( $legacy_title_patch ) && 'Legacy mirrors preserved' === $legacy_title_patch['items'][0]['title'], 'title-only PATCH failed with legacy mirrors in stored rows' );
assert_syllabus( ! array_key_exists( 'file_version_id', $legacy_title_patch['items'][0] ) && ! array_key_exists( 'file_version_id', $legacy_title_patch['course_materials'][0] ), 'title-only PATCH reconstructed ineffective media inputs' );

$editable_metadata                             = $payload;
$editable_metadata['items'][0]['attachments']  = array(
	array(
		'library_item_id'  => 0,
		'url'              => 'https://example.org/alternative',
		'title'            => 'External alternative',
		'document_options' => array(
			array(
				'library_item_id'     => 901,
				'version_ids'         => array( 902 ),
				'preferred_languages' => array( 'fr' ),
				'label'               => 'French',
				'suitability'         => 'complete',
			),
		),
	),
);
$editable_metadata['items'][0]['contributors'] = array(
	array(
		'library_author_id' => 171,
		'role'              => 'leader',
	),
);
$editable_result                               = IARF_LMS_Syllabus_Contract::validate_replacement( $editable_metadata, $existing_items );
assert_syllabus( ! is_wp_error( $editable_result ), 'editable external links, document options, or contributor assignment were rejected' );

$direct_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'generate_zoom' => false,
    'expected_revision' => 8,
    'expected_syllabus_revision' => IARF_LMS_Syllabus_Contract::revision( $existing_items, $attachments ),
], $existing_items, $attachments, 10 );
assert_syllabus( ! is_wp_error( $direct_patch ) && $direct_patch['mode'] === 'patch', 'direct single-item PATCH was rejected' );
assert_syllabus( count( $direct_patch['items'] ) === 2 && count( $direct_patch['items'][0]['occurrences'] ) === 1, 'single-item PATCH dropped untouched sessions or occurrences' );
assert_syllabus( $direct_patch['items'][0]['generate_zoom'] === false && $direct_patch['items'][1]['id'] === 12, 'single-item PATCH did not isolate the requested change' );
assert_syllabus( $direct_patch['items'][0]['attachments'][0]['id'] === 301 && $direct_patch['course_materials'][0]['id'] === 300, 'single-item PATCH dropped untouched attachments' );
$patch_preview = IARF_LMS_Syllabus_Contract::build_preview( $direct_patch, $existing_items, $course_materials, $attachments );
assert_syllabus( $patch_preview['summary']['create'] === 0 && $patch_preview['summary']['delete'] === 0 && $patch_preview['summary']['update'] === 1, 'single-item PATCH preview reported unrelated mutations' );
assert_syllabus( $patch_preview['changes']['update'][0]['changed_fields'] === [ 'generate_zoom' ], 'single-item PATCH preview did not normalize unchanged nested records' );

$no_op_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'expected_revision' => 8,
], $existing_items, $attachments, 10 );
assert_syllabus(
    ! is_wp_error( $no_op_patch ),
    'empty direct PATCH was not normalized as a no-op'
        . ( is_wp_error( $no_op_patch ) ? ': ' . $no_op_patch->get_error_code() . ' — ' . $no_op_patch->get_error_message() : '' )
);
$no_op_preview = IARF_LMS_Syllabus_Contract::build_preview( $no_op_patch, $existing_items, $course_materials, $attachments );
assert_syllabus( $no_op_preview['summary']['update'] === 0 && $no_op_preview['summary']['delete'] === 0, 'empty direct PATCH produced phantom changes' );

$attachment_only_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'expected_revision' => 8,
    'attachments' => [
        [ 'id' => 301, 'library_item_id' => 201, 'url' => '', 'title' => 'Session reading' ],
        [ 'library_item_id' => 0, 'url' => 'https://example.org/new-reading', 'title' => 'New reading' ],
    ],
], $existing_items, $attachments, 10 );
assert_syllabus( ! is_wp_error( $attachment_only_patch ), 'attachment-only PATCH was rejected' );
$attachment_only_preview = IARF_LMS_Syllabus_Contract::build_preview( $attachment_only_patch, $existing_items, $course_materials, $attachments );
assert_syllabus( $attachment_only_preview['changes']['update'][0]['changed_fields'] === [ 'attachments' ], 'attachment-only PATCH reported unrelated changed fields' );
assert_syllabus( $attachment_only_preview['external_effects']['calendar_update'] === 0, 'attachment-only PATCH forecast a Calendar update' );
assert_syllabus( $attachment_only_preview['external_effects']['zoom_update'] === 0, 'attachment-only PATCH forecast a Zoom update' );

$bulk_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'expected_revision' => 8,
    'patches' => [
        [ 'id' => 10, 'changes' => [ 'duration' => 75 ] ],
        [ 'id' => 11, 'changes' => [ 'title' => 'Occurrence revised' ] ],
    ],
], $existing_items, $attachments );
assert_syllabus( ! is_wp_error( $bulk_patch ) && $bulk_patch['patched_ids'] === [ 10, 11 ], 'atomic bulk item PATCH was rejected' );
assert_syllabus( $bulk_patch['items'][0]['duration'] === 75 && $bulk_patch['items'][0]['occurrences'][0]['title'] === 'Occurrence revised', 'bulk PATCH did not update both targeted levels' );

$direct_read_only = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'expected_revision' => 8,
    'start_date' => '2026-09-02 16:00:00',
], $existing_items, $attachments, 10 );
assert_syllabus( is_wp_error( $direct_read_only ) && $direct_read_only->get_error_data()['path'] === '/start_date', 'direct PATCH read-only error did not return the request JSON pointer' );

$ambiguous_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
    'expected_revision' => 8,
    'generate_zoom' => false,
    'changes' => [ 'duration' => 75 ],
], $existing_items, $attachments, 10 );
assert_syllabus( is_wp_error( $ambiguous_patch ) && $ambiguous_patch->get_error_code() === 'ambiguous_syllabus_patch', 'ambiguous direct/enveloped PATCH was accepted' );

// Reordering is a change of its own: previews report the moved siblings.
$reorder_rows = [];
foreach ( [ 10 => 'Alpha', 12 => 'Beta', 13 => 'Gamma', 14 => 'Delta' ] as $row_id => $row_title ) {
    $reorder_rows[] = [
        'id' => $row_id, 'course_id' => 55, 'parent_id' => 0, 'sort_order' => count( $reorder_rows ),
        'title' => $row_title, 'description' => '', 'start_date' => null, 'duration_minutes' => 60,
        'publish_to_calendar' => 0, 'library_sync_mode' => 'owned',
    ];
}
foreach ( [ 30 => 'First repeat', 31 => 'Second repeat', 32 => 'Third repeat' ] as $row_id => $row_title ) {
    $reorder_rows[] = [
        'id' => $row_id, 'course_id' => 55, 'parent_id' => 10, 'sort_order' => $row_id - 30,
        'title' => $row_title, 'description' => '', 'start_date' => null, 'duration_minutes' => 60,
        'publish_to_calendar' => 0, 'library_sync_mode' => 'owned',
    ];
}
$reorder_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $reorder_rows, [] );
$order_items = static function( array $items, array $order, array $occurrence_orders = [] ) {
    $by_id = [];
    foreach ( $items as $item ) $by_id[ (int) $item['id'] ] = $item;
    $ordered = [];
    foreach ( $order as $id ) $ordered[] = $by_id[ $id ];
    foreach ( $ordered as &$item ) {
        $session_id = (int) $item['id'];
        if ( ! isset( $occurrence_orders[ $session_id ] ) ) continue;
        $by_occurrence = [];
        foreach ( (array) ( $item['occurrences'] ?? [] ) as $occurrence ) $by_occurrence[ (int) $occurrence['id'] ] = $occurrence;
        $item['occurrences'] = array_map( static function( $occurrence_id ) use ( $by_occurrence ) {
            return $by_occurrence[ $occurrence_id ];
        }, $occurrence_orders[ $session_id ] );
    }
    unset( $item );
    return $ordered;
};
$reorder_preview_for = static function( array $items ) use ( $reorder_rows ) {
    $validated = IARF_LMS_Syllabus_Contract::validate_replacement( [ 'items' => $items, 'course_materials' => [] ], $reorder_rows, [] );
    assert_syllabus( ! is_wp_error( $validated ), 'reorder fixture items must validate' . ( is_wp_error( $validated ) ? ': ' . $validated->get_error_code() : '' ) );
    return IARF_LMS_Syllabus_Contract::build_preview( $validated, $reorder_rows, [], [] );
};

$swap_preview = $reorder_preview_for( $order_items( $reorder_snapshot['items'], [ 10, 13, 12, 14 ] ) );
assert_syllabus( 1 === $swap_preview['summary']['update'] && 1 === $swap_preview['summary']['reordered'], 'adjacent swap must report one moved item and one update' );
assert_syllabus( true === $swap_preview['summary']['order_changed'], 'adjacent swap must set order_changed' );
assert_syllabus( 13 === $swap_preview['changes']['update'][0]['id'] && [ 'position' ] === $swap_preview['changes']['update'][0]['changed_fields'], 'adjacent swap must report a position-only update for the moved item' );
assert_syllabus( in_array( 12, $swap_preview['changes']['unchanged_ids'], true ), 'the untouched sibling of an adjacent swap must stay unchanged' );
assert_syllabus( 1 === count( $swap_preview['changes']['reordered'] ), 'adjacent swap must list exactly one moved item' );
$swap_move = $swap_preview['changes']['reordered'][0];
assert_syllabus( 'Gamma' === $swap_move['title'] && 0 === $swap_move['parent_id'], 'adjacent swap move must identify the session and scope' );
assert_syllabus( 3 === $swap_move['from_position'] && 2 === $swap_move['to_position'], 'adjacent swap must report 1-based source and target positions' );
foreach ( [ 'zoom_create', 'zoom_update', 'calendar_create', 'calendar_update', 'calendar_delete', 'library_delete' ] as $counter ) {
    assert_syllabus( 0 === $swap_preview['external_effects'][ $counter ], "a reorder must not forecast {$counter}" );
}
assert_syllabus( false === $swap_preview['external_effects']['notifications_possible'], 'a reorder must not forecast notifications' );

$last_to_front = $reorder_preview_for( $order_items( $reorder_snapshot['items'], [ 14, 10, 12, 13 ] ) );
assert_syllabus( 1 === $last_to_front['summary']['reordered'], 'moving the last of four sessions to the front must report exactly one move' );
assert_syllabus( 14 === $last_to_front['changes']['reordered'][0]['id'] && 4 === $last_to_front['changes']['reordered'][0]['from_position'] && 1 === $last_to_front['changes']['reordered'][0]['to_position'], 'the moved last session must carry its exact positions' );
assert_syllabus( [ 14 ] === array_column( $last_to_front['changes']['update'], 'id' ), 'only the moved last session may be an update' );

$reversed_occurrences = $reorder_preview_for( $order_items( $reorder_snapshot['items'], [ 10, 12, 13, 14 ], [ 10 => [ 32, 31, 30 ] ] ) );
assert_syllabus( 2 === $reversed_occurrences['summary']['reordered'] && 2 === $reversed_occurrences['summary']['update'], 'reversed occurrences must be the only reported changes' );
foreach ( $reversed_occurrences['changes']['reordered'] as $occurrence_move ) {
    assert_syllabus( 10 === $occurrence_move['parent_id'], 'reversed occurrence moves must carry the parent session as their scope' );
}
assert_syllabus( [ 32, 31 ] === array_column( $reversed_occurrences['changes']['reordered'], 'id' ), 'reversed occurrences must be listed in proposed order' );

$identity_preview = $reorder_preview_for( $reorder_snapshot['items'] );
assert_syllabus( 0 === $identity_preview['summary']['reordered'] && false === $identity_preview['summary']['order_changed'], 'an identity replacement must report no reorder' );
assert_syllabus( [] === $identity_preview['changes']['reordered'], 'an identity replacement must list no moved items' );

// A client that echoes the read over JSON sends image_position {x: 50, y: 50} as integers.
$json_echo = json_decode( json_encode( $reorder_snapshot['items'] ), true );
assert_syllabus( is_int( $json_echo[0]['image_position']['x'] ), 'the JSON echo fixture must carry integer cover positions' );
$json_echo_preview = $reorder_preview_for( $json_echo );
assert_syllabus( 0 === $json_echo_preview['summary']['update'], 'echoing the read over JSON must not report cover position changes' );
$json_echo[1]['image_position'] = [ 'y' => 50, 'x' => 30 ];
$moved_cover = $reorder_preview_for( $json_echo );
assert_syllabus( 1 === $moved_cover['summary']['update'] && [ 'image_position' ] === $moved_cover['changes']['update'][0]['changed_fields'], 'a real cover position change must still be reported' );

$mixed_items = $order_items( $reorder_snapshot['items'], [ 10, 13, 12, 14 ] );
foreach ( $mixed_items as &$mixed_item ) {
    if ( 13 === (int) $mixed_item['id'] ) $mixed_item['title'] = 'Gamma revised';
}
unset( $mixed_item );
$mixed_preview = $reorder_preview_for( $mixed_items );
assert_syllabus( 1 === $mixed_preview['summary']['update'], 'a move plus a title change must stay one update entry' );
$mixed_fields = $mixed_preview['changes']['update'][0]['changed_fields'];
sort( $mixed_fields );
assert_syllabus( [ 'position', 'title' ] === $mixed_fields && 13 === $mixed_preview['changes']['update'][0]['id'], 'a move plus a title change must report both fields on one entry' );

$positioned_body = static function( $position ) {
    return [ 'expected_revision' => 8, 'position' => $position, 'item' => [ 'title' => 'Inserted' ] ];
};
$before_anchor = IARF_LMS_Syllabus_Contract::build_create_replacement( $positioned_body( [ 'before_id' => 12 ] ), $existing_items, $attachments );
assert_syllabus( ! is_wp_error( $before_anchor ) && [ 10, 0, 12 ] === array_map( static function( $item ) { return (int) ( $item['id'] ?? 0 ); }, $before_anchor['items'] ), 'before_id must insert the new session ahead of its anchor' );
$after_anchor = IARF_LMS_Syllabus_Contract::build_create_replacement( $positioned_body( [ 'after_id' => 10 ] ), $existing_items, $attachments );
assert_syllabus( ! is_wp_error( $after_anchor ) && 'Inserted' === $after_anchor['items'][1]['title'], 'after_id must insert the new session behind its anchor' );
$append_create = IARF_LMS_Syllabus_Contract::build_create_replacement( [ 'expected_revision' => 8, 'item' => [ 'title' => 'Inserted' ] ], $existing_items, $attachments );
assert_syllabus( ! is_wp_error( $append_create ) && 'Inserted' === $append_create['items'][2]['title'], 'omitting position must still append' );

foreach ( [
    [ [ 'before_id' => 10, 'after_id' => 12 ], 'invalid_syllabus_position', '/position' ],
    [ [], 'invalid_syllabus_position', '/position' ],
    [ [ 'between_id' => 10 ], 'invalid_syllabus_position', '/position' ],
    [ 'before_id=10', 'invalid_syllabus_position', '/position' ],
    [ [ 'before_id' => '10' ], 'invalid_syllabus_position', '/position/before_id' ],
    [ [ 'after_id' => 0 ], 'invalid_syllabus_position', '/position/after_id' ],
    [ [ 'before_id' => 11 ], 'unknown_syllabus_position_id', '/position/before_id' ],
    [ [ 'after_id' => 999 ], 'unknown_syllabus_position_id', '/position/after_id' ],
] as [ $position, $code, $path ] ) {
    $position_error = IARF_LMS_Syllabus_Contract::build_create_replacement( $positioned_body( $position ), $existing_items, $attachments );
    assert_syllabus(
        is_wp_error( $position_error ) && $code === $position_error->get_error_code() && $path === $position_error->get_error_data()['path'],
        "position {$code} must be reported at {$path}"
    );
}

$reorder_body = static function( array $extra ) {
    return array_merge( [ 'expected_revision' => 8 ], $extra );
};
$valid_reorder = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'item_ids' => [ 14, 10, 13, 12 ] ] ), $reorder_rows, [] );
assert_syllabus( ! is_wp_error( $valid_reorder ) && 'reorder' === $valid_reorder['mode'], 'a valid top-level permutation must build a reorder replacement' );
assert_syllabus( [ 14, 10, 13, 12 ] === array_column( $valid_reorder['items'], 'id' ), 'a valid top-level permutation must be applied in order' );
$valid_occurrence_reorder = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'occurrence_ids' => [ '10' => [ 32, 31, 30 ] ] ] ), $reorder_rows, [] );
assert_syllabus( ! is_wp_error( $valid_occurrence_reorder ) && [ 32, 31, 30 ] === array_column( $valid_occurrence_reorder['items'][0]['occurrences'], 'id' ), 'occurrence_ids must reorder that session occurrences' );
$empty_occurrence_reorder = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'item_ids' => [ 10, 12, 13, 14 ], 'occurrence_ids' => [] ] ), $reorder_rows, [] );
assert_syllabus( ! is_wp_error( $empty_occurrence_reorder ), 'an empty occurrence_ids object must be accepted as no occurrence change' );
$missing_order = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'item_ids' => [ 10, 12 ] ] ), $reorder_rows, [] );
assert_syllabus( is_wp_error( $missing_order ) && 'syllabus_order_mismatch' === $missing_order->get_error_code(), 'an incomplete top-level order must be rejected' );
assert_syllabus( [ 13, 14 ] === $missing_order->get_error_data()['missing_ids'] && [] === $missing_order->get_error_data()['unknown_ids'], 'an incomplete top-level order must name its missing ids' );
$unknown_order = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'item_ids' => [ 10, 12, 13, 14, 99 ] ] ), $reorder_rows, [] );
assert_syllabus( is_wp_error( $unknown_order ) && 'syllabus_order_mismatch' === $unknown_order->get_error_code() && [ 99 ] === $unknown_order->get_error_data()['unknown_ids'], 'a foreign top-level id must be reported as unknown' );
$duplicate_order = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'item_ids' => [ 10, 10, 12, 13, 14 ] ] ), $reorder_rows, [] );
assert_syllabus( is_wp_error( $duplicate_order ) && 'duplicate_syllabus_order_id' === $duplicate_order->get_error_code() && '/item_ids/1' === $duplicate_order->get_error_data()['path'], 'a repeated id must be rejected at its exact path' );
$occurrence_scope_error = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'occurrence_ids' => [ '12' => [] ] ] ), $reorder_rows, [] );
assert_syllabus( is_wp_error( $occurrence_scope_error ) && 'invalid_syllabus_order' === $occurrence_scope_error->get_error_code() && '/occurrence_ids/12' === $occurrence_scope_error->get_error_data()['path'], 'occurrence_ids for a session without occurrences must be rejected' );
$unknown_reorder_field = IARF_LMS_Syllabus_Contract::build_reorder_replacement( $reorder_body( [ 'items' => [] ] ), $reorder_rows, [] );
assert_syllabus( is_wp_error( $unknown_reorder_field ) && 'unknown_syllabus_field' === $unknown_reorder_field->get_error_code() && in_array( 'item_ids', $unknown_reorder_field->get_error_data()['accepted_fields'], true ), 'an unknown reorder field must list the accepted fields' );
$no_order_change = IARF_LMS_Syllabus_Contract::build_reorder_replacement( [ 'expected_revision' => 8 ], $reorder_rows, [] );
assert_syllabus( is_wp_error( $no_order_change ) && 'invalid_syllabus_order' === $no_order_change->get_error_code(), 'a reorder without item_ids or occurrence_ids must be rejected' );
$missing_reorder_revision = IARF_LMS_Syllabus_Contract::build_reorder_replacement( [ 'item_ids' => [ 10, 12, 13, 14 ] ], $reorder_rows, [] );
assert_syllabus( is_wp_error( $missing_reorder_revision ) && 'expected_revision_required' === $missing_reorder_revision->get_error_code() && 428 === $missing_reorder_revision->get_error_data()['status'], 'a reorder must require expected_revision' );

$controller = new IARF_LMS_API_Controller();
$preview_response = $controller->preview_syllabus( new Syllabus_Test_Request( 55, $payload ) );
assert_syllabus( $preview_response instanceof WP_REST_Response, 'preview did not return a REST response' );
assert_syllabus( IARF_Course_Service::$updates === 0, 'preview mutated the syllabus service' );
$controller_preview = $preview_response->get_data();

$stale_payload = $payload;
$stale_payload['expected_revision'] = str_repeat( '0', 64 );
$conflict = $controller->update_syllabus( new Syllabus_Test_Request( 55, $stale_payload ) );
assert_syllabus( is_wp_error( $conflict ) && $conflict->get_error_data()['status'] === 409, 'stale preview revision was not rejected' );
assert_syllabus( IARF_Course_Service::$updates === 0, 'revision conflict reached persistence' );

$apply_payload = $payload;
$apply_payload['expected_revision'] = $controller_preview['current_revision'];
$apply = $controller->update_syllabus( new Syllabus_Test_Request( 55, $apply_payload ) );
assert_syllabus( $apply instanceof WP_REST_Response && $apply->get_data()['success'] === true, 'validated replacement did not apply' );
assert_syllabus( IARF_Course_Service::$updates === 1, 'validated replacement did not call persistence exactly once' );

$controller_patch = $controller->patch_syllabus_item( new class( 55, 10, [
    'generate_zoom' => false,
    'expected_revision' => 8,
] ) extends Syllabus_Test_Request {
    public function __construct( int $course_id, int $syllabus_id, array $json ) {
        parent::__construct( $course_id, $json );
        $this['syllabus_id'] = $syllabus_id;
    }
} );
assert_syllabus( $controller_patch instanceof WP_REST_Response && $controller_patch->get_data()['mode'] === 'patch', 'controller did not apply the focused item PATCH' );
assert_syllabus( IARF_Course_Service::$updates === 2, 'focused item PATCH did not persist exactly once' );

$make_ownership_payload = static function( $target = null, $requested_mode = null, $all_modes = false ) {
    $item = [
        'id' => 10,
        'title' => 'Session One',
        'occurrences' => [ [ 'id' => 11, 'title' => 'Occurrence' ] ],
        'attachments' => [ [ 'id' => 301 ] ],
    ];
    $course_material = [ 'id' => 300 ];
    if ( $all_modes ) {
        $item['library_sync_mode'] = $requested_mode;
        $item['occurrences'][0]['library_sync_mode'] = $requested_mode;
        $item['attachments'][0]['library_sync_mode'] = $requested_mode;
        $course_material['library_sync_mode'] = $requested_mode;
    } elseif ( 'item' === $target ) {
        $item['library_sync_mode'] = $requested_mode;
    } elseif ( 'occurrence' === $target ) {
        $item['occurrences'][0]['library_sync_mode'] = $requested_mode;
    } elseif ( 'item_material' === $target ) {
        $item['attachments'][0]['library_sync_mode'] = $requested_mode;
    } elseif ( 'course_material' === $target ) {
        $course_material['library_sync_mode'] = $requested_mode;
    }
    return [ 'items' => [ $item ], 'course_materials' => [ $course_material ] ];
};
$make_rows_for_mode = static function( $mode ) use ( $existing_items, $attachments ) {
    $rows = $existing_items;
    foreach ( $rows as &$row ) $row['library_sync_mode'] = $mode;
    unset( $row );
    $attachment_rows = $attachments;
    foreach ( $attachment_rows as &$row ) $row['library_sync_mode'] = $mode;
    unset( $row );
    return [ $rows, $attachment_rows ];
};

foreach ( [ 'owned', 'linked' ] as $stored_mode ) {
    [ $mode_rows, $mode_attachments ] = $make_rows_for_mode( $stored_mode );
    $same_modes = IARF_LMS_Syllabus_Contract::validate_replacement( $make_ownership_payload( null, $stored_mode, true ), $mode_rows, $mode_attachments );
    assert_syllabus( ! is_wp_error( $same_modes ), "same {$stored_mode} ownership mode was rejected across items, occurrences, and materials" );
    $omitted_modes = IARF_LMS_Syllabus_Contract::validate_replacement( $make_ownership_payload(), $mode_rows, $mode_attachments );
    assert_syllabus( ! is_wp_error( $omitted_modes ), "omitted {$stored_mode} ownership mode was rejected" );
    assert_syllabus(
        ! array_key_exists( 'library_sync_mode', $omitted_modes['items'][0] )
            && ! array_key_exists( 'library_sync_mode', $omitted_modes['items'][0]['occurrences'][0] )
            && ! array_key_exists( 'library_sync_mode', $omitted_modes['items'][0]['attachments'][0] )
            && ! array_key_exists( 'library_sync_mode', $omitted_modes['course_materials'][0] ),
        'omitted ownership mode was inserted into the normalized request shape'
    );
}

foreach ( [ 'owned', 'linked' ] as $stored_mode ) {
    [ $mode_rows, $mode_attachments ] = $make_rows_for_mode( $stored_mode );
    $requested_mode = 'owned' === $stored_mode ? 'linked' : 'owned';
    foreach ( [ 'item', 'occurrence', 'item_material', 'course_material' ] as $target ) {
        $mode_change = IARF_LMS_Syllabus_Contract::validate_replacement(
            $make_ownership_payload( $target, $requested_mode ),
            $mode_rows,
            $mode_attachments
        );
        assert_syllabus(
            is_wp_error( $mode_change )
                && 'library_sync_mode_immutable' === $mode_change->get_error_code()
                && 409 === ( $mode_change->get_error_data()['status'] ?? null )
                && 'Library ownership cannot be changed for an existing syllabus item or material.' === $mode_change->get_error_message(),
            "{$target} ownership conversion from {$stored_mode} to {$requested_mode} was not rejected with the stable 409 contract"
        );
    }
}

$invalid_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( [ 'library_sync_mode' => null ] );
assert_syllabus( is_wp_error( $invalid_mode ) && 'invalid_library_sync_mode' === $invalid_mode->get_error_code() && 400 === $invalid_mode->get_error_data()['status'], 'explicit null ownership mode was not rejected as a 400' );
$invalid_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( [ 'library_sync_mode' => 'Owned' ] );
assert_syllabus( is_wp_error( $invalid_mode ) && 'invalid_library_sync_mode' === $invalid_mode->get_error_code(), 'non-canonical ownership mode spelling was accepted' );

$new_omitted_mode = IARF_LMS_Syllabus_Contract::validate_replacement(
    [ 'items' => [ [ 'title' => 'New session' ] ], 'course_materials' => [ [ 'url' => 'https://example.org/new' ] ] ],
    [],
    []
);
assert_syllabus(
    ! is_wp_error( $new_omitted_mode )
        && ! array_key_exists( 'library_sync_mode', $new_omitted_mode['items'][0] )
        && ! array_key_exists( 'library_sync_mode', $new_omitted_mode['course_materials'][0] )
        && 'owned' === IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( [] ),
    'new omitted ownership mode did not default to owned while preserving the normalized request shape'
);
$new_linked_mode = IARF_LMS_Syllabus_Contract::validate_replacement(
    [
        'items' => [ [ 'title' => 'New linked session', 'library_sync_mode' => 'linked' ] ],
        'course_materials' => [ [ 'url' => 'https://example.org/linked', 'library_sync_mode' => 'linked' ] ],
    ],
    [],
    []
);
assert_syllabus( ! is_wp_error( $new_linked_mode ) && 'linked' === $new_linked_mode['items'][0]['library_sync_mode'] && 'linked' === $new_linked_mode['course_materials'][0]['library_sync_mode'], 'new linked ownership mode was not allowed' );

$valid_owned_mode  = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), array( 'library_sync_mode' => 'owned' ) );
$valid_linked_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), (object) array( 'library_sync_mode' => 'linked' ) );
assert_syllabus( 'owned' === $valid_owned_mode && 'linked' === $valid_linked_mode, 'exact existing ownership modes were not retained' );

$unavailable_stored_modes = array(
	'missing'    => array(),
	'null'       => array( 'library_sync_mode' => null ),
	'empty'      => array( 'library_sync_mode' => '' ),
	'junk'       => array( 'library_sync_mode' => 'corrupt-item-mode' ),
	'non-string' => array( 'library_sync_mode' => 7 ),
);
foreach ( $unavailable_stored_modes as $case => $stored_row ) {
	$unavailable_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), $stored_row, 'stored.library_sync_mode' );
	assert_syllabus(
		is_wp_error( $unavailable_mode )
			&& 'library_sync_mode_unavailable' === $unavailable_mode->get_error_code()
			&& 503 === $unavailable_mode->get_error_data()['status']
			&& 'Stored Library ownership mode is unavailable.' === $unavailable_mode->get_error_message()
			&& ( ! isset( $stored_row['library_sync_mode'] ) || ! is_string( $stored_row['library_sync_mode'] ) || '' === $stored_row['library_sync_mode'] || ! str_contains( wp_json_encode( $unavailable_mode->get_error_data() ), $stored_row['library_sync_mode'] ) ),
		"{$case} stored item mode did not fail closed without exposing its value"
	);
}
$unavailable_object_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), (object) array(), 'stored.library_sync_mode' );
assert_syllabus( is_wp_error( $unavailable_object_mode ) && 'library_sync_mode_unavailable' === $unavailable_object_mode->get_error_code() && 503 === $unavailable_object_mode->get_error_data()['status'], 'absent object ownership mode did not fail closed' );

$malformed_item_mode     = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), array( 'library_sync_mode' => 'corrupt-item-mode' ), 'items[0].library_sync_mode' );
$malformed_material_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), array( 'library_sync_mode' => 7 ), 'course_materials[0].library_sync_mode' );
assert_syllabus(
	is_wp_error( $malformed_item_mode )
		&& 'library_sync_mode_unavailable' === $malformed_item_mode->get_error_code()
		&& 503 === $malformed_item_mode->get_error_data()['status']
		&& 'Stored Library ownership mode is unavailable.' === $malformed_item_mode->get_error_message()
		&& ! str_contains( $malformed_item_mode->get_error_message(), 'corrupt-item-mode' )
		&& ! str_contains( wp_json_encode( $malformed_item_mode->get_error_data() ), 'corrupt-item-mode' ),
	'malformed stored item ownership mode did not fail closed without exposing the stored value'
);
assert_syllabus( is_wp_error( $malformed_material_mode ) && 'library_sync_mode_unavailable' === $malformed_material_mode->get_error_code() && 503 === $malformed_material_mode->get_error_data()['status'], 'malformed stored material ownership mode did not fail closed' );

$malformed_rows                         = $existing_items;
$malformed_rows[0]['library_sync_mode'] = 'corrupt-item-mode';
$malformed_replacement                  = IARF_LMS_Syllabus_Contract::validate_replacement( $make_ownership_payload(), $malformed_rows, $attachments );
assert_syllabus( is_wp_error( $malformed_replacement ) && 'library_sync_mode_unavailable' === $malformed_replacement->get_error_code() && 503 === $malformed_replacement->get_error_data()['status'], 'replacement validation accepted malformed stored item ownership mode' );
$malformed_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $malformed_rows, $attachments );
assert_syllabus( is_wp_error( $malformed_snapshot ) && 'library_sync_mode_unavailable' === $malformed_snapshot->get_error_code() && 503 === $malformed_snapshot->get_error_data()['status'], 'writable_snapshot accepted a malformed current item mode' );

foreach ( $unavailable_stored_modes as $case => $stored_row ) {
	$unavailable_rows = $existing_items;
	unset( $unavailable_rows[0]['library_sync_mode'] );
	if ( array_key_exists( 'library_sync_mode', $stored_row ) ) {
		$unavailable_rows[0]['library_sync_mode'] = $stored_row['library_sync_mode'];
	}
	$unavailable_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $unavailable_rows, $attachments );
	assert_syllabus( is_wp_error( $unavailable_snapshot ) && 'library_sync_mode_unavailable' === $unavailable_snapshot->get_error_code() && 503 === $unavailable_snapshot->get_error_data()['status'], "{$case} item mode was projected by writable_snapshot" );
}

foreach ( $unavailable_stored_modes as $case => $stored_row ) {
	$unavailable_rows = $existing_items;
	unset( $unavailable_rows[2]['library_sync_mode'] );
	if ( array_key_exists( 'library_sync_mode', $stored_row ) ) {
		$unavailable_rows[2]['library_sync_mode'] = $stored_row['library_sync_mode'];
	}
	$unavailable_preview = IARF_LMS_Syllabus_Contract::build_preview( $validated, $unavailable_rows, $course_materials, $attachments );
	assert_syllabus( is_wp_error( $unavailable_preview ) && 'library_sync_mode_unavailable' === $unavailable_preview->get_error_code() && 503 === $unavailable_preview->get_error_data()['status'], "preview projected {$case} mode from an omitted existing row" );
}

$malformed_attachments                         = $attachments;
$malformed_attachments[1]['library_sync_mode'] = 'corrupt-material-mode';
$malformed_replacement                         = IARF_LMS_Syllabus_Contract::validate_replacement( $make_ownership_payload(), $existing_items, $malformed_attachments );
assert_syllabus( is_wp_error( $malformed_replacement ) && 'library_sync_mode_unavailable' === $malformed_replacement->get_error_code() && 503 === $malformed_replacement->get_error_data()['status'], 'replacement validation accepted malformed stored material ownership mode' );
$malformed_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing_items, $malformed_attachments );
$malformed_preview  = IARF_LMS_Syllabus_Contract::build_preview( $validated, $existing_items, $course_materials, $malformed_attachments );
assert_syllabus( is_wp_error( $malformed_snapshot ) && 'library_sync_mode_unavailable' === $malformed_snapshot->get_error_code() && 503 === $malformed_snapshot->get_error_data()['status'], 'writable_snapshot accepted a malformed current attachment mode' );
assert_syllabus( is_wp_error( $malformed_preview ) && 'library_sync_mode_unavailable' === $malformed_preview->get_error_code() && 503 === $malformed_preview->get_error_data()['status'], 'preview accepted a malformed current attachment mode' );

foreach ( $unavailable_stored_modes as $case => $stored_row ) {
	$unavailable_attachments = $attachments;
	unset( $unavailable_attachments[1]['library_sync_mode'] );
	if ( array_key_exists( 'library_sync_mode', $stored_row ) ) {
		$unavailable_attachments[1]['library_sync_mode'] = $stored_row['library_sync_mode'];
	}
	$unavailable_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing_items, $unavailable_attachments );
	$unavailable_preview  = IARF_LMS_Syllabus_Contract::build_preview( $validated, $existing_items, $course_materials, $unavailable_attachments );
	assert_syllabus( is_wp_error( $unavailable_snapshot ) && 'library_sync_mode_unavailable' === $unavailable_snapshot->get_error_code() && 503 === $unavailable_snapshot->get_error_data()['status'], "{$case} attachment mode was projected by writable_snapshot" );
	assert_syllabus( is_wp_error( $unavailable_preview ) && 'library_sync_mode_unavailable' === $unavailable_preview->get_error_code() && 503 === $unavailable_preview->get_error_data()['status'], "preview accepted {$case} current attachment mode" );
}

$patch_with_unavailable_snapshot = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	array(
		'expected_revision' => 8,
		'title'             => 'Should not be projected',
	),
	$malformed_rows,
	$attachments,
	10
);
assert_syllabus( is_wp_error( $patch_with_unavailable_snapshot ) && 'library_sync_mode_unavailable' === $patch_with_unavailable_snapshot->get_error_code() && 503 === $patch_with_unavailable_snapshot->get_error_data()['status'], 'PATCH replacement did not propagate its unavailable snapshot error' );

$explicit_null_material = IARF_LMS_Syllabus_Contract::validate_replacement(
    [ 'items' => [], 'course_materials' => [ [ 'url' => 'https://example.org/null', 'library_sync_mode' => null ] ] ],
    [],
    []
);
assert_syllabus( is_wp_error( $explicit_null_material ) && 'invalid_library_sync_mode' === $explicit_null_material->get_error_code() && 400 === $explicit_null_material->get_error_data()['status'], 'explicit null material ownership mode was not rejected' );
$explicit_garbage_material = IARF_LMS_Syllabus_Contract::validate_replacement(
    [ 'items' => [], 'course_materials' => [ [ 'url' => 'https://example.org/garbage', 'library_sync_mode' => 'remote' ] ] ],
    [],
    []
);
assert_syllabus( is_wp_error( $explicit_garbage_material ) && 'invalid_library_sync_mode' === $explicit_garbage_material->get_error_code() && 400 === $explicit_garbage_material->get_error_data()['status'], 'garbage material ownership mode was not rejected' );

$wrong_course_material_scope = $make_ownership_payload();
$wrong_course_material_scope['course_materials'][0]['id'] = 301;
$scope_error = IARF_LMS_Syllabus_Contract::validate_replacement( $wrong_course_material_scope, $existing_items, $attachments );
assert_syllabus( is_wp_error( $scope_error ) && 'foreign_attachment_id' === $scope_error->get_error_code() && 'A material does not belong to this course location.' === $scope_error->get_error_message(), 'item-local material ID was accepted in course scope' );
$wrong_item_material_scope = $make_ownership_payload();
$wrong_item_material_scope['items'][0]['attachments'][0]['id'] = 300;
$scope_error = IARF_LMS_Syllabus_Contract::validate_replacement( $wrong_item_material_scope, $existing_items, $attachments );
assert_syllabus( is_wp_error( $scope_error ) && 'foreign_attachment_id' === $scope_error->get_error_code(), 'course material ID was accepted in item scope' );
$new_item_old_material = IARF_LMS_Syllabus_Contract::validate_replacement(
    [ 'items' => [ [ 'title' => 'New item', 'attachments' => [ [ 'id' => 301 ] ] ] ], 'course_materials' => [] ],
    $existing_items,
    $attachments
);
assert_syllabus( is_wp_error( $new_item_old_material ) && 'foreign_attachment_id' === $new_item_old_material->get_error_code(), 'existing material ID was migrated into a new syllabus item scope' );
$wrong_occurrence_material_scope = $make_ownership_payload();
$wrong_occurrence_material_scope['items'][0]['occurrences'][0]['attachments'] = [ [ 'id' => 301 ] ];
$scope_error = IARF_LMS_Syllabus_Contract::validate_replacement( $wrong_occurrence_material_scope, $existing_items, $attachments );
assert_syllabus( is_wp_error( $scope_error ) && 'foreign_attachment_id' === $scope_error->get_error_code(), 'top-level item material ID was accepted in occurrence scope' );
$unknown_attachment_scope = $make_ownership_payload();
$unknown_attachment_scope['course_materials'][0]['id'] = 999;
$scope_error = IARF_LMS_Syllabus_Contract::validate_replacement( $unknown_attachment_scope, $existing_items, $attachments );
assert_syllabus( is_wp_error( $scope_error ) && 'foreign_attachment_id' === $scope_error->get_error_code(), 'unknown material ID was accepted when the attachment snapshot was supplied' );

$patch_mode_change = IARF_LMS_Syllabus_Contract::build_patch_replacement(
    [ 'library_sync_mode' => 'linked', 'expected_revision' => 8 ],
    $existing_items,
    $attachments,
    10
);
assert_syllabus( is_wp_error( $patch_mode_change ) && 'library_sync_mode_immutable' === $patch_mode_change->get_error_code() && 409 === $patch_mode_change->get_error_data()['status'], 'PATCH replacement accepted an ownership conversion during canonical validation' );

echo "LMS syllabus write contract test passed.\n";
