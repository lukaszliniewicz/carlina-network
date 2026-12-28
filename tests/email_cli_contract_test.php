<?php

declare( strict_types=1 );
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'WP_CLI', true );
$GLOBALS['email_cli_options'] = [];
$GLOBALS['email_cli_dbdelta_calls'] = 0;
$GLOBALS['email_cli_output'] = [];
$GLOBALS['email_cli_update_option_result'] = true;

function get_option( $key, $default = false ) { return $GLOBALS['email_cli_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = false ) {
    unset( $autoload );
    if ( empty( $GLOBALS['email_cli_update_option_result'] ) ) return false;
    $GLOBALS['email_cli_options'][ $key ] = $value;
    return true;
}
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function apply_filters( $tag, $value ) { return $value; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function wp_mail() { return true; }
function get_bloginfo( $key = '' ) { return 'Example Network'; }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function rest_url( $path = '' ) { return home_url( '/wp-json/' . ltrim( (string) $path, '/' ) ); }
function get_current_user_id() { return 0; }
function iarf_security_audit_event( $event, $context ) { $GLOBALS['email_cli_audit'][] = [ $event, $context ]; }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function dbDelta( $sql ) { $GLOBALS['email_cli_dbdelta_calls']++; return []; }

class Email_CLI_Test_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $query_count = 0;

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        foreach ( $args as $arg ) $query = preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        return $query;
    }
    public function get_var( $query ) {
        $this->query_count++;
        if ( false !== stripos( $query, 'SHOW TABLES LIKE' ) ) {
            preg_match( "/LIKE '([^']+)'/", $query, $match );
            return stripcslashes( (string) ( $match[1] ?? '' ) );
        }
        return null;
    }
    public function get_results( $query ) {
        $this->query_count++;
        preg_match( '/(?:COLUMNS|INDEX) FROM ([a-zA-Z0-9_]+)/i', $query, $match );
        $table = $match[1] ?? '';
        $suppression = 'wp_iarf_email_suppressions' === $table;
        if ( false !== stripos( $query, 'SHOW COLUMNS' ) ) {
            $names = $suppression
                ? [ 'id', 'email_hash', 'user_id', 'scope', 'reason', 'source', 'provider_event_id', 'active_at', 'revoked_at', 'created_at', 'updated_at' ]
                : [ 'id', 'token_hash', 'email_hash', 'user_id', 'stream', 'scope', 'expires_at', 'consumed_at', 'consumed_result', 'message_identity', 'created_at' ];
            return array_map( static function( $name ) { return (object) [ 'Field' => $name ]; }, $names );
        }
        $names = $suppression
            ? [ 'PRIMARY', 'email_hash_active', 'scope_active', 'provider_event_unique', 'user_id_active' ]
            : [ 'PRIMARY', 'token_hash', 'email_hash_stream', 'expiry_consumed' ];
        return array_map( static function( $name ) { return (object) [ 'Key_name' => $name, 'Non_unique' => in_array( $name, [ 'PRIMARY', 'provider_event_unique', 'token_hash' ], true ) ? 0 : 1 ]; }, $names );
    }
}

final class Email_CLI_Partial_WPDB extends Email_CLI_Test_WPDB {
    public function get_results( $query ) {
        $rows = parent::get_results( $query );
        if ( false !== stripos( $query, 'SHOW COLUMNS' ) ) array_pop( $rows );
        return $rows;
    }
}

final class Email_CLI_Failing_WPDB extends Email_CLI_Test_WPDB {
    public function get_var( $query ) { unset( $query ); $this->last_error = 'simulated database failure'; return false; }
}

final class WP_CLI {
    public static function add_command( $name, $command ) { unset( $name, $command ); }
    public static function line( $line ) { $GLOBALS['email_cli_output'][] = (string) $line; }
    public static function success( $message ) { $GLOBALS['email_cli_output'][] = 'SUCCESS: ' . (string) $message; }
    public static function error( $message ) { throw new RuntimeException( (string) $message ); }
}

