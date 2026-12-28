<?php
/**
 * The per-course `hour_before_reminder` draft-write field.
 *
 * Before the column exists (code deployed, `wp iarf-lms reminder-schema
 * apply --yes` not yet run) the wizard still sends the field on every
 * save: a false or absent value is a no-op equivalent to the default, so
 * ordinary course saves keep working, and only true is refused with a
 * clear schema error. Once the column exists the field writes as a bool
 * like `enable_reminders`.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class Hour_Field_Test_Error {
	private $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	private $message = '';
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
if ( ! class_exists( 'WP_Error' ) ) class_alias( Hour_Field_Test_Error::class, 'WP_Error' );

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_option( $name, $default = false ) { return $GLOBALS['hour_field_options'][ $name ] ?? $default; }

final class Hour_Field_Test_Contributor_Service {
	public static function public_roles() { return array( 'instructor', 'leader', 'speaker', 'host', 'assistant', 'facilitator', 'moderator', 'guest', 'author', 'editor' ); }
}
if ( ! class_exists( 'IARF_LMS_Contributor_Service' ) ) class_alias( Hour_Field_Test_Contributor_Service::class, 'IARF_LMS_Contributor_Service' );

final class Hour_Field_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $columns = array( 'id', 'recording_plan', 'enable_reminders' );
	public function prepare( $query, ...$args ) {
		$index = 0;
		return (string) preg_replace_callback( '/%([sid])/', static function ( $m ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( 'i' === $m[1] ) return '`' . $value . '`';
			if ( 'd' === $m[1] ) return (string) (int) $value;
			return "'" . $value . "'";
		}, $query );
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( preg_match( "/^SHOW COLUMNS FROM `([^`]+)` LIKE '([^']+)'/", $sql, $m ) ) {
			return in_array( $m[2], $this->columns, true ) ? $m[2] : null;
		}
		return null;
	}
}

$GLOBALS['hour_field_options'] = array();
$db = new Hour_Field_DB();
$GLOBALS['wpdb'] = $db;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';

$checks = 0;
function hour_field_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}

$service = ( new ReflectionClass( IARF_LMS_Course_Draft_Write_Service::class ) )->newInstanceWithoutConstructor();

// Before the column exists: true is refused on update and on create.
IARF_LMS_Hour_Before_Reminder_Schema::reset_cache();
$error = $service->validate_course_params( array( 'hour_before_reminder' => true ), false );
hour_field_check( is_wp_error( $error ) && 'hour_before_reminder_schema_unavailable' === $error->get_error_code(), 'a true write before the column exists was not refused on update' );
hour_field_check( 503 === $error->get_error_data()['status'] && str_contains( $error->get_error_message(), 'wp iarf-lms reminder-schema apply --yes' ), 'the refusal does not name the schema command with a 503' );
$error = $service->validate_course_params( array( 'title' => 'Course', 'hour_before_reminder' => true ), true );
hour_field_check( is_wp_error( $error ) && 'hour_before_reminder_schema_unavailable' === $error->get_error_code(), 'a true write before the column exists was not refused on create' );
$error = $service->validate_course_params( array( 'hour_before_reminder' => 1 ), false );
hour_field_check( is_wp_error( $error ) && 'hour_before_reminder_schema_unavailable' === $error->get_error_code(), 'a truthy 1 before the column exists was not refused' );

// Before the column exists: false and absent are accepted no-ops, and no
// column is prepared for writing.
hour_field_check( true === $service->validate_course_params( array( 'hour_before_reminder' => false ), false ), 'a false write before the column exists was refused' );
hour_field_check( true === $service->validate_course_params( array(), false ), 'an absent field before the column exists was refused' );
$data = $service->prepare_course_data( array( 'hour_before_reminder' => false, 'enable_reminders' => true ) );
hour_field_check( ! array_key_exists( 'hour_before_reminder', $data ) && 1 === $data['enable_reminders'], 'a false write before the column exists prepared the missing column' );
$data = $service->prepare_course_data( array( 'hour_before_reminder' => true ) );
hour_field_check( ! array_key_exists( 'hour_before_reminder', $data ), 'a true write before the column exists prepared the missing column instead of failing in validation' );

// After the column exists the field writes as a bool, like enable_reminders.
$db->columns[] = 'hour_before_reminder';
IARF_LMS_Hour_Before_Reminder_Schema::reset_cache();
hour_field_check( true === $service->validate_course_params( array( 'hour_before_reminder' => true ), false ), 'a true write with the column present was refused' );
hour_field_check( true === $service->validate_course_params( array( 'title' => 'Course', 'hour_before_reminder' => false ), true ), 'a false write with the column present was refused' );
$data = $service->prepare_course_data( array( 'hour_before_reminder' => true ) );
hour_field_check( 1 === $data['hour_before_reminder'], 'a true write with the column present did not prepare 1' );
$data = $service->prepare_course_data( array( 'hour_before_reminder' => false ) );
hour_field_check( 0 === $data['hour_before_reminder'], 'a false write with the column present did not prepare 0' );
$data = $service->prepare_course_data( array() );
hour_field_check( ! array_key_exists( 'hour_before_reminder', $data ), 'an absent field with the column present prepared a value' );

echo "LMS hour-before course field: {$checks} checks passed.\n";
