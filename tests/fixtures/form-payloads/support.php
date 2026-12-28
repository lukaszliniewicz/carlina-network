<?php
/**
 * Helpers for the shared form payload fixtures in this folder.
 *
 * Each fixture holds a JSON body that the app must send for a form, and what the
 * server must do with it. The PHP tests run every body through the route's own args
 * (taken from the controller's register_routes(), not copied), with the rules that
 * WP_REST_Request::sanitize_params() applies to a JSON body, and then through the
 * handler's normaliser. They need WordPress core: WP_CORE_PATH, or the folders that
 * tests/lms_page_wp_core.php searches.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 3 ) . '/' );
}

// WP_Error and the REST response come from the pinned core, loaded in form_payloads_load_core().

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	// Formats the count in a schema message only (wp-includes/formatting.php, without locale).
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}

if ( ! function_exists( '_n' ) ) {
	// The untranslated plural: schema messages use it; the tests compare codes, not wording.
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	// Core's enum message encodes its list with this; the encoding is not under test.
	function wp_json_encode( $value, $options = 0, $depth = 512 ) {
		return json_encode( $value, $options, $depth );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	// Some plugin files register their routes in a rest_api_init closure; form_payloads_hook_route_args() runs it.
	function add_action( $hook, $callback, ...$rest ) {
		$GLOBALS['form_payloads_actions'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	// Route registration attaches filters; no filter runs in these tests.
	function add_filter( ...$args ) { return true; }
}

if ( ! function_exists( '_doing_it_wrong' ) ) {
	function _doing_it_wrong( ...$args ) {}
}

if ( ! function_exists( 'do_action' ) ) {
	// WP_Error::add() fires wp_error_added; no hooks are registered in these tests.
	function do_action( ...$args ) {}
}

/** Loads WordPress's REST functions from the pinned core, once per process. */
function form_payloads_load_core(): void {
	static $loaded = false;
	if ( $loaded ) {
		return;
	}
	require_once dirname( __DIR__, 2 ) . '/lms_page_wp_core.php';
	$core = iarf_lms_page_wp_core();
	if ( '' === $core || ! is_file( $core . '/wp-includes/rest-api.php' ) ) {
		fwrite( STDERR, "FAIL form payloads: no WordPress core with wp-includes/rest-api.php (set WP_CORE_PATH).\n" );
		exit( 1 );
	}
	require_once $core . '/wp-includes/class-wp-error.php';
	require_once $core . '/wp-includes/class-wp-http-response.php';
	require_once $core . '/wp-includes/rest-api.php';
	require_once $core . '/wp-includes/rest-api/class-wp-rest-response.php';
	require_once $core . '/wp-includes/rest-api/class-wp-rest-request.php';
	require_once $core . '/wp-includes/rest-api/endpoints/class-wp-rest-controller.php';
	require_once $core . '/wp-includes/rest-api/class-wp-rest-server.php';
	// Helpers that the core files named in them do not load here. They are defined only
	// when the core has not defined them, so the real ones win wherever they exist.
	if ( ! function_exists( 'absint' ) ) {
		// Copied from wp-includes/load.php: the HTTP response classes use it for status codes.
		function absint( $maybeint ): int {
			if ( is_float( $maybeint ) ) {
				if ( ! is_finite( $maybeint ) ) {
					return 0;
				}

				if ( $maybeint <= (float) PHP_INT_MIN || $maybeint >= (float) PHP_INT_MAX ) {
					return PHP_INT_MAX;
				}
			}

			$maybeint = (int) $maybeint;

			if ( PHP_INT_MIN === $maybeint ) {
				return PHP_INT_MAX;
			}

			return abs( $maybeint );
		}
	}
	if ( ! function_exists( 'wp_is_json_media_type' ) ) {
		// Copied from wp-includes/load.php: WP_REST_Request reads a body as JSON only for these media types.
		function wp_is_json_media_type( $media_type ) {
			return (bool) preg_match( '/(^|\s|,)application\/([\w!#\$&\-\^\.\+]+\+)?json(\+oembed)?($|\s|;|,)/i', (string) $media_type );
		}
	}
	if ( ! function_exists( 'wp_parse_args' ) ) {
		function wp_parse_args( $args, $defaults = array() ) {
			return array_merge( (array) $defaults, (array) $args );
		}
	}
	if ( ! function_exists( 'wp_is_numeric_array' ) ) {
		// Copied from wp-includes/functions.php: the REST schema code uses it to tell lists from objects.
		function wp_is_numeric_array( $data ): bool {
			if ( ! is_array( $data ) ) {
				return false;
			}
			foreach ( array_keys( $data ) as $key ) {
				if ( is_string( $key ) ) {
					return false;
				}
			}
			return true;
		}
	}
	if ( ! function_exists( '_canonical_charset' ) ) {
		// Copied from wp-includes/functions.php: the HTML escaping that sanitize_text_field() uses calls it.
		function _canonical_charset( $charset ) {
			if ( is_utf8_charset( $charset ) ) {
				return 'UTF-8';
			}
			if ( 0 === strcasecmp( 'iso-8859-1', $charset ) || 0 === strcasecmp( 'iso8859-1', $charset ) ) {
				return 'ISO-8859-1';
			}
			return $charset;
		}
	}
	if ( ! function_exists( 'wp_parse_list' ) ) {
		function wp_parse_list( $input ): array {
			if ( is_array( $input ) ) {
				return $input;
			}
			return array_values( array_filter( preg_split( '/[\s,]+/', (string) $input ) ?: array(), 'strlen' ) );
		}
	}
	$loaded = true;
}

