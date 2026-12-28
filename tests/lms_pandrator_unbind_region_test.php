<?php
/** Unbinding one regional or script language is refused while its corrections are still queued. */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function user_can( $user_id, $capability ): bool { return 1 === (int) $user_id && 'manage_options' === $capability; }

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $value ): string { return strtolower( str_replace( '_', '-', trim( (string) $value ) ) ); }
}

/** The subtitle store as the unbind checks read it: one branch bound as pt-br, with one correction waiting. */
final class IARF_Pandrator_Subtitle_Store {
	public static function ready(): bool { return true; }
	public static function imports_ready(): bool { return false; }
	public static function primary( string $tag ): string {
		$code = strtolower( (string) strtok( str_replace( '_', '-', trim( $tag ) ), '-' ) );
		return 1 === preg_match( '/^[a-z]{2,8}$/D', $code ) ? $code : '';
	}
	public static function bound_languages(): array {
		return array( array( 'binding_id' => 5, 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'language_code' => 'pt-br', 'branch_id' => 'branch-br' ) );
	}
	public static function outbox_entries( array $states ): array {
		unset( $states );
		return array( array( 'binding_id' => 5, 'language_code' => 'pt-br', 'branch_id' => 'branch-br', 'state' => 'waiting' ) );
	}
	public static function import_entries( array $states ): array {
		unset( $states );
		return array();
	}
}

/** Answers no rows: the checks under test return before any row is read. */
final class Pandrator_Unbind_Region_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public function prepare( string $query, ...$args ): string { unset( $args ); return $query; }
	public function get_row( string $query, $output = null ) { unset( $query, $output ); return null; }
	public function get_results( string $query, $output = null ) { unset( $query, $output ); return array(); }
}
$GLOBALS['wpdb'] = new Pandrator_Unbind_Region_Test_DB();

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-pandrator-binding-service.php';

$failures = 0;
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
};

$service = new IARF_LMS_Pandrator_Binding_Service( null );
$base    = array( 'course_id' => 1, 'entity_type' => 'syllabus', 'entity_id' => 5, 'timeline_group' => 'original', 'expected_revision' => 7 );

$refused = $service->unbind( $base + array( 'language' => 'pt-BR' ), 1 );
$check( is_wp_error( $refused ) && 'pandrator_entries_waiting' === $refused->get_error_code(), 'unbinding pt-BR with a correction waiting is refused' );

$other = $service->unbind( $base + array( 'language' => 'pt-PT' ), 1 );
$check( ! is_wp_error( $other ) || 'pandrator_entries_waiting' !== $other->get_error_code(), 'a language that is not bound is not held by the pt-br correction' );

if ( $failures > 0 ) {
	exit( 1 );
}
echo "Pandrator unbind of a regional language test passed.\n";