$GLOBALS['wpdb'] = new Email_CLI_Test_WPDB();
$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
foreach ( [ 'class-email-stream-registry.php', 'class-email-identity.php', 'class-email-identity-resolver.php', 'class-email-schema.php', 'class-email-suppression-repository.php', 'class-email-cli-command.php' ] as $file ) require_once $base . $file;

$assert = static function( $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Email CLI contract test failed: {$message}\n" ); exit( 1 ); }
};

$migration = new IARF_Email_Migration_CLI_Command();
$before = $GLOBALS['email_cli_dbdelta_calls'];
$migration->preflight( [], [] );
$assert( $GLOBALS['email_cli_dbdelta_calls'] === $before, 'preflight does not call dbDelta' );
$assert( str_contains( implode( "\n", $GLOBALS['email_cli_output'] ), '"read_only": true' ), 'preflight reports read-only mode' );

$refused = false;
try { $migration->apply( [], [] ); } catch ( RuntimeException $error ) { $refused = str_contains( $error->getMessage(), '--yes' ); }
$assert( $refused && $GLOBALS['email_cli_dbdelta_calls'] === $before, 'apply refuses without explicit confirmation' );
$refused_false = false;
try { $migration->apply( [], [ 'yes' => 'false' ] ); } catch ( RuntimeException $error ) { $refused_false = str_contains( $error->getMessage(), '--yes' ); }
$assert( $refused_false && $GLOBALS['email_cli_dbdelta_calls'] === $before, 'apply refuses a false confirmation value' );

$migration->apply( [], [ 'yes' => true ] );
$assert( $GLOBALS['email_cli_dbdelta_calls'] === 2, 'apply runs both additive dbDelta definitions' );
$migration->verify( [], [] );

// Structural inspection is independently usable during migration, before
// the version option is recorded; the public diagnostic flag remains false
// until both layers agree.
$GLOBALS['email_cli_options'][ IARF_Email_Schema::OPTION ] = '';
$pre_option_report = IARF_Email_Schema::inspect( new Email_CLI_Test_WPDB() );
$assert( $pre_option_report['structural_ready'] === true && $pre_option_report['schema_ready'] === false, 'structural verification does not require the readiness option' );

// A current version option is the ordinary-init fast path: it must not
// repeat the deep SHOW TABLES/COLUMNS/INDEX metadata inspection.
$fast_path_db = new Email_CLI_Test_WPDB();
$GLOBALS['email_cli_options'][ IARF_Email_Schema::OPTION ] = IARF_Email_Schema::VERSION;
$before = $GLOBALS['email_cli_dbdelta_calls'];
$assert( IARF_Email_Schema::apply( $fast_path_db ) === true, 'current schema version takes the fast path' );
$assert( $GLOBALS['email_cli_dbdelta_calls'] === $before && $fast_path_db->query_count === 0, 'fast path performs no schema metadata queries' );

// dbDelta can report success while leaving a partial table contract. The
// readiness option must remain unset unless every column and index verifies.
$GLOBALS['email_cli_options'][ IARF_Email_Schema::OPTION ] = '';
$partial_db = new Email_CLI_Partial_WPDB();
$assert( IARF_Email_Schema::apply( $partial_db ) === false, 'partial schema is rejected after dbDelta' );
$assert( get_option( IARF_Email_Schema::OPTION, '' ) === '', 'partial schema is never marked ready' );

// Recording readiness is part of the transaction boundary: an option write
// failure must also fail installation rather than report a false success.
$GLOBALS['email_cli_update_option_result'] = false;
$assert( IARF_Email_Schema::apply( new Email_CLI_Test_WPDB() ) === false, 'option write failure is reported as installation failure' );
$assert( get_option( IARF_Email_Schema::OPTION, '' ) === '', 'failed option write does not mark readiness' );
$GLOBALS['email_cli_update_option_result'] = true;
$GLOBALS['email_cli_options'][ IARF_Email_Schema::OPTION ] = IARF_Email_Schema::VERSION;