/** Holds the routes that register_rest_route() passes to the server. */
final class Form_Payloads_Route_Capture {
	/** @var array<string, list<array<string, mixed>>> */
	public array $routes = array();

	/** register_rest_route() passes the namespace and then the full route, such as /iarf/v1/activity. */
	public function register_route( $namespace, $route, $args, $override = false ) {
		$endpoints = isset( $args['methods'] ) || isset( $args['callback'] ) ? array( $args ) : $args;
		foreach ( $endpoints as $endpoint ) {
			$this->routes[ $route ][] = $endpoint;
		}
		return true;
	}
}

/**
 * The args that WordPress would hold for one route and method, as its controller
 * registers them. A fixture route may name an id as {id}, which matches the
 * registered pattern (?P<id>\d+).
 *
 * @return array<string, array<string, mixed>>
 */
/**
 * Loads the plugin's own classes on first use. A controller builds its routes from helper classes
 * kept in other files, so the file that declares each class is found once per run.
 */
function form_payloads_autoload_plugin(): void {
	static $registered = false;
	if ( $registered ) {
		return;
	}
	$registered = true;
	$root       = dirname( __DIR__, 3 ) . '/wp-content/plugins/iarf-network/inc';
	$map        = array();
	$files      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		$path = $file->getPathname();
		if ( 'php' !== $file->getExtension() || str_contains( $path, '/node_modules/' ) || str_contains( $path, '/vendor/' ) ) {
			continue;
		}
		if ( preg_match_all( '/^\s*(?:final\s+|abstract\s+)?(?:class|trait|interface)\s+(\w+)/m', (string) file_get_contents( $path ), $m ) ) {
			foreach ( $m[1] as $name ) {
				$map[ $name ] ??= $path;
			}
		}
	}
	spl_autoload_register(
		static function ( string $class ) use ( $map ): void {
			if ( isset( $map[ $class ] ) ) {
				require_once $map[ $class ];
			}
		}
	);
}

