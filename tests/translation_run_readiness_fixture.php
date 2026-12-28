<?php
/**
 * Contract revision 2: lean runs are unavailable, never a crash.
 *
 * A separate process, because one process cannot carry both the real vendored
 * contract and a stub of the same class.
 */
declare( strict_types=1 );
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
final class WP_Error {
    public function __construct( private string $code, private string $message = '', private $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function user_can( int $actor, string $capability ): bool { return 'manage_options' === $capability; }
function wp_salt( string $scheme ): string { return str_repeat( 'salt', 16 ); }
function apply_filters( $hook, $value, ...$args ) { return $value; }
final class IARF_Translation_Contract_V1 {
    public const REVISION = 2;
    public static function normalize_language( string $value ): string { return 'en' === $value || 'pl' === $value ? $value : throw new InvalidArgumentException(); }
    public static function fingerprint( array $value ): string { return hash( 'sha256', json_encode( $value, JSON_THROW_ON_ERROR ) ); }
    public static function limits( array $requested = [] ): array { return [ 'max_units' => 8, 'max_source_bytes' => 32768, 'max_packet_bytes' => 65536, 'max_context_bytes' => 16384, 'max_output_bytes' => 262144 ]; }
    public static function manifest(): array { return [ 'protocol_version' => 'translation/v1', 'limits' => self::limits() ]; }
    // A revision-2 contract that still advertises the lean API: only REVISION may refuse it.
    public static function lean_limits( array $requested = [], int $owner_max_units = 8 ): array { return self::limits(); }
    public static function glossary( array $entries ): array { return $entries; }
    public static function manifest_lean( string $kind, string $unit_pattern, array $fields, array $instructions = [], array $options = [] ): array { return [ 'protocol_hash' => str_repeat( 'a', 64 ), 'limits' => self::limits() ]; }
    public static function lean_unit( array $manifest, string $unit_id, array $texts, array $options = [] ): array { return [ 'unit_id' => $unit_id ] + $texts; }
    public static function lean_packet( array $manifest, array $units, array $context = [], bool $with_manifest = false ): array { return [ 'protocol_hash' => $manifest['protocol_hash'], 'units' => $units ]; }
}
final class IARF_Activity_Translation_Schema {
    public static function tables( $db = null ): array { return [ 'runs' => 'test_runs', 'batches' => 'test_batches', 'translations' => 'test_translations' ]; }
    public static function status( $db = null ): array { return [ 'ready' => true, 'enabled' => true ]; }
}
final class IARF_Content_Translation_Schema {
    public static function status( $db = null ): array { return [ 'ready' => true, 'enabled' => true ]; }
}
final class IARF_Activity_Translation_Content {
    public static function validate( string $source, string $target ): string { return $target; }
}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-run-service.php';

$service = new IARF_Translation_Run_Service( new stdClass(), null );
$start = $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => 'revision-two' ], 1, 'resource' );
if ( ! is_wp_error( $start ) || 'translation_run_unavailable' !== $start->get_error_code() || 503 !== (int) ( $start->get_error_data()['status'] ?? 0 ) ) {
    fwrite( STDERR, 'start did not report translation_run_unavailable: ' . json_encode( $start ) . "\n" );
    exit( 1 );
}
$overview = $service->execute( 'overview', [ 'target_language' => 'pl' ], 1, 'resource' );
if ( ! is_wp_error( $overview ) || 'translation_run_unavailable' !== $overview->get_error_code() || 503 !== (int) ( $overview->get_error_data()['status'] ?? 0 ) ) {
    fwrite( STDERR, 'overview did not report translation_run_unavailable: ' . json_encode( $overview ) . "\n" );
    exit( 1 );
}
echo "revision-2 readiness refused cleanly\n";
