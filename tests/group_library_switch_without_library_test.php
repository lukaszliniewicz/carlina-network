<?php
/**
 * Group Library switch without the Library: the switch is not offered, and no save reaches the Library.
 *
 * The Library is deliberately absent here. The live path (enrolment runs and its failures reach the save)
 * is pinned by group-library-enrollment-test.php, which declares the Library present.
 *
 * @package IARFNetwork
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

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

final class WP_REST_Request {
	/** @var array<string, mixed> */
	private array $params = array();

	public function __construct( private string $method, private string $route ) {}

	public function get_route(): string {
		return $this->route;
	}

	public function set_param( string $key, mixed $value ): void {
		$this->params[ $key ] = $value;
	}
}

final class WP_REST_Response {
	public function __construct( private int $status, private mixed $data = null ) {}

	public function get_status(): int {
		return $this->status;
	}

	public function is_error(): bool {
		return $this->status >= 400;
	}

	public function get_data(): mixed {
		return $this->data;
	}
}

final class IARF_Group_Hierarchy_Service {
	public static function instance(): self {
		return new self();
	}

	/** @return array<string, mixed> */
	public function get_hierarchy_data( mixed $group_id ): array {
		unset( $group_id );
		return array();
	}
}

function assert_without_library( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Fixed assertion labels go to the owned CLI error stream.
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$GLOBALS['without_library_assertions'];
}

function get_current_user_id(): int {
	return 7;
}

function __( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function sanitize_text_field( string $text ): string {
	return $text;
}

function sanitize_key( string $key ): string {
	return strtolower( $key );
}

function wp_kses_post( string $html ): string {
	return $html;
}

function do_action( string $hook, mixed ...$arguments ): void {
	unset( $hook, $arguments );
}

final class Without_Library_Group {
	public int $id = 23;
	public string $name = 'Study circle';
	public string $description = 'Circle';
	public string $status = 'public';
	public string $slug = 'study-circle';

	public function save(): bool {
		return true;
	}
}

function groups_get_group( array $arguments ): mixed {
	unset( $arguments );
	return new Without_Library_Group();
}

function groups_is_user_admin( int $user_id, int $group_id ): bool {
	unset( $user_id, $group_id );
	return false;
}

function current_user_can( string $capability ): bool {
	unset( $capability );
	return false;
}

function is_super_admin(): bool {
	return false;
}

function groups_get_groupmeta( int $group_id, string $key, bool $single ): mixed {
	unset( $group_id, $single );
	return $GLOBALS['without_library_meta'][ $key ] ?? '';
}

function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool {
	unset( $group_id );
	$GLOBALS['without_library_meta'][ $key ] = $value;
	return true;
}

/**
 * Records every REST call. Nothing in this test should make one, so any answer is a failure.
 *
 * @param WP_REST_Request $request The request the code under test built.
 */
function rest_do_request( WP_REST_Request $request ): WP_REST_Response {
	$GLOBALS['without_library_rest'][] = $request->get_route();
	return new WP_REST_Response( 500, array() );
}

$GLOBALS['without_library_assertions'] = 0;
$GLOBALS['without_library_meta']       = array();
$GLOBALS['without_library_rest']       = array();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-library-enrollment.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$service = new IARF_Group_Service();

$settings = $service->get_group_settings( 23 );
assert_without_library( is_array( $settings ), 'The settings read answers without the Library.' );
$feature_ids = array_column( $settings['features'] ?? array(), 'id' );
assert_without_library( ! in_array( 'library', $feature_ids, true ), 'The group Library switch is not offered without the Library.' );

$switched = $service->update_group_settings( 23, array( 'features' => array( 'library' => '1' ) ) );
assert_without_library( ! is_wp_error( $switched ), 'Turning the switch on without the Library does not fail the save.' );
assert_without_library( array() === $GLOBALS['without_library_rest'], 'Turning the switch on without the Library makes no Library call.' );

$GLOBALS['without_library_meta']['iarf_library_enabled'] = '1';
$described = $service->update_group_settings( 23, array( 'description' => 'Updated circle' ) );
assert_without_library( ! is_wp_error( $described ), 'Saving other settings never fails because of a stored Library flag.' );
assert_without_library( array() === $GLOBALS['without_library_rest'], 'Saving other settings makes no Library call.' );

echo 'Group Library switch without the Library passed: ', $GLOBALS['without_library_assertions'], " assertions\n";
