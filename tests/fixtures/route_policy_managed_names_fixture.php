<?php

/**
 * Runs the two places that decide by the name of a route's namespace alone, with the real classes over stand-ins:
 *
 * - the plugin loader's fallback, which refuses every managed route when the route policy could not be read;
 * - the gate that holds a member who still has to complete their profile.
 *
 * The loader runs over a stage: each file it requires is empty, apart from the policy classes in inc/security. The
 * stage has no route policy to read, so the loader takes its fallback.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['managed_names'] = [ 'filters' => [], 'calls' => [], 'plugin' => '' ];

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool {
    return $value instanceof WP_Error;
}

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['managed_names']['filters'][ $tag ][ $priority ][] = [ $callback, $accepted_args ];
    return true;
}

function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return add_filter( $tag, $callback, $priority, $accepted_args );
}

function apply_filters( string $tag, mixed $value, mixed ...$extra ): mixed {
    $GLOBALS['managed_names']['calls'][ $tag ] = ( $GLOBALS['managed_names']['calls'][ $tag ] ?? 0 ) + 1;
    $callbacks = $GLOBALS['managed_names']['filters'][ $tag ] ?? [];
    ksort( $callbacks );
    foreach ( $callbacks as $at_priority ) {
        foreach ( $at_priority as [ $callback, $accepted ] ) {
            $value = $callback( ...array_slice( [ $value, ...$extra ], 0, $accepted ) );
        }
    }
    return $value;
}

/** The loader asks for its plugin's folder and gets the stage. */
function plugin_dir_path( string $file ): string {
    return 'managed-names-stage://plugin/';
}

// The member of these tests is approved and is marked as owing required profile fields, so the gate holds them.
function get_current_user_id(): int {
    return 11;
}

function iarf_user_approval_status( int $user_id ): string {
    return 'approved';
}

function get_user_meta( int $user_id, string $key, bool $single = false ): mixed {
    return $key === IARF_Profile_Completion_Service::MARKER ? '1' : '';
}

function current_user_can( string $capability ): bool {
    return false;
}

final class Managed_Names_Stage_End extends RuntimeException {}

/** The stage: a policy class is the plugin's own file, inc/security-core.php ends the run, and any other file is empty. */
final class Managed_Names_Stage {
    public $context;
    private string $code = '';
    private int $position = 0;

    public function stream_open( string $path ): bool {
        $file = substr( $path, strlen( plugin_dir_path( '' ) ) );
        $this->code = '<?php ';
        if ( str_starts_with( $file, 'inc/security/' ) ) {
            $this->code .= 'require_once ' . var_export( $GLOBALS['managed_names']['plugin'] . '/' . $file, true ) . ';';
        } elseif ( $file === 'inc/security-core.php' ) {
            $this->code .= 'throw new Managed_Names_Stage_End();';
        }
        return true;
    }

    public function stream_read( int $count ): string {
        $part = substr( $this->code, $this->position, $count );
        $this->position += strlen( $part );
        return $part;
    }

    public function stream_eof(): bool {
        return $this->position >= strlen( $this->code );
    }

    public function stream_stat(): array {
        return [];
    }

    public function stream_set_option(): bool {
        return false;
    }

    public function url_stat(): bool {
        return false;
    }
}

/**
 * Load the plugin's policy classes, its gate, and the fallback its loader registers when the policy cannot be read.
 */
function managed_names_load( string $plugin ): void {
    $GLOBALS['managed_names']['plugin'] = $plugin;
    stream_wrapper_register( 'managed-names-stage', Managed_Names_Stage::class );
    // The loader also starts services that have no part in this; each is an object that accepts any call.
    $stand_in = static function ( string $class ): void {
        if ( str_starts_with( $class, 'IARF_' ) ) {
            eval( "final class {$class} { public function __call( \$name, \$arguments ) { return new self(); } public static function __callStatic( \$name, \$arguments ) { return new self(); } }" );
        }
    };
    require_once $plugin . '/inc/class-iarf-plugin-loader.php';
    spl_autoload_register( $stand_in );
    $log = ini_set( 'error_log', '/dev/null' );
    try {
        IARF_Plugin_Loader::instance();
        throw new RuntimeException( 'The loader ran past the end of the stage.' );
    } catch ( Managed_Names_Stage_End ) {
        // The fallback is registered by now.
    } finally {
        ini_set( 'error_log', (string) $log );
        spl_autoload_unregister( $stand_in );
    }
    if ( empty( $GLOBALS['managed_names']['filters']['rest_dispatch_request'] ) ) {
        throw new RuntimeException( 'The loader did not register its fallback.' );
    }
    require_once $plugin . '/inc/identity/class-profile-completion-service.php';
    require_once $plugin . '/inc/identity/class-profile-completion-gate.php';
}

/** What the loader's fallback decides for a registered route: refused or open. */
function managed_names_fallback( string $route ): string {
    $result = apply_filters( 'rest_dispatch_request', null, new stdClass(), $route, [] );
    if ( $result === null ) {
        return 'open';
    }
    return is_wp_error( $result ) && $result->get_error_data() === [ 'status' => 503 ] ? 'refused' : 'unexpected answer';
}

/** What the gate decides for a request of a member who still has to complete their profile: held or open. */
function managed_names_gate( string $method, string $route ): string {
    $request = new class( $method, $route ) {
        public function __construct( private string $method, private string $route ) {}
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
    };
    $result = IARF_Profile_Completion_Gate::before_callbacks( null, [], $request );
    if ( $result === null ) {
        return 'open';
    }
    return is_wp_error( $result ) && $result->get_error_code() === 'profile_completion_required' ? 'held' : 'unexpected answer';
}
