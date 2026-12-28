<?php
/** An OAuth session without the generic read tool is told about its typed tools only; other sessions keep the full instructions. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';

function mcp_instructions_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$instructions = new ReflectionMethod( IARF_MCP_Server::class, 'server_instructions' );
$instructions->setAccessible( true );
$full = (string) $instructions->invoke( null, null );
mcp_instructions_check( str_contains( $full, 'network_discover' ) && str_contains( $full, 'network_preview' ), 'a native session keeps the generic Network tools in its instructions' );

$teacher = (string) $instructions->invoke( null, array( 'network.lms_courses.read', 'network.lms_syllabus.write' ) );
mcp_instructions_check( str_contains( $teacher, 'network_lms_' ), 'a typed-tools session is told about its typed tools' );
mcp_instructions_check( ! str_contains( $teacher, 'network_discover' ) && ! str_contains( $teacher, 'network_preview' ) && ! str_contains( $teacher, 'network_delete' ) && ! str_contains( $teacher, 'network_profile_command' ), 'a session without the generic read tool is not sent after generic tools' );

$reader = (string) $instructions->invoke( null, array( 'network.read' ) );
mcp_instructions_check( $reader === $full, 'a session that may read generically gets the full instructions' );

echo "MCP OAuth instructions tests passed.\n";
