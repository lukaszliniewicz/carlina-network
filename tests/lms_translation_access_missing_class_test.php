<?php
/**
 * The translation write guards fail closed when the access service is
 * not loaded, instead of allowing the write.
 *
 * The guard methods are private, so this runs them on the real service
 * classes in a child process that never loads
 * IARF_LMS_Translation_Access (a class cannot be unloaded in-process).
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem wrappers.

declare(strict_types=1);

$root = dirname( __DIR__ );

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$child = <<<'PHP'
<?php
define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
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
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function current_time( $type ): string { return '2026-10-03 12:34:56'; }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return 77; }
function user_can( $user_id, $capability ): bool { return false; }
function get_user_meta( $user_id, $key = '', $single = false ) { return ''; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( ...$args ): void {}

$root = $argv[1];
$failures = 0;
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) {
        $failures++;
        fwrite( STDERR, "FAIL: {$message}\n" );
    }
};

$check( ! class_exists( 'IARF_LMS_Translation_Access', false ), 'the access class is loaded in the child process' );

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-workflow.php';
$workflow = new IARF_LMS_Localization_Workflow(
    new IARF_LMS_Language_Registry(),
    new IARF_LMS_Translation_Source_Reader(),
    new IARF_LMS_Course_Revision_Store()
);
$save_denied = new ReflectionMethod( $workflow, 'save_denied' );
$save_denied->setAccessible( true );
$saved = $save_denied->invoke( $workflow, 9, 'pl', 'course', 9 );
$check( is_wp_error( $saved ) && 'translation_access_denied' === $saved->get_error_code() && 403 === $saved->get_error_data()['status'], 'localization save_denied allowed a write without the access service' );

$transition_denied = new ReflectionMethod( $workflow, 'transition_denied' );
$transition_denied->setAccessible( true );
foreach ( [ 'approved', 'in_review', 'draft' ] as $status ) {
    $moved = $transition_denied->invoke( $workflow, 9, 'pl', $status, 'course', 9 );
    $check( is_wp_error( $moved ) && 'translation_access_denied' === $moved->get_error_code() && 403 === $moved->get_error_data()['status'], "localization transition_denied allowed {$status} without the access service" );
}

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-translation-service.php';

$page_service = new IARF_LMS_Page_Translation_Service();
$page_save_denied = new ReflectionMethod( $page_service, 'save_denied' );
$page_save_denied->setAccessible( true );
$page = (object) [ 'syllabus_id' => 2 ];
foreach ( [ 77, 0 ] as $actor_id ) {
    $denied = $page_save_denied->invoke( $page_service, $actor_id, 9, 'pl', $page );
    $check( is_wp_error( $denied ) && 'translation_access_denied' === $denied->get_error_code() && 403 === $denied->get_error_data()['status'], "page translation save_denied allowed actor {$actor_id} without the access service" );
}

$page_status_denied = new ReflectionMethod( $page_service, 'status_denied' );
$page_status_denied->setAccessible( true );
foreach ( [ 'draft', 'in_review', 'ready' ] as $status ) {
    $denied = $page_status_denied->invoke( $page_service, 77, 9, 'pl', $page, $status, 'draft' );
    $check( is_wp_error( $denied ) && 'translation_access_denied' === $denied->get_error_code() && 403 === $denied->get_error_data()['status'], "page translation status_denied allowed {$status} without the access service" );
}

$check( ! class_exists( 'IARF_LMS_Translation_Access', false ), 'the access class was loaded while exercising the guards' );
if ( $failures > 0 ) exit( 1 );
echo "PASS missing-access-class guards\n";
PHP;

$temp_dir = sys_get_temp_dir() . '/lms-translation-missing-access-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated fixture directory.\n" );
	exit( 1 );
}
$child_path = $temp_dir . '/child.php';
if ( file_put_contents( $child_path, $child ) === false ) {
	fwrite( STDERR, "FAIL: Could not write the child fixture.\n" );
	exit( 1 );
}

try {
	$output = array();
	$status = 1;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute the fixed local child fixture against this owned script.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $child_path ) . ' ' . escapeshellarg( $root ) . ' 2>&1', $output, $status );
	$assert( 0 === $status && str_contains( implode( PHP_EOL, $output ), 'PASS missing-access-class guards' ), 'Missing-access-class child failed: ' . implode( PHP_EOL, $output ) );
	fwrite( STDOUT, "PASS LMS translation access missing-class guards ({$assertion_count} assertions)\n" );
} catch ( Throwable $exception ) {
	fwrite( STDERR, 'FAIL: ' . $exception->getMessage() . "\n" );
	exit( 1 );
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: array() as $path ) {
		if ( is_file( $path ) ) unlink( $path );
	}
	rmdir( $temp_dir );
}
