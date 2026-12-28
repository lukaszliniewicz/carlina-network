<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class Recording_Plan_Test_Error {
	private $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
if ( ! class_exists( 'WP_Error' ) ) class_alias( Recording_Plan_Test_Error::class, 'WP_Error' );

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_option( $name, $default = false ) { return $GLOBALS['recording_plan_options'][$name] ?? $default; }

final class Recording_Plan_Test_Contributor_Service {
	public static function public_roles() { return [ 'instructor', 'leader', 'speaker', 'host', 'assistant', 'facilitator', 'moderator', 'guest', 'author', 'editor' ]; }
}
class_alias( Recording_Plan_Test_Contributor_Service::class, 'IARF_LMS_Contributor_Service' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

function recording_plan_assert( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Recording-plan contract test failed: {$message}\n" );
		exit( 1 );
	}
}

recording_plan_assert(
	[ 'unspecified', 'planned', 'not_planned' ] === IARF_LMS_Recording_Plan::COURSE_VALUES,
	'course enum differs from the contract'
);
recording_plan_assert(
	[ 'inherit', 'planned', 'not_planned' ] === IARF_LMS_Recording_Plan::ITEM_VALUES,
	'item enum differs from the contract'
);

$GLOBALS['recording_plan_options'] = [
	'iarf_lms_recording_plan_default' => 'planned',
	'iarf_lms_recording_plan_legacy_defaults' => [ 7 => 'not_planned', 8 => 'planned', 9 => 'invalid' ],
];
recording_plan_assert( 'planned' === IARF_LMS_Recording_Plan::site_default(), 'configured valid site default was not read' );
$GLOBALS['recording_plan_options']['iarf_lms_recording_plan_default'] = true;
recording_plan_assert( 'unspecified' === IARF_LMS_Recording_Plan::site_default(), 'invalid site default did not fall back to unspecified' );
recording_plan_assert( 'not_planned' === IARF_LMS_Recording_Plan::legacy_course_plan( 7 ), 'explicit legacy course mapping was ignored' );
recording_plan_assert( 'unspecified' === IARF_LMS_Recording_Plan::legacy_course_plan( 9 ), 'invalid legacy mapping was not normalized safely' );
recording_plan_assert( 'unspecified' === IARF_LMS_Recording_Plan::legacy_course_plan( 100 ), 'missing legacy mapping did not fall back to unspecified' );
recording_plan_assert( 'not_planned' === IARF_LMS_Recording_Plan::course_plan( (object) [ 'id' => 7 ] ), 'missing raw course policy did not use the legacy map' );
recording_plan_assert( 'planned' === IARF_LMS_Recording_Plan::course_plan( (object) [ 'id' => 7, 'recording_plan' => 'planned' ] ), 'present raw course policy was not preferred' );
recording_plan_assert( 'unspecified' === IARF_LMS_Recording_Plan::course_plan( (object) [ 'id' => 7, 'recording_plan' => null ] ), 'present invalid raw policy incorrectly fell back to the legacy map' );
recording_plan_assert( 'inherit' === IARF_LMS_Recording_Plan::item_plan( null ), 'invalid item read did not normalize to inherit' );

$annotated = IARF_LMS_Recording_Plan::annotate( (object) [
	'id' => 7,
	'recording_plan' => 'planned',
	'syllabus' => [
		(object) [
			'recording_plan' => 'inherit',
			'occurrences' => [
				(object) [ 'recording_plan' => 'inherit' ],
				(object) [
					'recording_plan' => 'not_planned',
					'occurrences' => [ (object) [ 'recording_plan' => 'inherit' ] ],
				],
			],
		],
		(object) [
			'recording_plan' => 'not_planned',
			'occurrences' => [ (object) [ 'recording_plan' => 'inherit' ] ],
		],
	],
] );
$sessions = $annotated->syllabus;
recording_plan_assert( 'planned' === $sessions[0]->effective_recording_plan && 'course' === $sessions[0]->recording_plan_source, 'session inheritance did not resolve to its course policy' );
recording_plan_assert( 'planned' === $sessions[0]->occurrences[0]->effective_recording_plan && 'course' === $sessions[0]->occurrences[0]->recording_plan_source, 'inherited occurrence did not retain the nearest effective source' );
recording_plan_assert( 'not_planned' === $sessions[0]->occurrences[1]->occurrences[0]->effective_recording_plan && 'occurrence' === $sessions[0]->occurrences[1]->occurrences[0]->recording_plan_source, 'nested occurrence did not inherit its nearest explicit occurrence policy' );
recording_plan_assert( 'not_planned' === $sessions[1]->occurrences[0]->effective_recording_plan && 'session' === $sessions[1]->occurrences[0]->recording_plan_source, 'occurrence did not inherit its explicit session policy' );

$invalid_values = [ null, true, 1, [], 'unknown' ];
foreach ( $invalid_values as $invalid ) {
	$course_error = IARF_LMS_Syllabus_Contract::validate_replacement( [
		'items' => [ [ 'title' => 'Session', 'recording_plan' => $invalid ] ],
		'course_materials' => [],
	] );
	recording_plan_assert( is_wp_error( $course_error ) && 'invalid_recording_plan' === $course_error->get_error_code(), 'invalid explicit session policy was accepted' );
	$occurrence_error = IARF_LMS_Syllabus_Contract::validate_replacement( [
		'items' => [ [ 'title' => 'Session', 'occurrences' => [ [ 'title' => 'Occurrence', 'recording_plan' => $invalid ] ] ] ],
		'course_materials' => [],
	] );
	recording_plan_assert( is_wp_error( $occurrence_error ) && 'invalid_recording_plan' === $occurrence_error->get_error_code(), 'invalid explicit occurrence policy was accepted' );
}

$item_schema = IARF_LMS_Syllabus_Contract::item_schema( true );
$occurrence_schema = IARF_LMS_Syllabus_Contract::item_schema( false, true );
recording_plan_assert( [ 'inherit', 'planned', 'not_planned' ] === ( $item_schema['properties']['recording_plan']['enum'] ?? [] ), 'session schema does not expose the item enum' );
recording_plan_assert( 'inherit' === ( $item_schema['properties']['recording_plan']['default'] ?? null ), 'new item schema does not default to inherit' );
recording_plan_assert( [ 'inherit', 'planned', 'not_planned' ] === ( $item_schema['properties']['occurrences']['items']['properties']['recording_plan']['enum'] ?? [] ), 'nested occurrence schema omits the item enum' );
recording_plan_assert( [ 'inherit', 'planned', 'not_planned' ] === ( $occurrence_schema['properties']['recording_plan']['enum'] ?? [] ), 'focused occurrence schema omits the item enum' );

$write_service = ( new ReflectionClass( IARF_LMS_Course_Draft_Write_Service::class ) )->newInstanceWithoutConstructor();
foreach ( [ null, true, 1, [], 'unknown' ] as $invalid ) {
	$course_error = $write_service->validate_course_params( [ 'recording_plan' => $invalid ], false );
	recording_plan_assert( is_wp_error( $course_error ) && 'invalid_recording_plan' === $course_error->get_error_code() && 400 === $course_error->get_error_data()['status'], 'invalid explicit course policy did not reject with HTTP 400' );
}

$rows = [
	[
		'id' => 1, 'course_id' => 7, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'Session',
		'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'zoom_mode' => 'none',
		'publish_to_calendar' => 0, 'library_sync_mode' => 'owned', 'recording_plan' => 'planned',
	],
	[
		'id' => 2, 'course_id' => 7, 'parent_id' => 1, 'sort_order' => 0, 'title' => 'Occurrence',
		'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'zoom_mode' => 'none',
		'publish_to_calendar' => 0, 'library_sync_mode' => 'owned', 'recording_plan' => 'not_planned',
	],
];
$patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [
	'expected_revision' => 8,
	'patches' => [ [ 'id' => 1, 'changes' => [ 'title' => 'Renamed' ] ] ],
], $rows, [] );
recording_plan_assert( ! is_wp_error( $patch ), 'title-only patch did not validate against stored policies' );
recording_plan_assert( 'planned' === ( $patch['items'][0]['recording_plan'] ?? null ), 'omitted session policy was not retained by patch construction' );
recording_plan_assert( 'not_planned' === ( $patch['items'][0]['occurrences'][0]['recording_plan'] ?? null ), 'omitted occurrence policy was not retained by patch construction' );

