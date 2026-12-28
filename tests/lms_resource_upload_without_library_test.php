<?php
/**
 * Resource file uploads without the Library: every upload step refuses before any upload service runs.
 *
 * The Library is deliberately absent here. The live upload path is pinned by
 * lms_resource_workflow_controller_test.php, which declares the Library present.
 *
 * @package IARFNetwork
 */

declare( strict_types=1 );

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}

if ( class_exists( 'Free_Library', false ) ) {
	fwrite( STDERR, 'FAIL: this test must run with the Library absent.' . PHP_EOL );
	exit( 1 );
}

final class WP_Error {
	/** @param array<string, mixed> $data Error data. */
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	/** @return array<string, mixed> */
	public function get_error_data(): array {
		return $this->data;
	}
}

final class Without_Library_Request implements ArrayAccess {
	/**
	 * @param array<string, mixed> $route Route parameters.
	 * @param array<string, mixed> $body  JSON body.
	 */
	public function __construct( private array $route = array(), private array $body = array() ) {}

	/** @return array<string, mixed> */
	public function get_json_params(): array {
		return $this->body;
	}

	public function get_param( $key ): mixed {
		return $this->route[ $key ] ?? $this->body[ $key ] ?? null;
	}

	public function offsetExists( mixed $key ): bool {
		return array_key_exists( $key, $this->route );
	}

	public function offsetGet( mixed $key ): mixed {
		return $this->route[ $key ] ?? null;
	}

	public function offsetSet( mixed $key, mixed $value ): void {
		$this->route[ $key ] = $value;
	}

	public function offsetUnset( mixed $key ): void {
		unset( $this->route[ $key ] );
	}
}

/**
 * Records any upload-service call. None should happen without the Library.
 */
final class Without_Library_Upload_Service {
	/** @var array<int, string> */
	public array $calls = array();

	/** @param array<int, mixed> $arguments Ignored; only the call name matters. */
	public function __call( string $name, array $arguments ): array {
		unset( $arguments );
		$this->calls[] = $name;
		return array();
	}
}

function without_library_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Fixed assertion labels go to the owned CLI error stream.
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$GLOBALS['without_library_upload_assertions'];
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function get_current_user_id(): int {
	return 8;
}

$GLOBALS['without_library_upload_assertions'] = 0;

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-resource-workflow-controller.php';

$service    = new Without_Library_Upload_Service();
$controller = new IARF_LMS_Course_Resource_Workflow_Controller(
	static fn( $course_id ): bool => 5 === (int) $course_id,
	new stdClass(),
	new stdClass(),
	$service,
	static fn( $feature, $course_id ): bool => 'localization_editor' === $feature && 5 === (int) $course_id,
	static fn(): bool => true,
	null
);

$operation_id = str_repeat( 'a', 64 );
$refusals     = array(
	'prepare' => $controller->prepare_upload( new Without_Library_Request( array( 'id' => 5 ), array( 'filename' => 'reading.pdf' ) ) ),
	'inspect' => $controller->inspect_upload( new Without_Library_Request( array( 'id' => 5, 'operation_id' => $operation_id ) ) ),
	'complete' => $controller->complete_upload( new Without_Library_Request( array( 'id' => 5, 'operation_id' => $operation_id ), array( 'expected_revision' => 8 ) ) ),
	'cancel'  => $controller->cancel_upload( new Without_Library_Request( array( 'id' => 5, 'operation_id' => $operation_id ), array( 'expected_revision' => 8 ) ) ),
);

foreach ( $refusals as $step => $result ) {
	without_library_assert( is_wp_error( $result ), "The $step step refuses without the Library." );
	without_library_assert( 'library_required' === $result->get_error_code(), "The $step step names the Library requirement." );
	without_library_assert( 409 === ( $result->get_error_data()['status'] ?? null ), "The $step step answers 409." );
}

without_library_assert( array() === $service->calls, 'No upload service runs without the Library.' );

echo 'Resource upload without the Library passed: ', $GLOBALS['without_library_upload_assertions'], " assertions\n";
