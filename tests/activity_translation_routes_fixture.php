<?php
/** Disposable native-boundary doubles; no WordPress database or provider access. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
    public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200, private array $headers = [] ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ) { $this->data = $data; }
    public function get_status() { return $this->status; }
    public function get_headers() { return $this->headers; }
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
    public function set_headers( $headers ) { $this->headers = $headers; }
}
final class WP_REST_Request {
    private array $defaults = [];
    public function __construct( private string $method, private string $route, private array $params = [] ) {}
    public function get_route() { return $this->route; }
    public function get_method() { return $this->method; }
    public function set_default_params( array $params ) { $this->defaults = $params; }
    public function get_params() { return array_merge( $this->defaults, $this->params ); }
    public function get_param( $key ) { return $this->get_params()[ $key ] ?? null; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function apply_filters( $hook, $value, ...$args ) { return $GLOBALS['translation_filters'][ $hook ] ?? $value; }
function do_action( ...$args ) {}
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function rest_convert_error_to_response( $error ) { return new WP_REST_Response( [ 'code' => $error->get_error_code() ], $error->get_error_data()['status'] ?? 400 ); }
function get_current_user_id() { return $GLOBALS['translation_actor'] ?? 17; }
function current_user_can( $capability ) { return $GLOBALS['translation_admin'] ?? true; }
function iarf_network_enabled_registry_languages() { return [ 'en', 'pl', 'de' ]; }
function update_option( $name, $value, $autoload = null ) { IARF_Activity_Translation_Schema::$enabled = (bool) $value; return true; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_rest_route( $namespace, $path, $endpoints ) { $GLOBALS['translation_routes'][ '/' . $namespace . $path ] = $endpoints; }
/** Deliberately small independent JSON-schema fixture, not a claim of native validation. */
function rest_validate_value_from_schema( $value, $schema, $path = '' ) {
    if ( isset( $schema['oneOf'] ) ) {
        $matches = 0;
        foreach ( $schema['oneOf'] as $branch ) if ( true === rest_validate_value_from_schema( $value, $branch, $path ) ) $matches++;
        if ( 1 !== $matches ) return new WP_Error( 'schema_one_of' );
    }
    $type = $schema['type'] ?? '';
    $valid = match ( $type ) {
        'object' => is_array( $value ), 'array' => is_array( $value ) && array_is_list( $value ),
        'integer' => is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ), 'boolean' => is_bool( $value ), 'string' => is_string( $value ), default => true,
    };
    if ( ! $valid || ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) ) return new WP_Error( 'schema_type' );
    if ( 'object' === $type ) {
        foreach ( $schema['required'] ?? [] as $field ) if ( ! array_key_exists( $field, $value ) ) return new WP_Error( 'schema_required' );
        if ( false === ( $schema['additionalProperties'] ?? true ) && array_diff( array_keys( $value ), array_keys( $schema['properties'] ?? [] ) ) ) return new WP_Error( 'schema_unknown' );
        foreach ( $value as $key => $item ) if ( isset( $schema['properties'][ $key ] ) ) {
            $valid = rest_validate_value_from_schema( $item, $schema['properties'][ $key ], $path . '.' . $key ); if ( is_wp_error( $valid ) ) return $valid;
        }
    }
    if ( 'array' === $type ) {
        if ( count( $value ) < ( $schema['minItems'] ?? 0 ) || count( $value ) > ( $schema['maxItems'] ?? PHP_INT_MAX ) ) return new WP_Error( 'schema_count' );
        if ( ! empty( $schema['uniqueItems'] ) && count( array_unique( $value, SORT_REGULAR ) ) !== count( $value ) ) return new WP_Error( 'schema_unique' );
        foreach ( $value as $item ) { $valid = rest_validate_value_from_schema( $item, $schema['items'] ?? [], $path ); if ( is_wp_error( $valid ) ) return $valid; }
    }
    if ( 'integer' === $type && ( $value < ( $schema['minimum'] ?? PHP_INT_MIN ) || $value > ( $schema['maximum'] ?? PHP_INT_MAX ) ) ) return new WP_Error( 'schema_range' );
    if ( 'string' === $type && ( strlen( $value ) < ( $schema['minLength'] ?? 0 ) || strlen( $value ) > ( $schema['maxLength'] ?? PHP_INT_MAX ) || ( isset( $schema['pattern'] ) && ! preg_match( '~' . $schema['pattern'] . '~', $value ) ) ) ) return new WP_Error( 'schema_string' );
    return true;
}
final class IARF_Content_Translation_Schema {
    public static bool $enabled = true;
    public static bool $ready = true;
    public static int $installs = 0;
    public static function status() { return [ 'ready' => self::$ready, 'enabled' => self::$enabled, 'schema_version' => 1, 'contract_version' => 1 ]; }
    public static function install() { self::$installs++; self::$ready = true; return true; }
}
final class IARF_Activity_Translation_Schema {
    public static bool $enabled = true;
    public static bool $ready = true;
    public static int $installs = 0;
    public static function status() { return [ 'ready' => self::$ready, 'enabled' => self::$enabled, 'schema_version' => 1, 'contract_version' => 1 ]; }
    public static function install() { self::$installs++; self::$ready = true; return true; }
}
final class TranslationFixtureService {
    public array $calls = [];
    public $views = [];
    public function execute( $action, $args, $actor ) { $this->calls[] = [ $action, $args, $actor ]; return [ 'action' => $action, 'actor' => $actor ]; }
    public function resolve_for_view( $ids, $language, $actor ) { $this->calls[] = [ $ids, $language, $actor ]; return $this->views; }
}
final class TranslationFixtureRuns {
    public array $calls = [];
    public function execute( ...$args ) { $this->calls[] = $args; return [ 'resource' => $args[3], 'actor' => $args[2] ]; }
}
function translation_assert( bool $value, string $description ): void {
    if ( ! $value ) throw new RuntimeException( $description );
    $GLOBALS['translation_assertions'] = ( $GLOBALS['translation_assertions'] ?? 0 ) + 1;
}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-controller.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-projection.php';
