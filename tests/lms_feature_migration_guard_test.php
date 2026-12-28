<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$GLOBALS['iarf_feature_guard_options'] = [
    'iarf_lms_localization_migration_pending' => '1',
    'iarf_lms_db_version' => '1.10.0',
    'iarf_lms_intro_html' => 'before',
    'iarf_lms_async_publication_enabled' => '0',
    'iarf_lms_localization_editor_enabled' => '0',
    'iarf_lms_localized_public_reads_enabled' => '0',
    'iarf_lms_async_publication_canary_course_ids' => [],
    'iarf_lms_localization_canary_course_ids' => [],
    'iarf_lms_localized_public_canary_course_ids' => [],
];

function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
function get_option( string $name, $default = false ) { return $GLOBALS['iarf_feature_guard_options'][$name] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['iarf_feature_guard_options'][$name] = $value;
    return true;
}
function absint( $value ): int { return abs( (int) $value ); }
function rest_ensure_response( $value ) { return $value; }
function iarf_dispatch_admin_rest_command( $command, $request, $payload = null ) {
    if ( 'lms.settings.update' !== $command ) {
        return new WP_Error( 'unexpected_command', 'Unexpected admin command in test.' );
    }
    $params = is_array( $payload ) ? $payload : $request->get_json_params();
    return $GLOBALS['iarf_feature_guard_controller']->apply_settings_payload( $params );
}

final class IARF_Feature_Guard_Request {
    private array $params;
    public function __construct( array $params ) { $this->params = $params; }
    public function get_json_params(): array { return $this->params; }
}

function assert_lms_feature_guard( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS feature migration guard test failed: {$message}\n" );
        exit( 1 );
    }
}

// The settings answer carries the default organiser from the course service, which these tests do not load.
if ( ! class_exists( 'IARF_Course_Service', false ) ) {
	final class IARF_Course_Service {
		public static function default_organiser_summary(): ?array {
			return null;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-structure-gate.php';
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$GLOBALS['iarf_feature_guard_controller'] = $controller;
$feature_enabled = new ReflectionMethod( IARF_LMS_API_Controller::class, 'feature_enabled' );
$feature_enabled->setAccessible( true );
$pending_settings = $controller->get_settings();
assert_lms_feature_guard( isset( $pending_settings['localization_migration_ready'] ) && false === $pending_settings['localization_migration_ready'], 'settings UI cannot explain why localization controls are disabled' );

$blocked = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'intro_html' => 'must-not-partially-save',
    'async_publication_enabled' => true,
] ) );
assert_lms_feature_guard( $blocked instanceof WP_Error && 'lms_migration_pending' === $blocked->get_error_code(), 'global activation was not blocked' );
assert_lms_feature_guard( 'before' === get_option( 'iarf_lms_intro_html' ), 'a rejected activation partially changed settings' );

$blocked_canary = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'localized_public_canary_course_ids' => [ 42 ],
] ) );
assert_lms_feature_guard( $blocked_canary instanceof WP_Error && 'lms_migration_pending' === $blocked_canary->get_error_code(), 'canary activation bypassed migration readiness' );
assert_lms_feature_guard( [] === get_option( 'iarf_lms_localized_public_canary_course_ids' ), 'a rejected canary was stored' );

$blocked_course_texts = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'course_structure_enabled' => true,
] ) );
assert_lms_feature_guard( $blocked_course_texts instanceof WP_Error && 'lms_migration_pending' === $blocked_course_texts->get_error_code(), 'course texts were switched on while a migration was pending' );
assert_lms_feature_guard( null === get_option( 'iarf_lms_course_structure_enabled', null ), 'a rejected course texts switch was stored' );

$GLOBALS['iarf_feature_guard_options']['iarf_lms_async_publication_enabled'] = '1';
assert_lms_feature_guard( false === $feature_enabled->invoke( $controller, 'async_publication', 0 ), 'a stale stored flag reads as enabled while migration is pending' );

$disabled = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'intro_html' => 'safe-update',
    'async_publication_enabled' => false,
    'localized_public_canary_course_ids' => [],
] ) );
assert_lms_feature_guard( is_array( $disabled ) && ! empty( $disabled['success'] ), 'safe disabling/clearing was blocked' );
assert_lms_feature_guard( '0' === get_option( 'iarf_lms_async_publication_enabled' ), 'the feature could not be disabled during migration' );
assert_lms_feature_guard( 'safe-update' === get_option( 'iarf_lms_intro_html' ), 'unrelated safe settings could not be updated' );

$GLOBALS['iarf_feature_guard_options']['iarf_lms_localization_migration_pending'] = '0';
$GLOBALS['iarf_feature_guard_options']['iarf_lms_db_version'] = '1.11.1';
$enabled = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'async_publication_enabled' => true,
    'localization_canary_course_ids' => [ 7, 7, 0 ],
] ) );
assert_lms_feature_guard( is_array( $enabled ) && ! empty( $enabled['success'] ), 'activation remained blocked after migration completed' );
assert_lms_feature_guard( true === $feature_enabled->invoke( $controller, 'async_publication', 0 ), 'ready global flag did not read enabled' );
assert_lms_feature_guard( [ 7 ] === get_option( 'iarf_lms_localization_canary_course_ids' ), 'ready canary IDs were not normalized and stored' );
$ready_settings = $controller->get_settings();
assert_lms_feature_guard( true === $ready_settings['localization_migration_ready'], 'settings UI remains migration-blocked after readiness' );

$course_texts = $controller->update_settings( new IARF_Feature_Guard_Request( [
    'course_structure_enabled' => true,
] ) );
assert_lms_feature_guard( is_array( $course_texts ) && ! empty( $course_texts['success'] ), 'course texts could not be switched on once the migration was done' );
assert_lms_feature_guard( '1' === get_option( 'iarf_lms_course_structure_enabled' ), 'the course texts switch was not stored' );
assert_lms_feature_guard( true === $controller->get_settings()['course_structure_enabled'], 'settings do not show the course texts switch' );

echo "LMS feature migration guard test passed.\n";