function form_payloads_route_args( string $controller_file, string $class, string $route, string $method ): array {
	form_payloads_load_core();
	form_payloads_autoload_plugin();
	require_once $controller_file;

	$capture                   = new Form_Payloads_Route_Capture();
	$GLOBALS['wp_rest_server'] = $capture;
	$controller                = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	$controller->register_routes();

	// Routes are registered with "\d+" or "[\d]+"; both mean digits.
	$same  = static fn( string $p ): string => str_replace( '[\d]+', '\d+', $p );
	$found = array();
	$pattern = $same( (string) preg_replace( '/\{(\w+)\}/', '(?P<$1>\d+)', $route ) );
	foreach ( $capture->routes as $registered => $endpoints ) {
		if ( $same( (string) $registered ) === $pattern ) {
			$found = array_merge( $found, $endpoints );
		}
	}
	foreach ( $found as $endpoint ) {
		$methods = array_map( 'trim', explode( ',', strtoupper( (string) ( $endpoint['methods'] ?? '' ) ) ) );
		if ( in_array( strtoupper( $method ), $methods, true ) ) {
			return $endpoint['args'] ?? array();
		}
	}
	fwrite( STDERR, "FAIL form payloads: no {$method} endpoint registered for {$route} ({$pattern})\n" );
	exit( 1 );
}

/**
 * The body as WordPress's own request object reads it. has_valid_params() refuses a
 * missing required argument and any value a validate_callback refuses. sanitize_params()
 * then runs each argument that is present through its sanitize_callback, or through
 * rest_parse_request_arg() where the route sets none. Only after both does a handler
 * read the JSON with get_json_params().
 *
 * @param array<string, mixed>                $body
 * @param array<string, array<string, mixed>> $args
 * @return array<string, mixed>|WP_Error
 */
function form_payloads_wp_request_params( array $body, array $args, string $method = 'POST', string $route = '/', array $url = array() ): array|WP_Error {
	form_payloads_load_core();
	$request = new WP_REST_Request( $method, $route, array( 'args' => $args ) );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) json_encode( $body, JSON_UNESCAPED_UNICODE ) );
	// A route's {id} arrives as a URL parameter, which WordPress checks as it checks the body.
	$request->set_url_params( $url );

	$valid = $request->has_valid_params();
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$sanitized = $request->sanitize_params();
	if ( is_wp_error( $sanitized ) ) {
		return $sanitized;
	}
	$params = $request->get_json_params();
	if ( ! is_array( $params ) ) {
		return new WP_Error( 'form_payloads_body_not_json', 'The body was not read as a JSON object.', array( 'status' => 400 ) );
	}
	return $params;
}

/**
 * One body through the request rules, then through the handler's normaliser.
 *
 * @param array<string, mixed>                $body
 * @param array<string, array<string, mixed>> $args
 * @param callable(array<string, mixed>): mixed $normalise
 * @return array{status: int, code: string, params: array<string, mixed>}
 */
function form_payloads_gate( array $body, array $args, callable $normalise, string $method = 'POST', string $route = '/', array $url = array() ): array {
	$params = form_payloads_wp_request_params( $body, $args, $method, $route, $url );
	if ( is_wp_error( $params ) ) {
		return array( 'status' => 400, 'code' => $params->get_error_code(), 'params' => array() );
	}
	$normal = $normalise( $params );
	if ( is_wp_error( $normal ) ) {
		$data = $normal->get_error_data();
		return array(
			'status' => is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400,
			'code'   => $normal->get_error_code(),
			'params' => array(),
		);
	}
	return array( 'status' => 200, 'code' => '', 'params' => is_array( $normal ) ? $normal : array() );
}

/** @return array<string, mixed> */
function form_payloads_fixture( string $name ): array {
	$data = json_decode( (string) file_get_contents( __DIR__ . '/' . $name . '.json' ), true, 512, JSON_THROW_ON_ERROR );
	if ( ! is_array( $data ) || ! isset( $data['route'], $data['method'], $data['cases'] ) ) {
		fwrite( STDERR, "FAIL form payloads: {$name}.json does not have the fixture shape\n" );
		exit( 1 );
	}
	return $data;
}

/** The value as JSON with object keys in order, so that the order a store keeps keys in does not matter. */
function form_payloads_canonical_json( mixed $value ): string {
	return (string) json_encode( form_payloads_sort_keys( $value ), JSON_UNESCAPED_UNICODE );
}

function form_payloads_sort_keys( mixed $value ): mixed {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	foreach ( $value as $key => $item ) {
		$value[ $key ] = form_payloads_sort_keys( $item );
	}
	if ( ! array_is_list( $value ) ) {
		ksort( $value );
	}
	return $value;
}

