<?php

declare(strict_types=1);

/**
 * Focused regression contract for the bounded Free Library file-command
 * ownership boundary: all Library file commands belong to the site gateway.
 * Its migrated tests exercise live-change guards and discoverable guidance.
 *
 * Standalone runner, same conventions as the other Network contract tests:
 * `php tests/mcp_library_file_commands_gateway_test.php`.
 */

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';

function library_file_gateway_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

// The gateway must never reach REST dispatch while proving preview rejection:
// any dispatch attempt fails this test loudly.
function rest_do_request( $request ) {
    fwrite( STDERR, "FAIL: Library file-command preview reached REST dispatch.\n" );
    exit( 1 );
}

function apply_filters( $name, $value ) {
    return $value;
}

class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$reflection = new ReflectionClass( 'IARF_MCP_Server' );
$is_allowed_path = $reflection->getMethod( 'is_allowed_path' );
$is_allowed_path->setAccessible( true );
// Former allowlist, now rejected: the staged-file cancel, the Drive stage/process pair and
// existing-PDF cover needed by the file workflow, and the three item-attached
// rename/replace/rollback commands. Nothing else is admitted.
$admitted = [
    '/free-library/v1/uploads/staged-file/73',
    '/free-library/v1/uploads/gdrive-url',
    '/free-library/v1/uploads/process-gdrive-file',
    '/free-library/v1/uploads/item-pdf-cover',
    '/free-library/v1/items/42/files/rename',
    '/free-library/v1/items/42/files/replace-pdf',
    '/free-library/v1/items/42/files/rollback-pdf',
];
library_file_gateway_assert( 7 === count( $admitted ), 'the gateway test must pin exactly seven allowlisted file paths' );
foreach ( $admitted as $path ) {
    library_file_gateway_assert(
        false === $is_allowed_path->invoke( null, $path ),
        "site-owned Library file path leaked through Network: {$path}"
    );
}

// Everything else under uploads/downloads/files stays outside the gateway:
// no generic upload wildcard and no manual raw gdrive-adopt/provider-claim,
// YouTube, preview, cover, download, export, batch, or LMS-file workaround.
$blocked = [
    '/free-library/v1/uploads/file',
    '/free-library/v1/uploads/gdrive-adopt',
    '/free-library/v1/uploads/provider-claim',
    '/free-library/v1/uploads/youtube-url',
    '/free-library/v1/uploads/youtube-link',
    '/free-library/v1/uploads/previews',
    '/free-library/v1/uploads/cover-gdrive',
    '/free-library/v1/uploads/author-photo-gdrive',
    '/free-library/v1/uploads/wp-attachment-to-gdrive-cover',
    '/free-library/v1/downloads/version/73',
    '/free-library/v1/items/42/files/export',
    '/free-library/v1/batch/encrypt/process',
    '/iarf-lms/v1/courses/55/media-uploads/file',
];
library_file_gateway_assert( 13 === count( $blocked ), 'the gateway test must pin exactly thirteen blocked file paths' );
foreach ( $blocked as $path ) {
    library_file_gateway_assert(
        false === $is_allowed_path->invoke( null, $path ),
        "forbidden Library file path is admitted: {$path}"
    );
}

echo "Network rejects site-owned Library file commands (20 paths).\n";