$course_schema_method = new ReflectionMethod( IARF_MCP_LMS_Tools::class, 'course_body_schema' );
$course_schema = $course_schema_method->invoke( null );
recording_plan_assert( [ 'unspecified', 'planned', 'not_planned' ] === ( $course_schema['properties']['recording_plan']['enum'] ?? [] ), 'MCP course body schema does not publish the native course enum' );

$publication_reflection = new ReflectionClass( IARF_LMS_Publication_Service::class );
$publication_service = $publication_reflection->newInstanceWithoutConstructor();
$normalize_preview = $publication_reflection->getMethod( 'normalize_preview_value' );
$diff_preview = $publication_reflection->getMethod( 'diff_preview_values' );
$before = $normalize_preview->invoke( $publication_service, [
	'course' => [ 'id' => 7, 'recording_plan' => 'unspecified' ],
	'syllabus' => [ [ 'id' => 70, 'recording_plan' => 'inherit' ] ],
] );
$after = $normalize_preview->invoke( $publication_service, [
	'course' => [ 'id' => 7, 'recording_plan' => 'planned' ],
	'syllabus' => [ [ 'id' => 70, 'recording_plan' => 'not_planned' ] ],
] );
$changes = [ 'media' => [], 'text' => [], 'localization_workflow' => [], 'other' => [] ];
$unchanged = [ 'media' => 0, 'text' => 0, 'localization_workflow' => 0, 'other' => 0 ];
$diff_args = [ $before, $after, '', &$changes, &$unchanged, false ];
$diff_preview->invokeArgs( $publication_service, $diff_args );
$change_paths = array_column( $changes['other'], 'path' );
recording_plan_assert( in_array( 'course.recording_plan', $change_paths, true ), 'publication preview diff omitted the course recording-plan change' );
recording_plan_assert( in_array( 'syllabus.id:70.recording_plan', $change_paths, true ), 'publication preview diff omitted the syllabus recording-plan change' );

echo "Recording-plan contract checks passed.\n";
