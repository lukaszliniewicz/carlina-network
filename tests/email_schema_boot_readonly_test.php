<?php

declare( strict_types=1 );

// This deliberately boots the notifications loader with a minimal WordPress
// surface. It protects the runtime registration boundary, not just the schema
// class in isolation.
define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'WP_CLI', false );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['email_boot_hooks'] = [];
$GLOBALS['email_boot_options'] = [ 'iarf_email_schema_version' => '0.9.0' ];
$GLOBALS['email_boot_dbdelta_calls'] = 0;
$GLOBALS['email_boot_update_option_calls'] = 0;

function plugin_dir_path( $file ) { return dirname( $file ) . DIRECTORY_SEPARATOR; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['email_boot_hooks'][ $hook ][] = [ $callback, $priority, $accepted_args ];
}
function add_filter( ...$args ) { unset( $args ); }
function get_option( $key, $default = false ) { return $GLOBALS['email_boot_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = false ) {
    unset( $autoload );
    $GLOBALS['email_boot_update_option_calls']++;
    $GLOBALS['email_boot_options'][ $key ] = $value;
    return true;
}
function dbDelta( $sql ) { unset( $sql ); $GLOBALS['email_boot_dbdelta_calls']++; return []; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function apply_filters( $hook, $value ) { unset( $hook ); return $value; }
function wp_mail() { return true; }
function get_bloginfo( $key = '' ) { unset( $key ); return 'Test Network'; }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function rest_url( $path = '' ) { return home_url( '/wp-json/' . ltrim( (string) $path, '/' ) ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function wp_next_scheduled( $hook ) { unset( $hook ); return false; }
function wp_schedule_event( ...$args ) { unset( $args ); return true; }

final class Email_Boot_Readonly_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $metadata_queries = 0;

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        foreach ( $args as $arg ) {
            $query = preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }
    public function get_var( $query ) { unset( $query ); $this->metadata_queries++; return null; }
    public function get_results( $query ) { unset( $query ); $this->metadata_queries++; return []; }
}

// BuddyPress normally provides this interface; the boot harness supplies the
// same signature so the delivery class can load without BuddyPress present.
interface BP_Email_Delivery {
    public function bp_email( BP_Email $email );
}

final class WP_CLI {
    public static function add_command( $name, $command ) { unset( $name, $command ); }
    public static function line( $line ) { unset( $line ); }
    public static function success( $message ) { unset( $message ); }
    public static function error( $message ) { throw new RuntimeException( (string) $message ); }
}

function email_boot_readonly_assert( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email schema boot read-only test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new Email_Boot_Readonly_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-cli-command.php';

$schema_hooks = array_values( array_filter(
    $GLOBALS['email_boot_hooks']['init'] ?? [],
    static function ( $entry ) {
        return is_array( $entry[0] ?? null )
            && ( $entry[0][0] ?? null ) === 'IARF_Email_Schema';
    }
) );
email_boot_readonly_assert( count( $schema_hooks ) === 1, 'loader registers exactly one email schema init callback' );
email_boot_readonly_assert( $schema_hooks[0][0][1] === 'maybe_bootstrap', 'loader uses the guarded runtime bootstrap callback' );
email_boot_readonly_assert( IARF_Email_Schema::runtime_bootstrap_enabled() === false, 'runtime bootstrap is disabled without explicit local opt-in' );

$initial_option = get_option( IARF_Email_Schema::OPTION, '' );
$initial_dbdelta = $GLOBALS['email_boot_dbdelta_calls'];
$initial_updates = $GLOBALS['email_boot_update_option_calls'];

// Simulate the normal init callback. A stale/missing schema must not trigger
// DDL or readiness writes during web traffic.
call_user_func( $schema_hooks[0][0], $GLOBALS['wpdb'] );
email_boot_readonly_assert( $GLOBALS['email_boot_dbdelta_calls'] === $initial_dbdelta, 'normal init does not invoke dbDelta' );
email_boot_readonly_assert( $GLOBALS['email_boot_update_option_calls'] === $initial_updates, 'normal init does not write schema readiness' );
email_boot_readonly_assert( get_option( IARF_Email_Schema::OPTION, '' ) === $initial_option, 'normal init preserves schema option state' );

$migration = new IARF_Email_Migration_CLI_Command();
$migration->preflight( [], [] );
$verify_failed = false;
try {
    $migration->verify( [], [] );
} catch ( RuntimeException $error ) {
    $verify_failed = str_contains( $error->getMessage(), 'verification failed' );
}
email_boot_readonly_assert( $verify_failed, 'verify reports a missing schema without applying it' );
email_boot_readonly_assert( $GLOBALS['email_boot_dbdelta_calls'] === $initial_dbdelta, 'preflight and verify do not invoke dbDelta' );
email_boot_readonly_assert( $GLOBALS['email_boot_update_option_calls'] === $initial_updates, 'preflight and verify do not write readiness' );
email_boot_readonly_assert( get_option( IARF_Email_Schema::OPTION, '' ) === $initial_option, 'preflight and verify preserve schema option state' );

echo "Email schema boot read-only contract passed.\n";
