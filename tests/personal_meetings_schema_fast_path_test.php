<?php
declare( strict_types = 1 );

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

/*
 * Ordinary requests trust the stored private-meetings version and answer with no query. The full
 * inspection runs only while the version is behind, once per request, and the status command always
 * runs it.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

$GLOBALS['pm_stub'] = [ 'options' => [], 'autoload' => [], 'persistent' => false, 'statements' => 0 ];

// A read costs a query unless a persistent object cache answers it or the option is autoloaded.
function get_option( string $name, $default = false ) {
    $state = &$GLOBALS['pm_stub'];
    if ( ! $state['persistent'] && empty( $state['autoload'][ $name ] ) ) {
        ++$state['statements'];
    }
    return array_key_exists( $name, $state['options'] ) ? $state['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['pm_stub']['options'][ $name ] = $value;
    if ( null !== $autoload ) {
        $GLOBALS['pm_stub']['autoload'][ $name ] = (bool) $autoload;
    }
    return true;
}

function delete_option( string $name ): bool {
    unset( $GLOBALS['pm_stub']['options'][ $name ], $GLOBALS['pm_stub']['autoload'][ $name ] );
    return true;
}

function wp_set_option_autoload( string $name, bool $autoload ): bool {
    if ( ! array_key_exists( $name, $GLOBALS['pm_stub']['options'] ) ) {
        return false;
    }
    $GLOBALS['pm_stub']['autoload'][ $name ] = $autoload;
    return true;
}

// A database with the four private-meetings tables, answering the SHOW statements the inspection runs.
final class Personal_Meetings_Stub_DB {
    public string $prefix = 'wp_';
    /** @var array<string,array{columns:string[],unique:array<string,string[]>}> */
    public array $tables = [];
    public string $last_error = '';

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace( '/%s/', "'" . (string) $arg . "'", $query, 1 );
        }
        return $query;
    }

    public function get_var( string $query ) {
        ++$GLOBALS['pm_stub']['statements'];
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $m ) ) {
            return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
        }
        return null;
    }

    // A read of a table that is not there fails the way wpdb reports it; a read of an absent row does not.
    public function get_row( string $query, $output = null, $y = 0 ) {
        ++$GLOBALS['pm_stub']['statements'];
        $this->last_error = '';
        if ( preg_match( '/FROM (\S+) WHERE/', $query, $m ) && ! isset( $this->tables[ $m[1] ] ) ) {
            $this->last_error = "Table '{$m[1]}' doesn't exist";
        }
        return null;
    }

    public function get_col( string $query ): array {
        ++$GLOBALS['pm_stub']['statements'];
        if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $query, $m ) ) {
            return $this->tables[ $m[1] ]['columns'] ?? [];
        }
        return [];
    }

    public function get_results( string $query, $output = null ): array {
        ++$GLOBALS['pm_stub']['statements'];
        if ( ! preg_match( '/SHOW INDEX FROM `([^`]+)`/', $query, $m ) ) {
            return [];
        }
        $rows = [];
        foreach ( $this->tables[ $m[1] ]['unique'] ?? [] as $key => $columns ) {
            foreach ( $columns as $seq => $column ) {
                $rows[] = [ 'Key_name' => $key, 'Non_unique' => 0, 'Seq_in_index' => $seq + 1, 'Column_name' => $column ];
            }
        }
        return $rows;
    }
}

function complete_database(): Personal_Meetings_Stub_DB {
    $db = new Personal_Meetings_Stub_DB();
    $db->tables = [
        'wp_iarf_personal_meetings' => [
            'columns' => [ 'id', 'owner_user_id', 'title', 'start_at', 'timezone', 'duration_minutes', 'status', 'zoom_effect_key', 'created_at', 'updated_at' ],
            'unique'  => [ 'zoom_effect' => [ 'zoom_effect_key' ] ],
        ],
        'wp_iarf_personal_meeting_participants' => [
            'columns' => [ 'id', 'meeting_id', 'user_id', 'role', 'status', 'invited_by', 'created_at', 'updated_at' ],
            'unique'  => [ 'meeting_user' => [ 'meeting_id', 'user_id' ] ],
        ],
        'wp_iarf_personal_meeting_artifacts' => [
            'columns' => [ 'id', 'meeting_id', 'kind', 'title', 'provider', 'url', 'created_at', 'updated_at' ],
            'unique'  => [],
        ],
        'wp_iarf_personal_meeting_zoom_cleanup' => [
            'columns' => [ 'id', 'zoom_meeting_id', 'zoom_effect_key', 'state', 'reason', 'attempts', 'claim_token', 'last_error_code', 'next_attempt_at', 'created_at', 'updated_at' ],
            'unique'  => [ 'zoom_effect' => [ 'zoom_effect_key' ] ],
        ],
    ];
    return $db;
}

