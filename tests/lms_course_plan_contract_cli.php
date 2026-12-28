<?php
/**
 * CLI harness for the course plan write contract (used by
 * frontend/tests/lms-course-plan-contract.test.mjs).
 *
 *   php tests/lms_course_plan_contract_cli.php < request.json
 *
 * Reads {"course": <course as the server reads it>, "body": <plan save body>}
 * on stdin. The stored rows are derived from the course read, and the body is
 * run through IARF_LMS_Syllabus_Contract::validate_replacement().
 * Exit 0: accepted; a summary on stdout.
 * Exit 2: refused; {"code":…,"path":…,"message":…} on stderr.
 * Exit 1: the request could not be read or the contract could not be loaded.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); } }
if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( $value ) { return trim( (string) $value ); } }
if ( ! function_exists( 'wp_kses_post' ) ) { function wp_kses_post( $value ) { return (string) $value; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); } }

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services';
require_once $plugin . '/class-contributor-service.php';
require_once $plugin . '/class-resource-reading-start-service.php';
require_once $plugin . '/class-syllabus-contract.php';

/**
 * Stored rows as the course read describes them: one item row per session and
 * occurrence, one material row per attachment, scoped to the session that holds it.
 */
function plan_harness_stored_rows( array $course ): array {
	$items       = array();
	$attachments = array();
	$add_material = static function ( array $material, int $scope ) use ( &$attachments ): void {
		$attachments[] = array(
			'id'                => (int) $material['id'],
			'syllabus_id'       => $scope,
			'library_item_id'   => (int) ( $material['library_item_id'] ?? 0 ),
			'library_sync_mode' => (string) ( $material['library_sync_mode'] ?? 'owned' ),
			'context'           => (string) ( $material['context'] ?? 'resource' ),
			'url'               => (string) ( $material['url'] ?? '' ),
		);
	};
	foreach ( (array) ( $course['syllabus'] ?? array() ) as $item ) {
		$items[] = array(
			'id'                => (int) $item['id'],
			'parent_id'         => 0,
			'library_sync_mode' => (string) ( $item['library_sync_mode'] ?? 'owned' ),
		);
		foreach ( (array) ( $item['attachments'] ?? array() ) as $material ) {
			$add_material( $material, (int) $item['id'] );
		}
		foreach ( (array) ( $item['occurrences'] ?? array() ) as $occurrence ) {
			$items[] = array(
				'id'                => (int) $occurrence['id'],
				'parent_id'         => (int) $item['id'],
				'library_sync_mode' => (string) ( $occurrence['library_sync_mode'] ?? 'owned' ),
			);
			foreach ( (array) ( $occurrence['attachments'] ?? array() ) as $material ) {
				$add_material( $material, (int) $occurrence['id'] );
			}
		}
	}
	foreach ( (array) ( $course['course_materials'] ?? array() ) as $material ) {
		$add_material( $material, 0 );
	}
	return array( $items, $attachments );
}

/**
 * One resource create body, checked by the resource route's own validator, which
 * the controller runs before any write: {"resource": {"operation": "create", "params": {...}}}.
 */
function plan_harness_check_resource( array $resource ): int {
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-resource-controller.php';
	if ( ! is_string( $resource['operation'] ?? null ) || ! is_array( $resource['params'] ?? null ) ) {
		fwrite( STDERR, json_encode( array( 'code' => 'invalid_harness_request', 'message' => 'A resource needs an operation and params.' ) ) . "\n" );
		return 1;
	}
	// The validator is private and reads no state from the constructor, so the
	// controller is built without it, as a read-only check.
	$controller = ( new ReflectionClass( 'IARF_LMS_Course_Resource_Controller' ) )->newInstanceWithoutConstructor();
	$validator  = new ReflectionMethod( $controller, 'validate_mutation_body' );
	$result     = $validator->invoke( $controller, $resource['params'], $resource['operation'] );
	if ( is_wp_error( $result ) ) {
		$data    = $result->get_error_data();
		$payload = array(
			'code'    => $result->get_error_code(),
			'field'   => is_array( $data ) ? ( $data['field'] ?? null ) : null,
			'message' => $result->get_error_message(),
		);
		fwrite( STDERR, json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
		return 2;
	}
	fwrite( STDOUT, json_encode( array( 'ok' => true, 'fields' => array_keys( $result['fields'] ) ), JSON_UNESCAPED_SLASHES ) . "\n" );
	return 0;
}

$request = json_decode( (string) stream_get_contents( STDIN ), true );
if ( is_array( $request ) && is_array( $request['resource'] ?? null ) ) {
	exit( plan_harness_check_resource( $request['resource'] ) );
}
if ( ! is_array( $request ) || ! is_array( $request['course'] ?? null ) || ! is_array( $request['body'] ?? null ) ) {
	fwrite( STDERR, json_encode( array( 'code' => 'invalid_harness_request', 'message' => 'Expected {"course": {...}, "body": {...}} or {"resource": {...}} on stdin.' ) ) . "\n" );
	exit( 1 );
}

[ $stored_items, $stored_attachments ] = plan_harness_stored_rows( $request['course'] );
$result = IARF_LMS_Syllabus_Contract::validate_replacement( $request['body'], $stored_items, $stored_attachments );
if ( is_wp_error( $result ) ) {
	$data    = $result->get_error_data();
	$payload = array(
		'code'    => $result->get_error_code(),
		'path'    => is_array( $data ) ? ( $data['path'] ?? null ) : null,
		'message' => $result->get_error_message(),
	);
	fwrite( STDERR, json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	exit( 2 );
}
fwrite( STDOUT, json_encode( array(
	'ok'                => true,
	'items'             => count( $result['items'] ),
	'course_materials'  => count( $result['course_materials'] ),
), JSON_UNESCAPED_SLASHES ) . "\n" );
exit( 0 );