$failure_report = IARF_Email_Schema::inspect( new Email_CLI_Failing_WPDB() );
$assert( $failure_report['query_error'] === true && $failure_report['schema_ready'] === false, 'schema query failures are reported as not ready' );
$schema_source = (string) file_get_contents( $base . 'class-email-schema.php' );
$assert( ! preg_match( '/\b(?:DROP|TRUNCATE|DELETE|RENAME)\b/i', $schema_source ), 'schema installer contains no destructive SQL' );
$status = IARF_Email_CLI_Command::status_report();
$json = wp_json_encode( $status );
$assert( ! str_contains( $json, 'event-opaque' ) && ! preg_match( '/[a-f0-9]{64}/', $json ), 'status omits provider values, hashes, and tokens' );
$assert( isset( $status['warnings']['app_readiness'], $status['warnings']['submission_transport'], $status['warnings']['inbound_reply'], $status['warnings']['authentication_dns'], $status['warnings']['inbox_placement'] ), 'status distinguishes operational failure domains' );
$assert( $status['schema']['ready'] === true, 'status reports verified schema readiness' );

// One address: a bounce or a complaint can be lifted, what the person chose cannot.
$rows = [];
unset( $GLOBALS['wpdb'] );
$repository = new IARF_Email_Suppression_Repository( null, $rows, static fn() => 1766900000 );
$repository->add( 'sam@example.test', 'global_all', 'hard_bounce', 'provider', 'event-opaque-1' );
$repository->add( 'sam@example.test', 'global_optional', 'complaint', 'provider', 'event-opaque-2' );
$repository->add( 'sam@example.test', 'global_optional', 'unsubscribe', 'unsubscribe', '', 7 );
$repository->add( 'noor@example.test', 'global_all', 'hard_bounce', 'provider', 'event-opaque-3' );
$assert( count( $rows ) === 4, 'the made-up records are stored' );
$command = new IARF_Email_CLI_Command( $repository );
$GLOBALS['email_cli_output'] = [];
$command->blocked( [], [ 'email' => ' Sam@Example.test ' ] );
$shown = implode( "\n", $GLOBALS['email_cli_output'] );
$assert( substr_count( $shown, '"reason"' ) === 3 && str_contains( $shown, 'Nothing was changed' ), 'blocked shows the three records of one address' );
$assert( stripos( $shown, 'example.test' ) === false && ! str_contains( $shown, 'event-opaque' ) && ! preg_match( '/[a-f0-9]{64}/', $shown ), 'blocked repeats no address, event or hash' );
$assert( count( $repository->active_for_hash( IARF_Email_Suppression_Repository::hash_email( 'sam@example.test' ) ) ) === 3 && empty( $GLOBALS['email_cli_audit'] ), 'looking changes nothing' );
$command->blocked( [], [ 'email' => 'sam@example.test', 'lift' => true ] );
$left = $repository->active_for_hash( IARF_Email_Suppression_Repository::hash_email( 'sam@example.test' ) );
$assert( array_column( $left, 'reason' ) === [ 'unsubscribe' ], 'an unsubscribe stays when the delivery blocks are lifted' );
$assert( count( $repository->active_for_hash( IARF_Email_Suppression_Repository::hash_email( 'noor@example.test' ) ) ) === 1, 'the block of another address stays' );
$assert( $GLOBALS['email_cli_audit'] === [ [ 'email_delivery_block_lifted', [ 'actor_id' => 0, 'result' => 'updated', 'item_count' => 2 ] ] ], 'a lifted block is in the audit log, without the address' );
$refused = false;
try { $command->blocked( [], [ 'email' => 'nobody' ] ); } catch ( RuntimeException $error ) { $refused = true; }
$assert( $refused, 'an invalid address is refused' );

echo "Email CLI contract test passed.\n";