$GLOBALS['wpdb'] = complete_database();

// The core file registers its hooks while it loads; none runs in this test.
function add_action( ...$args ): bool {
    return true;
}
function add_filter( ...$args ): bool {
    return true;
}
function absint( $value ): int {
    return abs( (int) $value );
}
final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string {
        return $this->code;
    }
}
function is_wp_error( $thing ): bool {
    return $thing instanceof WP_Error;
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $root . 'class-schema-version.php';
require $root . 'personal-meetings-core.php';

$migration = IARF_Personal_Meetings_Migration::class;
$version   = ( new ReflectionClassConstant( $migration, 'VERSION' ) )->getValue();

// Each scenario is a new request: the per-request answer is cleared first.
function new_request(): void {
    if ( property_exists( IARF_Personal_Meetings_Migration::class, 'request_ready' ) ) {
        ( new ReflectionProperty( IARF_Personal_Meetings_Migration::class, 'request_ready' ) )->setValue( null, null );
    }
}

$failures = [];
$expect   = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

// 1. A site whose version matches: four ordinary requests read it with no query.
$GLOBALS['pm_stub']['options']  = [ 'iarf_personal_meetings_db_version' => $version ];
$GLOBALS['pm_stub']['autoload'] = [ 'iarf_personal_meetings_db_version' => true ];
$GLOBALS['pm_stub']['statements'] = 0;
for ( $request = 0; $request < 4; $request++ ) {
    new_request();
    IARF_Personal_Meetings_Migration::schema_ready();
}
$expect( 0 === $GLOBALS['pm_stub']['statements'], "a matching version cost {$GLOBALS['pm_stub']['statements']} statements over four requests" );

// 2. A site whose version is missing: one full inspection per request, shared by the calls in that request.
unset( $GLOBALS['pm_stub']['options']['iarf_personal_meetings_db_version'] );
new_request();
$GLOBALS['pm_stub']['statements'] = 0;
$expect( true === IARF_Personal_Meetings_Migration::schema_ready(), 'a complete schema without a stored version was not accepted' );
$inspected = $GLOBALS['pm_stub']['statements'];
$expect( 11 === $inspected, "the full inspection ran {$inspected} statements; expected 11" );
IARF_Personal_Meetings_Migration::schema_ready();
IARF_Personal_Meetings_Migration::schema_ready();
$expect( $inspected === $GLOBALS['pm_stub']['statements'], 'a second call in the same request inspected the schema again' );

// 3. The status command answers from the tables, even when the stored version matches and a table is missing.
$GLOBALS['wpdb'] = complete_database();
unset( $GLOBALS['wpdb']->tables['wp_iarf_personal_meeting_artifacts'] );
$GLOBALS['pm_stub']['options']['iarf_personal_meetings_db_version'] = $version;
new_request();
if ( is_callable( [ IARF_Personal_Meetings_Migration::class, 'inspect_schema' ] ) ) {
    $expect( false === IARF_Personal_Meetings_Migration::inspect_schema(), 'the status command accepted a schema with a missing table' );
} else {
    $failures[] = 'there is no full inspection for the status command to run apart from the ordinary check';
}

// 4. A table removed after the install: the ordinary check trusted the stored version, so the failed read runs the full inspection and answers with the migration message.
$GLOBALS['wpdb'] = complete_database();
unset( $GLOBALS['wpdb']->tables['wp_iarf_personal_meetings'] );
$GLOBALS['pm_stub']['options']['iarf_personal_meetings_db_version'] = $version;
$GLOBALS['pm_stub']['autoload']['iarf_personal_meetings_db_version'] = true;
new_request();
$service = new IARF_Personal_Meetings_Service();
$read    = new ReflectionMethod( IARF_Personal_Meetings_Service::class, 'row' );
$answer  = $read->invoke( $service, 7 );
$expect( is_wp_error( $answer ) && 'personal_meetings_migration_required' === $answer->get_error_code(), 'a read against a removed table did not get the migration answer' );
$expect( false === $service->can_view( 7, 5 ), 'a removed table let a user view a private meeting' );

// 5. A meeting that is not there costs one query and gets the not-found answer, with no inspection.
$GLOBALS['wpdb'] = complete_database();
new_request();
$GLOBALS['pm_stub']['statements'] = 0;
$answer = $read->invoke( $service, 7 );
$expect( is_wp_error( $answer ) && 'personal_meeting_not_found' === $answer->get_error_code(), 'a meeting that does not exist did not get the not-found answer' );
$expect( 1 === $GLOBALS['pm_stub']['statements'], "a meeting that does not exist cost {$GLOBALS['pm_stub']['statements']} statements; expected one query" );

if ( [] !== $failures ) {
    fwrite( STDERR, "Private meetings schema fast path failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Private meetings schema fast path passed.\n";