/**
 * Runs every case of one fixture and exits non-zero on a mismatch. A case with a
 * "known_problem" is reported and does not fail the run.
 *
 * @param callable(array<string, mixed>): mixed $normalise
 */
function form_payloads_run( string $name, string $controller_file, ?string $class, callable $normalise ): void {
	$fixture = form_payloads_fixture( $name );
	// A null class means the file registers its routes from a rest_api_init closure.
	$args    = null === $class
		? form_payloads_hook_route_args( $controller_file, $fixture['route'], $fixture['method'] )
		: form_payloads_route_args( $controller_file, $class, $fixture['route'], $fixture['method'] );
	$failed  = 0;

	foreach ( $fixture['cases'] as $case ) {
		$result = form_payloads_gate( $case['body'], $args, $normalise, $fixture['method'], $fixture['route'], $case['url'] ?? array() );
		$problem = null;
		if ( $result['status'] !== $case['expect']['status'] ) {
			$problem = "status {$result['status']} ({$result['code']}), expected {$case['expect']['status']}";
		}
		// A refusal names the layer that made it: rest_invalid_param is WordPress's schema check, the other codes are the handler's own.
		if ( null === $problem && isset( $case['expect']['code'] ) && $result['code'] !== $case['expect']['code'] ) {
			$problem = "refused as {$result['code']}, expected {$case['expect']['code']}";
		}
		// The status is reported first; the saved fields are only compared when the status matches.
		foreach ( null === $problem ? ( $case['expect']['saved'] ?? array() ) : array() as $key => $expected ) {
			$actual = form_payloads_canonical_json( $result['params'][ $key ] ?? null );
			if ( $actual !== form_payloads_canonical_json( $expected ) ) {
				$problem = "saved {$key} is {$actual}, expected " . form_payloads_canonical_json( $expected );
				break;
			}
		}
		if ( null === $problem ) {
			continue;
		}
		if ( isset( $case['known_problem'] ) ) {
			fwrite( STDOUT, "KNOWN {$name} / {$case['name']}: {$problem} ({$case['known_problem']})\n" );
			continue;
		}
		++$failed;
		fwrite( STDERR, "FAIL {$name} / {$case['name']}: {$problem}\n" );
	}

	if ( $failed > 0 ) {
		exit( 1 );
	}
	fwrite( STDOUT, "ok {$name}: " . count( $fixture['cases'] ) . " cases\n" );
}

/**
 * The argument rules of one route that a file registers from a rest_api_init closure. The closure runs
 * against the capture server, so the rules are the ones the request meets.
 */
function form_payloads_hook_route_args( string $file, string $route, string $method ): array {
	form_payloads_load_core();
	form_payloads_autoload_plugin();
	// The file's add_action() calls are kept once, so each call can replay them into its own capture.
	static $hooks = array();
	if ( ! isset( $hooks[ $file ] ) ) {
		$GLOBALS['form_payloads_actions'] = array();
		require_once $file;
		$hooks[ $file ] = $GLOBALS['form_payloads_actions'];
	}
	$capture                   = new Form_Payloads_Route_Capture();
	$GLOBALS['wp_rest_server'] = $capture;
	foreach ( $hooks[ $file ]['rest_api_init'] ?? array() as $callback ) {
		$callback();
	}
	$same  = static fn( string $p ): string => str_replace( '[\d]+', '\d+', $p );
	$found = array();
	foreach ( $capture->routes as $registered => $endpoints ) {
		if ( $same( (string) $registered ) === $same( (string) preg_replace( '/\{(\w+)\}/', '(?P<$1>\d+)', $route ) ) ) {
			$found = array_merge( $found, $endpoints );
		}
	}
	foreach ( $found as $endpoint ) {
		$methods = array_map( 'trim', explode( ',', strtoupper( (string) ( $endpoint['methods'] ?? '' ) ) ) );
		if ( in_array( strtoupper( $method ), $methods, true ) ) {
			return $endpoint['args'] ?? array();
		}
	}
	throw new RuntimeException( "form payloads: no {$method} endpoint registered for {$route}" );
}

